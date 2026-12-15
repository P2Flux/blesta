<?php
/**
 * php tests/upgrade.php
 *
 * Upgrade from the released 1.1.0 (git tag v1.1.0, unpacked to a temp dir) on a Base-only install. The same
 * scenario runs in child processes on the scripted API (tests/harness/scripted.php), once with 1.1.0 and once
 * with this tree, and the two must agree:
 *
 *   render  - the pay page's offers (tokens without their expiry), the settings a 1.1.0 form saves, and what
 *             is sent to P2Flux for a payment and a subscription link
 *   finish  - records CREATED BY 1.1.0 (a payment and a subscription), finished after the upgrade: the
 *             payment's webhook, the signup charge, a renewal, a repeat, Blesta's success page, a refund
 *
 * Needs git (the v1.1.0 tag) and tar.
 */
$role = $argv[1] ?? '';
if ($role !== '') {
    // --- a child: one side of the comparison ---------------------------------------------------------------
    require __DIR__ . '/harness/gateway.php';
    require __DIR__ . '/harness/scripted.php';
    ob_start();
    putenv('HARNESS_MODELS={"Invoices":{"301":{"id_code":"INV-301","line_items":[{"service_id":88}]}},"Services":{"88":{"status":"active"}}}');
    $meta = ['recipient' => '0x' . str_repeat('Ab', 20), 'environment' => 'test', 'gas_mode' => 'true', 'subscriptions' => 'true', 'callback_base' => 'https://pub.example.com/callback/gw'];
    $rows = static fn (): array => json_decode((string) file_get_contents(getenv('HARNESS_DB')), true)['p2flux_records'] ?? [];
    $kind = static fn (string $k): object => (object) current(array_filter($rows(), static fn ($r) => $r['kind'] === $k));
    $run = static function (callable $f) {
        try {
            return $f();
        } catch (Throwable $e) {
            return get_class($e) . ':' . $e->getMessage();
        }
    };
    $out = [];
    if ($role === 'render' || $role === 'create') {
        $g = harness_gateway($meta);
        $view = $g->buildProcess(['client_id' => 9], 25.0, [['id' => 301, 'amount' => 25.0]], ['description' => 'Invoice #301', 'recur' => ['amount' => 25.0, 'term' => 3, 'period' => 'month'], 'return_url' => 'https://billing.example.com/client/pay/received/']);
        $offer = static function (string $url): array {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $data = P2fluxBridge::open('p2flux|harness-system-key', $q['t']);

            return ['a' => $q['a'], 'offer' => P2fluxBridge::offer($data)];
        };
        $out['pay'] = $offer($view['pay_url']);
        $out['subscribe'] = $offer($view['subscribe_url']);
        foreach (['origin', 'return_url', 'callback_url', 'test_mode', 'every'] as $k) {
            $out['view'][$k] = $view[$k] ?? null;
        }
        $out['settings'] = $g->editSettings(['recipient' => ' ' . $meta['recipient'], 'environment' => 'test', 'gas_mode' => 'true', 'subscriptions' => 'true', 'callback_base' => '']);
        $out['settings_errors'] = $g->Input->errors();
        $g->Input->errors = [];
        $g->editSettings(['recipient' => '0x12', 'environment' => 'x', 'callback_base' => 'http://x']);
        $out['settings_refused'] = array_keys($g->Input->errors() ?: []);
        parse_str((string) parse_url($view['pay_url'], PHP_URL_QUERY), $pay);
        parse_str((string) parse_url($view['subscribe_url'], PHP_URL_QUERY), $sub);
        $out['pay_start'] = $run(fn () => harness_gateway($meta)->validate($pay, []));
        $out['sub_start'] = $run(fn () => harness_gateway($meta)->validate($sub, []));
        // What went to P2Flux, without the record id in the webhook address (random per record).
        $out['sent'] = array_map(static fn ($c) => [$c[0], array_map(static fn ($v) => is_string($v) ? preg_replace('/k=[0-9a-f]{32}/', 'k=*', $v) : $v, $c[1])], $GLOBALS['api']['calls']);
        $out['urls'] = ['pay' => $view['pay_url'], 'subscribe' => $view['subscribe_url']];
    } else {
        // finish: records made by 1.1.0 (the 'create' run) in HARNESS_DB.
        $pay = $kind('pay');
        $sub = $kind('subscribe');
        $tx = hexof('upgrade-tx', 32);
        $GLOBALS['api']['verdict'] = ['valid' => true, 'tx_hash' => $tx, 'reference' => $pay->reference, 'amount' => '25.00'];
        $hook = static function (object $row, array $event) use ($meta) {
            $g = harness_gateway($meta);

            return (new ReflectionMethod($g, 'confirmHook'))->invoke($g, (object) current(array_filter(json_decode((string) file_get_contents(getenv('HARNESS_DB')), true)['p2flux_records'], static fn ($r) => $r['id'] === $row->id)), json_encode($event));
        };
        $event = ['id' => '0x1', 'type' => 'payment.paid', 'data' => ['intent' => $pay->intent, 'reference' => $pay->reference, 'tx_hash' => $tx]];
        $out['pay_hook'] = $run(fn () => $hook($pay, $event));
        $out['pay_again'] = $run(fn () => $hook($pay, $event));
        $out['success'] = $run(fn () => harness_gateway($meta)->success(['k' => $pay->id], []));
        $out['paid_page'] = $run(fn () => harness_gateway($meta)->validate(json_decode((string) getenv('UPGRADE_PAY'), true), []));
        $owner = hexof('upgrade-owner', 32);
        $charge = static function (int $period) use ($sub, $owner) {
            $GLOBALS['api']['subscribers'][$sub->link_id][$owner] = ['subscription_id' => $owner, 'state' => 'active', 'last_period' => $period, 'tag' => '0x' . $sub->id,
                'last_tx' => hexof("upgrade-charge-$period", 32), 'paid_count' => $period + 1];

            return ['id' => "0xc$period", 'type' => 'subscription.charged', 'data' => ['link_id' => $sub->link_id, 'subscription_id' => $owner, 'period_index' => $period]];
        };
        $out['signup'] = $run(fn () => $hook($sub, $charge(0)));
        $out['renewal'] = $run(fn () => $hook($sub, $charge(1)));
        $out['renewal_again'] = $run(fn () => $hook($sub, $charge(1)));
        $g = harness_gateway($meta);
        $out['refund'] = [$run(fn () => $g->refund($pay->reference, $tx, 25.0)), $g->Input->errors()];
        $out['calls'] = array_column($GLOBALS['api']['calls'], 0);
        $out['rows'] = array_map(static fn ($r) => array_diff_key($r, ['created' => 1]), $rows());
    }
    ob_end_clean();
    echo json_encode($out);
    exit(0);
}

// --- the comparison ------------------------------------------------------------------------------------------
$failures = 0;
function check(string $label, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}
$tmp = sys_get_temp_dir() . '/p2flux-blesta-upgrade-' . getmypid();
@mkdir($tmp);
$repo = dirname(__DIR__);
exec('git -C ' . escapeshellarg($repo) . ' archive v1.1.0 p2flux | tar -x -C ' . escapeshellarg($tmp), $_, $code);
if ($code !== 0 || !is_file("$tmp/p2flux/p2flux.php")) {
    echo "  FAIL  could not unpack the v1.1.0 tag\n";
    exit(1);
}
/** One child: role, gateway dir (null = this tree), database file. */
function child(string $role, ?string $dir, string $db, array $env = []): array
{
    $vars = ['HARNESS_DB' => $db] + ($dir ? ['HARNESS_GATEWAY_DIR' => $dir] : []) + $env;
    $prefix = '';
    foreach ($vars as $k => $v) {
        $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    }
    $json = shell_exec($prefix . 'nice -n 19 ' . escapeshellarg(PHP_BINARY) . " -d error_reporting='E_ALL&~E_DEPRECATED' " . escapeshellarg(__FILE__) . ' ' . escapeshellarg($role) . ' 2>/dev/null');
    $out = json_decode((string) $json, true);

    return is_array($out) ? $out : ['error' => (string) $json];
}
$old = "$tmp/p2flux";

echo "render (Base-only settings from 1.1.0)\n";
$was = child('render', $old, "$tmp/render-old.json");
$now = child('render', null, "$tmp/render-new.json");
check('1.1.0 ran', isset($was['pay']['offer']) && !isset($was['error']));
check('the same pay offer (open pages and records made before the upgrade stay the same offer)', isset($now['pay']) && $now['pay'] === $was['pay']);
check('the same subscribe offer', isset($now['subscribe']) && $now['subscribe'] === $was['subscribe']);
check('the same page settings (checkout origin, return, callback, test mode, period)', ($now['view'] ?? null) === $was['view']);
check('a 1.1.0 settings form saves the same values, plus Base only', array_diff_key($now['settings'] ?? [], ['networks' => 1, 'tron_recipient' => 1]) === $was['settings']
    && ($now['settings']['networks'] ?? '') === 'base' && ($now['settings']['tron_recipient'] ?? null) === '' && ($now['settings_errors'] ?? 1) === $was['settings_errors']);
check('the same settings are refused', ($now['settings_refused'] ?? null) === $was['settings_refused']);
check('the same requests to P2Flux, byte for byte (payment, link)', ($now['sent'] ?? null) === $was['sent'] && count($was['sent']) >= 2);
check('the same start answers (checkout redirects)', preg_replace('/~0x[0-9a-f]{32}/', '', json_encode([$now['pay_start'] ?? null, $now['sub_start'] ?? null]))
    === preg_replace('/~0x[0-9a-f]{32}/', '', json_encode([$was['pay_start'], $was['sub_start']])));

echo "finish (records made by 1.1.0, completed after the upgrade)\n";
$created = child('create', $old, "$tmp/records.json");
parse_str((string) parse_url($created['urls']['pay'] ?? '', PHP_URL_QUERY), $pay);
copy("$tmp/records.json", "$tmp/records-old.json");
$env = ['UPGRADE_PAY' => json_encode($pay)];
$was = child('finish', $old, "$tmp/records-old.json", $env);
$now = child('finish', null, "$tmp/records.json", $env);
check('1.1.0 recorded the payment and the charges', is_array($was['pay_hook'] ?? null) && is_array($was['signup'] ?? null) && is_array($was['renewal'] ?? null));
foreach (['pay_hook' => 'the payment\'s webhook', 'pay_again' => 'the same webhook again', 'success' => 'Blesta\'s success page', 'paid_page' => 'a click on the paid offer',
    'signup' => 'the signup charge', 'renewal' => 'a renewal', 'renewal_again' => 'the same renewal again', 'refund' => 'a refund'] as $k => $what) {
    check("$what: the same as 1.1.0", array_key_exists($k, $now) && $now[$k] === $was[$k]);
}
check('the same API calls', ($now['calls'] ?? null) === $was['calls']);
check('the records end up the same', ($now['rows'] ?? null) === $was['rows']);

exec('rm -rf ' . escapeshellarg($tmp));
echo $failures === 0 ? "\nupgrade: all checks passed\n" : "\nupgrade: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
