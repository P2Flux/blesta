<?php
/**
 * php tests/tron.php
 *
 * USDT on Tron, against a scripted P2Flux API (Base + Tron, no network): settings for the three merchant
 * configurations, the pay page, one-time payments (Tron only, and both networks paid once), Tron subscription
 * links (signup, renewals, a held renewal, a stranger, a cancelled service, uninstall), refunds, and that a
 * Base-only gateway keeps sending exactly what it did.
 */
putenv('HARNESS_DB=' . sys_get_temp_dir() . '/p2flux-blesta-tron-' . getmypid() . '.json');
require __DIR__ . '/harness/gateway.php';
require __DIR__ . '/harness/scripted.php';
require_once (getenv('HARNESS_GATEWAY_DIR') ?: __DIR__ . '/../p2flux') . '/lib/P2fluxBridge.php';
ob_start();

$failures = 0;
function check(string $label, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}
function outcome(callable $f): string
{
    try {
        return 'returned:' . json_encode($f());
    } catch (HarnessRedirect $e) {
        return 'redirect:' . $e->getMessage();
    } catch (HarnessPage $e) {
        return 'page:' . $e->getMessage();
    } catch (HarnessJson $e) {
        return 'json:' . $e->getMessage();
    } catch (HarnessOutput $e) {
        return 'output:' . $e->getMessage();
    }
}
/** Does any gateway log entry of $g contain $needle (failures only with $failed)? */
function logged(object $g, string $needle, bool $failed = false): bool
{
    return (bool) array_filter($g->logs, static fn ($l) => (!$failed || $l[1] === false) && str_contains((string) $l[2], $needle));
}
function rows(): array
{
    return json_decode((string) @file_get_contents(getenv('HARNESS_DB')), true)['p2flux_records'] ?? [];
}
function row(string $id): object
{
    return (object) current(array_filter(rows(), static fn ($r) => $r['id'] === $id));
}
function invoke(object $o, string $method, ...$args)
{
    return (new ReflectionMethod($o, $method))->invoke($o, ...$args);
}
function query(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return $q;
}
/** The newest record (by insertion) of a kind. */
function newest(string $kind): object
{
    $all = array_values(array_filter(rows(), static fn ($r) => $r['kind'] === $kind));

    return (object) end($all);
}
function hook(array $meta, string $id, array $event)
{
    http_response_code(200);

    return invoke(harness_gateway($meta), 'confirmHook', row($id), json_encode($event));
}
function token_data(string $url): array
{
    return P2fluxBridge::open('p2flux|harness-system-key', query($url)['t']);
}

$base = '0x' . str_repeat('ab', 20);
$common = ['environment' => 'test', 'gas_mode' => 'false', 'subscriptions' => 'true', 'callback_base' => 'https://pub.example.com/callback/gw'];
$baseOnly = ['recipient' => $base] + $common; // 1.1.0 settings: no `networks`, no Tron wallet
$tronOnly = ['networks' => 'tron', 'recipient' => '', 'tron_recipient' => TRON_WALLET] + $common;
$both = ['networks' => 'both', 'recipient' => $base, 'tron_recipient' => TRON_WALLET] + $common;
$recur = ['amount' => 10.0, 'term' => 1, 'period' => 'month'];
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');

echo "bridge\n";
check('a valid Tron address', P2fluxBridge::validTronWallet(TRON_WALLET));
check('one changed letter fails the checksum', !P2fluxBridge::validTronWallet('TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8'));
check('the Tron zero address is refused', !P2fluxBridge::validTronWallet('T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb'));
check('case matters (base58)', !P2fluxBridge::validTronWallet(strtolower(TRON_WALLET)) && !P2fluxBridge::validTronWallet(' ' . TRON_WALLET));
check('a Base address is not a Tron one', !P2fluxBridge::validTronWallet($base) && !P2fluxBridge::validTronWallet(null));
check('settings without networks (1.1.0) = Base', P2fluxBridge::networks($baseOnly) === ['base']);
check('Tron only: Tron, even with a Base wallet left in the settings', P2fluxBridge::networks(['recipient' => $base] + $tronOnly) === ['tron']);
check('both', P2fluxBridge::networks($both) === ['base', 'tron']);
check('both with a mistyped Tron wallet offers Base only', P2fluxBridge::networks(['tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8'] + $both) === ['base']);
check('Tron tokens: p2t intents, links with a Tron chain id', P2fluxBridge::tronToken('p2t2.k1.e30.mac') && P2fluxBridge::tronToken(token('p2lm1', ['c' => NILE])) && P2fluxBridge::tronToken(token('p2l1', ['c' => 728126428])));
check('Base tokens are not', !P2fluxBridge::tronToken(token('p2l1', ['c' => BASE_SEPOLIA])) && !P2fluxBridge::tronToken('p2f1.k1.e30.mac') && !P2fluxBridge::tronToken(null));
check('Tron tx ids are kept without 0x', P2fluxBridge::tronTx('0x' . str_repeat('AB', 32)) === str_repeat('ab', 32) && P2fluxBridge::tronTx('12') === null);

echo "settings\n";
$g = harness_gateway($baseOnly);
$saved = $g->editSettings(['networks' => 'tron', 'recipient' => '', 'tron_recipient' => ' ' . TRON_WALLET . ' ', 'environment' => 'test', 'callback_base' => '']);
check('Tron only needs no Base wallet', $g->Input->errors() === false && $saved['tron_recipient'] === TRON_WALLET);
$g->Input->errors = [];
$g->editSettings(['networks' => 'tron', 'recipient' => '0x12', 'tron_recipient' => TRON_WALLET, 'environment' => 'test']);
check('...but a Base wallet entered there must still be valid', array_keys($g->Input->errors() ?: []) === ['recipient']);
$g->Input->errors = [];
$g->editSettings(['networks' => 'both', 'recipient' => $base, 'tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8', 'environment' => 'test']);
check('both: a mistyped Tron wallet is refused', array_keys($g->Input->errors() ?: []) === ['tron_recipient']);
$g->Input->errors = [];
$g->editSettings(['networks' => 'both', 'recipient' => '', 'tron_recipient' => TRON_WALLET, 'environment' => 'test']);
check('both: the Base wallet is required', array_keys($g->Input->errors() ?: []) === ['recipient']);
$g->Input->errors = [];
$old = $g->editSettings(['recipient' => $base, 'environment' => 'live', 'gas_mode' => 'true', 'callback_base' => '']);
check('a 1.1.0 settings form (no networks field) saves as Base only, no error', $g->Input->errors() === false && $old['networks'] === 'base' && $old['tron_recipient'] === '');
$g->editSettings(['networks' => 'solana', 'recipient' => $base, 'environment' => 'test']);
check('an unknown network choice is refused', array_key_exists('networks', $g->Input->errors() ?: []));
$g->Input->errors = [];
$g->editSettings(['recipient' => '', 'environment' => 'test']);
check('Base only still needs its wallet', array_keys($g->Input->errors() ?: []) === ['recipient']);
$g->Input->errors = [];

echo "pay page\n";
$view = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur]);
$labels = array_column($view['buttons'], 'label');
check('Base only: Pay with USDC + Pay automatically with USDC', count($labels) === 2 && $labels[0] === 'P2flux.pay' && str_starts_with($labels[1], 'P2flux.subscribe ['));
check('...no state polling, no Tron note, no Tron data in the tokens', array_column($view['buttons'], 'state') === ['', ''] && $view['tron'] === false
    && !array_key_exists('tr', token_data($view['pay_url'])) && !array_key_exists('n', token_data($view['subscribe_url'])));
$tview = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur]);
check('Tron only: Pay with USDT + Pay automatically with USDT, both polled', array_column($tview['buttons'], 'label')[0] === 'P2flux.pay_tron'
    && str_starts_with(array_column($tview['buttons'], 'label')[1], 'P2flux.subscribe_tron') && count(array_filter(array_column($tview['buttons'], 'state'))) === 2 && $tview['tron'] === true);
check('...the offer names the Tron wallet, no Base one', token_data($tview['pay_url'])['tr'] === TRON_WALLET && token_data($tview['pay_url'])['r'] === ''
    && token_data($tview['subscribe_tron_url'])['n'] === 'tron' && !isset($tview['subscribe_url']));
check('Tron only below 1 USDT: not offered, with the reason', harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 0.5, [['id' => 201, 'amount' => 0.5]], [])['unavailable'] === 'P2flux.unavailable_tron_min');
$small = harness_gateway($both)->buildProcess(['client_id' => 7], 0.5, [['id' => 201, 'amount' => 0.5]], []);
check('both below 1 USDT: a Base payment only', array_column($small['buttons'], 'label') === ['P2flux.pay'] && !array_key_exists('tr', token_data($small['pay_url'])));
$bview = harness_gateway($both)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur]);
$labels = array_column($bview['buttons'], 'label');
check('both: one payment (USDC or USDT) and ONE subscription button (the wallet decides)', count($labels) === 2 && $labels[0] === 'P2flux.pay_both' && str_starts_with($labels[1], 'P2flux.subscribe_both'));
require_once dirname(__DIR__) . '/p2flux/language/en_us/p2flux.php';
check('...no coin named before the wallet decides: neutral labels, no Tron note (review 2 I1)', $bview['tron_note'] === false && $tview['tron_note'] === true && $view['tron_note'] === false
    && !preg_match('/USDC|USDT/', $lang['P2flux.pay_both'] . $lang['P2flux.subscribe_both']));
check('...both polled (a TronLink signup is told by the server); the offer names both wallets', array_map(static fn ($s) => $s !== '', array_column($bview['buttons'], 'state')) === [true, true]
    && token_data($bview['subscribe_url'])['n'] === 'both' && token_data($bview['subscribe_url'])['tr'] === TRON_WALLET && token_data($bview['subscribe_url'])['r'] === $base);

echo "one-time, Tron only\n";
api_reset();
$pay = query($tview['pay_url']);
$res = outcome(fn () => harness_gateway(['gas_mode' => 'true'] + $tronOnly)->validate($pay, []));
$sent = api_calls('/tron/v1/payments')[0] ?? [];
$tpay = newest('pay');
check('start -> a Tron payment, its checkout opens', $res === 'redirect:https://pay-test.p2flux.com/#/pay/' . rawurlencode($tpay->intent) && str_starts_with($tpay->intent, 'p2t2.'));
check('...to the Tron wallet, with the invoice number and the webhook, no Base-only option', ($sent['recipient'] ?? '') === TRON_WALLET && ($sent['merchant_ref'] ?? '') === 'INV-201'
    && str_starts_with($sent['notify_url'] ?? '', 'https://pub.example.com/callback/gw/1/p2flux/?a=hook&k=') && !isset($sent['gas_payment_mode']) && !isset($sent['tron_recipient']));
check('...and nothing went to the Base API', api_calls('/v1/payments') === []);
$state = ['a' => 'state', 's' => 'pay', 't' => $pay['t']];
check('the pay page asks: not recorded yet', outcome(fn () => harness_gateway($tronOnly)->validate($state, [])) === 'json:{"done":false}');
check('...and the Tron API was asked for the payment itself (no transaction id: its recovery)', count(api_calls('/tron/v1/payments/verify')) === 1
    && api_calls('/tron/v1/payments/verify')[0] === ['intent' => $tpay->intent]);
check('a forged state token is refused the same way', outcome(fn () => harness_gateway($tronOnly)->validate(['t' => $pay['t'] . 'x'] + $state, [])) === 'json:{"done":false}');
$txid = substr(hexof('tron-tx-1', 32), 2);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $tpay->reference, 'tx_id' => $txid, 'amount' => '10.00', 'paid' => '10.000123'];
$event = ['id' => '0xe1', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $tpay->intent, 'reference' => $tpay->reference, 'tx_id' => $txid, 'amount' => '10.00']];
$paid = hook($tronOnly, $tpay->id, $event);
check('the Tron webhook is verified with the Tron API', count(api_calls('/tron/v1/payments/verify')) === 2 && (api_calls('/tron/v1/payments/verify')[1]['tx_id'] ?? '') === $txid);
check('...and recorded: the invoice paid, the Tron transaction as Tronscan shows it, reference tron:',
    is_array($paid) && $paid['transaction_id'] === $txid && $paid['reference_id'] === 'tron:' . $tpay->reference && ($paid['invoices'][0]['id'] ?? '') === '201' && $paid['amount'] === '10.00');
check('the pay page now hears it is recorded', outcome(fn () => harness_gateway($tronOnly)->validate($state, [])) === 'json:{"done":true}');
check('the same webhook again records nothing', hook($tronOnly, $tpay->id, $event) === null);
check('Blesta\'s success page: the same transaction, with its reference', ($s = harness_gateway($tronOnly)->success(['k' => $tpay->id], [])) && $s['transaction_id'] === $txid && $s['reference_id'] === 'tron:' . $tpay->reference);
check('a click on the paid offer says "already paid"', outcome(fn () => harness_gateway($tronOnly)->validate($pay, [])) === 'page:P2flux.paid_already');

echo "one-time, both networks\n";
api_reset();
$bpay = query($bview['pay_url']);
outcome(fn () => harness_gateway(['gas_mode' => 'true'] + $both)->validate($bpay, []));
$sent = api_calls('/v1/payments');
check('one Base payment that also takes USDT (tron_recipient), the no-ETH option as before', count($sent) === 1 && $sent[0]['recipient'] === $base
    && $sent[0]['tron_recipient'] === TRON_WALLET && $sent[0]['gas_payment_mode'] === 'payment_token' && api_calls('/tron/v1/payments') === []);
$dual = newest('pay');
$tronLeg = hexof('dual-tron-leg', 32);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'tx_hash' => $tronLeg, 'reference' => $dual->reference, 'amount' => '10.00', 'received' => '10.000231'];
$paid = hook($both, $dual->id, ['id' => '0xe2', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $dual->intent, 'reference' => $dual->reference, 'tx_hash' => $tronLeg]]);
check('paid on Tron: verified with the Base API (it decides the order\'s one payment)', count(api_calls('/v1/payments/verify')) === 1 && api_calls('/tron/v1/payments/verify') === []);
check('...recorded as the Tron transaction (no 0x), reference tron:', is_array($paid) && $paid['transaction_id'] === substr($tronLeg, 2) && $paid['reference_id'] === 'tron:' . $dual->reference);
$baseLeg = hexof('dual-base-leg', 32);
$GLOBALS['api']['verdict'] = ['valid' => true, 'tx_hash' => $baseLeg, 'reference' => $dual->reference, 'amount' => '10.00'];
check('a second payment on the other network never credits the invoice twice (even if an API said valid)',
    hook($both, $dual->id, ['id' => '0xe3', 'type' => 'payment.paid', 'data' => ['intent' => $dual->intent, 'reference' => $dual->reference, 'tx_hash' => $baseLeg]]) === null
    && row($dual->id)->tx_hash === substr($tronLeg, 2));
$g = harness_gateway($both);
$before = count($GLOBALS['api']['calls']);
check('the browser naming the other transaction records nothing, asks nothing', outcome(fn () => $g->validate(['a' => 'return', 'r' => $dual->reference, 'tx' => $baseLeg], [])) === 'returned:null'
    && count($GLOBALS['api']['calls']) === $before);
check('...and it is in the gateway log as money to check and refund', str_contains(json_encode($g->logs), 'another transaction for a paid invoice') && str_contains(json_encode($g->logs), $baseLeg));
$g = harness_gateway($both);
$g->validate(['a' => 'return', 'r' => $dual->reference, 'tx' => '0x' . substr($tronLeg, 2)], []);
check('the same transaction again is not a warning', !str_contains(json_encode($g->logs), 'another transaction'));

api_reset();
$bview2 = harness_gateway($both)->buildProcess(['client_id' => 7], 12.0, [['id' => 201, 'amount' => 12.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($both)->validate(query($bview2['pay_url']), []));
$dual2 = newest('pay');
$GLOBALS['api']['verdict'] = ['valid' => true, 'tx_hash' => $baseLeg, 'reference' => $dual2->reference, 'amount' => '12.00'];
$paid = invoke(harness_gateway($both), 'confirmReturn', row($dual2->id), $baseLeg);
check('paid on Base: recorded exactly as a Base payment (0x hash, plain reference)', is_array($paid) && $paid['transaction_id'] === $baseLeg && $paid['reference_id'] === $dual2->reference);

api_reset();
$bview3 = harness_gateway($both)->buildProcess(['client_id' => 7], 13.0, [['id' => 201, 'amount' => 13.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($both)->validate(query($bview3['pay_url']), []));
$dual3 = newest('pay');
$relay = hexof('relay-delivery', 32);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'coin_change' => true, 'tx_hash' => $relay, 'reference' => $dual3->reference, 'amount' => '13.00'];
$paid = invoke(harness_gateway($both), 'confirmReturn', row($dual3->id), $relay);
check('a coin change (USDT in, USDC delivered on Base) is a Base transaction', is_array($paid) && $paid['transaction_id'] === $relay && $paid['reference_id'] === $dual3->reference);

echo "stale pages\n";
$other = ['tron_recipient' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj'] + $both;
check('both: Tron wallet changed since render -> stale', P2fluxBridge::validTronWallet($other['tron_recipient'])
    && outcome(fn () => harness_gateway($other)->validate(query($bview['pay_url']), [])) === 'page:P2flux.!error.start.stale');
check('both -> Base only since render: the dual offer is stale', outcome(fn () => harness_gateway($baseOnly)->validate(query($bview['pay_url']), [])) === 'page:P2flux.!error.start.stale');
check('Tron only -> Base only since render: stale', outcome(fn () => harness_gateway($baseOnly)->validate(query($tview['subscribe_tron_url']), [])) === 'page:P2flux.!error.start.stale');
$forged = P2fluxBridge::sign('p2flux|harness-system-key', ['n' => 'tron'] + token_data($view['subscribe_url']));
check('a Tron subscription offer without its Tron wallet is refused', outcome(fn () => harness_gateway($both)->validate(['a' => 'subscribe', 't' => $forged], [])) === 'page:P2flux.!error.start.stale');

echo "subscriptions on Tron\n";
api_reset();
$sub = query($tview['subscribe_tron_url']);
$started = outcome(fn () => harness_gateway($tronOnly)->validate($sub, []));
$link = api_calls('/tron/v1/links')[0] ?? [];
$srow = newest('subscribe');
check('the Tron button makes a Tron subscription link to the Tron wallet', ($link['recipient'] ?? '') === TRON_WALLET && ($link['kind'] ?? '') === 'subscription'
    && ($link['period'] ?? 0) === 2592000 && ($link['amount'] ?? '') === '10.00' && str_contains($link['notify_url'] ?? '', 'a=hook&k=' . $srow->id) && api_calls('/v1/links') === []);
check('...its checkout is the link, tagged with the record', $started === 'redirect:https://pay-test.p2flux.com/#/link/' . rawurlencode($srow->link) . '~0x' . $srow->id);
check('...and the record is a Tron one by its tokens', P2fluxBridge::tronToken($srow->link) && P2fluxBridge::tronToken($srow->manage) && $srow->service_ids === '[77]');
$tag = '0x' . $srow->id;
const PAYER = 'TJCnKsPa7y5okkXvQAidZBzqx3QyQ6sxMW';
$owner = hexof('tron-owner', 32);
/** A Tron subscription event (data as core e209537 sends it) with the link's status set to match. */
$tronCharge = static function (string $sub, int $period, string $type = 'subscription.charged', array $extra = []) use ($srow, $tag): array {
    $GLOBALS['api']['subscribers'][$srow->link_id][$sub] = $extra + ['subscription_id' => $sub, 'payer' => PAYER, 'state' => 'active', 'last_period' => $period,
        'tag' => $tag, 'last_tx' => substr(hexof("ttx-$sub-$period", 32), 2), 'paid_count' => $period + 1];

    return ['id' => "0xs$period$type", 'type' => $type, 'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $sub, 'period_index' => $period] + ($type === 'subscription.held' ? ['reason' => 'NETWORK_FEE_HIGH'] : [])];
};
check('the pay page asks: not recorded yet', outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'state', 's' => 'subscribe', 't' => $sub['t']], [])) === 'json:{"done":false}');
$signup = hook($tronOnly, $srow->id, $tronCharge($owner, 0));
check('the signup charge (period 0) pays the invoice, Tron transaction, reference tron:', is_array($signup) && ($signup['invoices'][0]['id'] ?? '') === '201'
    && $signup['transaction_id'] === substr(hexof("ttx-$owner-0", 32), 2) && $signup['reference_id'] === 'tron:' . $owner . ':0' && $signup['amount'] === '10.00');
check('...confirmed with the Tron link status, not the Base one', count(api_calls('/tron/v1/links/status')) === 1 && api_calls('/v1/links/status') === []);
check('the pay page now hears it', outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'state', 's' => 'subscribe', 't' => $sub['t']], [])) === 'json:{"done":true}');
$renewal = hook($tronOnly, $srow->id, $tronCharge($owner, 1));
check('a renewal is credit (Blesta applies it to the renewal invoice)', is_array($renewal) && $renewal['invoices'] === null && $renewal['reference_id'] === 'tron:' . $owner . ':1');
check('the same renewal again records nothing', hook($tronOnly, $srow->id, $tronCharge($owner, 1)) === null);
$GLOBALS['api']['subscribers'][$srow->link_id][$owner]['last_period'] = 2;
check('an older period announced after a newer one is not credited (NOT_CURRENT)', hook($tronOnly, $srow->id, ['id' => '0xold', 'type' => 'subscription.charged',
    'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $owner, 'period_index' => 1]]) === null);
$g = harness_gateway($tronOnly);
$held = invoke($g, 'confirmHook', row($srow->id), json_encode($tronCharge($owner, 2, 'subscription.held')));
check('a held renewal records nothing (the invoice stays open: Blesta\'s suspension settings apply)', $held === null && http_response_code() === 200);
check('...and is in the gateway log as a failure with its reason', (bool) array_filter($g->logs, static fn ($l) => $l[1] === false && str_contains((string) $l[2], 'renewal_on_hold') && str_contains((string) $l[2], 'NETWORK_FEE_HIGH')));
$GLOBALS['api']['subscribers'][$srow->link_id][$owner]['last_tx'] = null;
$learned = hook($tronOnly, $srow->id, ['id' => '0xl', 'type' => 'subscription.charged', 'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $owner, 'period_index' => 2]]);
check('a renewal without a transaction is still credited once', is_array($learned) && $learned['transaction_id'] === $owner . ':2' && $learned['reference_id'] === 'tron:' . $owner . ':2');
$stranger = hexof('tron-stranger', 32);
// Another wallet, even with this record's tag (the client shared the checkout address): not a replacement.
check('a stranger on the same link is not credited', hook($tronOnly, $srow->id, $tronCharge($stranger, 0, 'subscription.charged', ['payer' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj'])) === null);
check('...and is stopped on Tron', in_array($stranger, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true) && api_calls('/v1/links/stop') === []);
putenv('HARNESS_MODELS={"Services":{"77":{"status":"canceled"}}}');
$after = hook($tronOnly, $srow->id, $tronCharge($owner, 3));
check('a charge after the service was cancelled is credit, and collection stops', is_array($after) && $after['invoices'] === null
    && in_array($owner, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true));
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');

echo "subscriptions with both networks: one link, the wallet decides\n";
api_reset();
$dsub = query($bview['subscribe_url']);
$started = outcome(fn () => harness_gateway($both)->validate($dsub, []));
$dlink = api_calls('/v1/links')[0] ?? [];
$drow = newest('subscribe');
check('ONE Base link with the Tron wallet, for this client alone (single)', count(api_calls('/v1/links')) === 1 && ($dlink['recipient'] ?? '') === $base
    && ($dlink['tron_recipient'] ?? '') === TRON_WALLET && ($dlink['single'] ?? null) === true && api_calls('/tron/v1/links') === []);
check('...its checkout is the link, tagged with the record; the record is a both-networks one', $started === 'redirect:https://pay-test.p2flux.com/#/link/' . rawurlencode($drow->link) . '~0x' . $drow->id
    && P2fluxBridge::dualLink($drow->link) && !P2fluxBridge::tronToken($drow->link));
$downer = hexof('dual-owner', 32);
$dualCharge = static function (string $sub, int $period, string $network, ?object $on = null) use ($drow): array {
    $on ??= $drow;
    $GLOBALS['api']['subscribers'][$on->link_id][$sub] = ['subscription_id' => $sub, 'payer' => $network === 'tron' ? PAYER : '0x' . str_repeat('cd', 20), 'state' => 'active',
        'last_period' => $period, 'tag' => '0x' . $on->id, 'last_tx' => $network === 'tron' ? substr(hexof("dtx-$sub-$period", 32), 2) : hexof("dtx-$sub-$period", 32), 'paid_count' => $period + 1, 'network' => $network];

    return ['id' => "0xd$period$network", 'type' => 'subscription.charged', 'data' => ['network' => $network, 'link_id' => $on->link_id, 'subscription_id' => $sub, 'period_index' => $period]];
};
$dsignup = hook($both, $drow->id, $dualCharge($downer, 0, 'tron'));
check('a TronLink signup: recorded as a Tron charge (tron: reference, Tron transaction), confirmed with the Base link status', is_array($dsignup)
    && $dsignup['reference_id'] === 'tron:' . $downer . ':0' && $dsignup['transaction_id'] === substr(hexof("dtx-$downer-0", 32), 2) && ($dsignup['invoices'][0]['id'] ?? '') === '201'
    && count(api_calls('/v1/links/status')) === 1 && api_calls('/tron/v1/links/status') === []);
check('...the network is kept on the record, and the status shows USDT on Tron', row($drow->id)->reference === 'tron'
    && invoke(harness_gateway($both), 'subscriptionStatus', row($drow->id), 'monthly')['network'] === 'Tron');
$drenewal = hook($both, $drow->id, $dualCharge($downer, 1, 'tron'));
check('...its renewal is credit, once', is_array($drenewal) && $drenewal['reference_id'] === 'tron:' . $downer . ':1' && hook($both, $drow->id, $dualCharge($downer, 1, 'tron')) === null);
check('round 3: a second automatic payment is not offered while this one collects', harness_gateway($both)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur])['subscribed'] ?? false);
check('...nor started from an old page', outcome(fn () => harness_gateway($both)->validate($dsub, [])) === 'page:P2flux.subscribed_already');
api_reset();
putenv('HARNESS_MODELS={"Invoices":{"202":{"id_code":"INV-202","line_items":[{"service_id":78}]}},"Services":{"78":{"status":"active"}}}');
$bview4 = harness_gateway($both)->buildProcess(['client_id' => 8], 10.0, [['id' => 202, 'amount' => 10.0]], ['description' => 'Invoice #202', 'recur' => $recur]);
outcome(fn () => harness_gateway($both)->validate(query($bview4['subscribe_url']), []));
$brow = newest('subscribe');
$bowner = hexof('dual-base-owner', 32);
$bsignup = hook($both, $brow->id, $dualCharge($bowner, 0, 'base', $brow));
check('an EVM signup on the same kind of link: a Base charge (no tron: prefix), network base kept', is_array($bsignup) && $bsignup['reference_id'] === $bowner . ':0'
    && $bsignup['transaction_id'] === hexof("dtx-$bowner-0", 32) && row($brow->id)->reference === 'base');
api_reset();
$GLOBALS['api']['no_dual_subscriptions'] = true;
putenv('HARNESS_MODELS={"Invoices":{"203":{"id_code":"INV-203","line_items":[{"service_id":79}]}},"Services":{"79":{"status":"active"}}}');
$bview5 = harness_gateway($both)->buildProcess(['client_id' => 10], 10.0, [['id' => 203, 'amount' => 10.0]], ['description' => 'Invoice #203', 'recur' => $recur]);
$g = harness_gateway($both);
$fallback = outcome(fn () => $g->validate(query($bview5['subscribe_url']), []));
$calls = api_calls('/v1/links');
check('an API without dual subscriptions: a USDC (Base) link instead, logged', str_starts_with($fallback, 'redirect:') && count($calls) === 2 && isset($calls[0]['tron_recipient'])
    && !isset($calls[1]['tron_recipient']) && !isset($calls[1]['single']) && logged($g, 'no subscriptions that take both coins', true));
unset($GLOBALS['api']['no_dual_subscriptions']);
// These signups are done with: stopped, so the later per-service rules start from the Tron-only ones alone.
foreach ([$drow->id, $brow->id] as $done) {
    HarnessRecord::instance()->where('id', '=', $done)->update('p2flux_records', ['state' => 'stopped']);
}
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');

echo "refunds\n";
api_reset();
$g = harness_gateway($both);
$g->refund($tpay->reference, '0x' . $txid, 10.0);
check('Base transaction: unsupported, as before, no API call', $g->Input->errors() === ['gateway' => ['unsupported' => 'unsupported']] && $GLOBALS['api']['calls'] === []);
$e = null;
try {
    invoke(harness_gateway($both), 'client', 'test')->prepareRefund(['intent' => $tpay->intent, 'tx_id' => $txid], '10000000');
} catch (P2FluxBlesta\Vendor\P2Flux\P2FluxException $e) {
}
check('the scripted Tron API refuses a push refund without a merchant token, as e209537 does', $e && $e->status === 'EXCHANGE_NOT_SELLER' && ($e->raw['reason'] ?? '') === 'MERCHANT_TOKEN_REQUIRED');
api_reset();
$g = harness_gateway($both);
$result = $g->refund('tron:' . $tpay->reference, $txid, 10.0);
$message = json_encode($g->Input->errors(), JSON_UNESCAPED_SLASHES);
preg_match('#https://billing\.example\.com/callback/gw/1/p2flux/\?a=refund&t=([^\]\s"]+)#', $message, $m);
$rt = urldecode($m[1] ?? '');
check('Tron payment: Refund records nothing and asks P2Flux nothing (a merchant token is needed)', $result === null && $GLOBALS['api']['calls'] === []
    && str_contains($message, 'P2flux.!error.refund.tron_page'));
check('...it names the gateway\'s refund page for this payment, for an hour', ($d = P2fluxBridge::open('p2flux|harness-system-key', $rt)) !== null
    && $d['rf'] === $tpay->id && $d['x'] > time() + 3500 && $d['x'] <= time() + 3600);
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, $txid, 4.0);
check('part of the payment: by hand (Blesta marks the whole transaction refunded), no call', str_contains(json_encode($g->Input->errors()), 'refund.full_only') && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $dual->reference, substr($tronLeg, 2), 10.0);
check('A: both-networks payment paid on Tron: the refund page too (no call yet)', str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.tron_page') && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $owner . ':1', $renewal['transaction_id'], 10.0);
check('Tron subscription charge: by hand, no call', str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.tron_manual') && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, substr(hexof('x', 32), 2), 10.0);
check('a transaction that is not the recorded one: by hand, no call', str_contains(json_encode($g->Input->errors()), 'tron_manual') && $GLOBALS['api']['calls'] === []);

$rp = static fn (array $post) => outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], $post + ['t' => $rt]));
$page = outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $rt], []));
$vars = json_decode(substr($page, strlen('output:')), true) ?: [];
check('the refund page: amount, payment, the Tron wallet, not refunded', str_starts_with($page, 'output:') && $vars['amount'] === '10.00' && $vars['tx'] === $txid
    && $vars['wallet'] === TRON_WALLET && $vars['refunded'] === false && $vars['origin'] === 'https://pay-test.p2flux.com');
$late = P2fluxBridge::sign('p2flux|harness-system-key', ['rf' => $tpay->id, 'co' => 1, 'x' => time() - 1]);
check('an expired or forged link: no page, no call', outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $late], [])) === 'page:P2flux.refund.expired'
    && $rp(['do' => 'sign', 't' => $rt . 'x']) === 'json:{"error":"expired"}' && $GLOBALS['api']['calls'] === []);
$other = P2fluxBridge::sign('p2flux|harness-system-key', ['rf' => $dual2->id, 'co' => 1, 'x' => time() + 600]);
check('a link for a both-networks payment paid in USDC on Base (refunded as before, not here): refused', $rp(['do' => 'sign', 't' => $other]) === 'json:{"error":"expired"}');
check('the token rides in the POST body only (a link with it in the query does nothing)', outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $rt], ['do' => 'sign'])) === 'json:{"error":"expired"}');
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
check('a POST from another origin is refused', $rp(['do' => 'sign']) === 'json:{"error":"forbidden"}');
$_SERVER['HTTP_ORIGIN'] = 'https://billing.example.com';
$sign = json_decode(substr($rp(['do' => 'sign']), 5), true);
check('sign: the Tron merchant-token message for the store\'s Tron wallet (Nile, the Tron API\'s origin)', ($sign['wallet'] ?? '') === TRON_WALLET
    && ($sign['message'] ?? '') === P2FluxBlesta\Vendor\P2Flux\P2FluxClient::tronMerchantTokenMessage(NILE, TRON_WALLET, $sign['issued_at'], 'https://api-test.p2flux.com')
    && $GLOBALS['api']['calls'] === []);
unset($_SERVER['HTTP_ORIGIN']);
$sig = '0x' . str_repeat('ab', 65);
check('prepare: another wallet, an old or a malformed signature is refused before any call',
    $rp(['do' => 'prepare', 'wallet' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj', 'issued_at' => time(), 'signature' => $sig]) === 'json:{"error":"signature"}'
    && $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time() - 300, 'signature' => $sig]) === 'json:{"error":"signature"}'
    && $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => '0x12']) === 'json:{"error":"signature"}' && $GLOBALS['api']['calls'] === []);
check('prepare: a signature P2Flux does not accept says so, nothing prepared',
    $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => '0x' . str_repeat('AB', 65)]) === 'json:{"error":"api","code":"INVALID_SIGNATURE"}'
    && api_calls('/tron/v1/refunds/prepare') === [] && row($tpay->id)->state === 'paid');
$GLOBALS['api']['refund_error'] = 'REFUND_PAYER_UNSUPPORTED';
check('prepare refused by P2Flux: said, and the payment is free again (nothing was prepared)',
    $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig]) === 'json:{"error":"api","code":"REFUND_PAYER_UNSUPPORTED"}'
    && row($tpay->id)->state === 'paid');
api_reset();
$g = harness_gateway($both);
$prepared = outcome(fn () => $g->validate(['a' => 'refund'], ['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig, 't' => $rt]));
$prep = api_calls('/tron/v1/refunds/prepare')[0] ?? [];
check('prepare: the signature becomes a merchant token, sent with this one prepare (intent, tx id, the full amount)',
    count(api_calls('/tron/v1/merchant-token')) === 1 && ($prep['intent'] ?? '') === $tpay->intent && ($prep['tx_id'] ?? '') === $txid && ($prep['amount'] ?? '') === '10000000'
    && ($GLOBALS['api']['headers']['/tron/v1/refunds/prepare'][0]['p2flux-merchant-token'] ?? '') === MERCHANT_TOKEN);
check('...the answer is P2Flux\'s refund page; nothing recorded; the token is in no log', $prepared === 'json:' . json_encode(['url' => 'https://pay-test.p2flux.com/#/refund/p2trefund1.k1.e30.mac'])
    && str_starts_with(row($tpay->id)->state, 'rf:') && !str_contains(json_encode($g->logs), MERCHANT_TOKEN));
check('...the token went to the Tron API only for that call', ($GLOBALS['api']['headers']['/tron/v1/merchant-token'][0]['p2flux-merchant-token'] ?? null) === null);
api_reset();
check('a second prepare while that refund may still be sent: refused before any call (never two refund pages)',
    str_starts_with($o = $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig]), 'json:{"status":"open"') && str_contains($o, 'P2flux.refund.open_already')
    && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, $txid, 10.0);
check('...Refund in Blesta meanwhile gives the page again (to paste the transaction)', str_contains(json_encode($g->Input->errors()), 'refund.tron_page'));
HarnessRecord::instance()->where('id', '=', $tpay->id)->update('p2flux_records', ['state' => 'rf:' . (time() - 1201)]);
check('...after 20 minutes (P2Flux\'s refund token has expired) a new one can be prepared',
    str_starts_with($rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig]), 'json:{"url"') && count(api_calls('/tron/v1/refunds/prepare')) === 1
    && (int) substr(row($tpay->id)->state, 3) >= time() - 5);
$other = ['tron_recipient' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj'] + $both;
$sign2 = json_decode(substr(outcome(fn () => harness_gateway($other)->validate(['a' => 'refund'], ['do' => 'sign', 't' => $rt])), 5), true);
$page2 = json_decode(substr(outcome(fn () => harness_gateway($other)->validate(['a' => 'refund', 't' => $rt], [])), 7), true);
check('the Tron wallet setting changed since: the page and the message name the wallet the payment went to', ($sign2['wallet'] ?? '') === TRON_WALLET && ($page2['wallet'] ?? '') === TRON_WALLET);
$rtx = substr(hexof('refund-tx', 32), 2);
api_reset();
check('verify: still confirming (Tron CONFIRMING) -> wait, nothing recorded', $rp(['do' => 'verify', 'tx' => '0x' . $rtx]) === 'json:{"status":"confirming"}' && str_starts_with(row($tpay->id)->state, 'rf:'));
$v = api_calls('/tron/v1/refunds/verify')[0] ?? [];
check('...asked with the payment, the full amount and the refund transaction (bare)', ($v['intent'] ?? '') === $tpay->intent && ($v['tx_id'] ?? '') === $txid
    && ($v['refund_amount'] ?? '') === '10000000' && ($v['refund_tx_id'] ?? '') === $rtx);
$GLOBALS['api']['refund_verdict'] = [409, ['error' => 'REFUND_TRANSACTION_MISMATCH']];
$g = harness_gateway($both);
check('verify: another transfer -> not recorded, logged', outcome(fn () => $g->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtx, 't' => $rt])) === 'json:{"status":"mismatch","code":"REFUND_TRANSACTION_MISMATCH"}'
    && str_starts_with(row($tpay->id)->state, 'rf:') && $g->logs !== [] && $g->logs[0][1] === false);
$GLOBALS['api']['refund_verdict'] = [200, ['network' => 'tron', 'status' => 'PENDING']];
check('verify: any answer but REFUNDED records nothing', $rp(['do' => 'verify', 'tx' => $rtx]) === 'json:{"status":"mismatch","code":"PENDING"}' && str_starts_with(row($tpay->id)->state, 'rf:'));
$GLOBALS['api']['refund_verdict'] = [200, ['network' => 'tron', 'status' => 'REFUNDED', 'state' => 'refunded', 'refund_tx_id' => $rtx]];
$done = outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtx, 't' => $rt]));
$r = json_decode(substr($done, strlen('returned:')), true);
check('verify: REFUNDED -> Blesta marks the payment\'s own transaction refunded (no invoice re-applied)', ($r['status'] ?? '') === 'refunded' && $r['transaction_id'] === $txid
    && $r['reference_id'] === 'tron:' . $tpay->reference && $r['amount'] === '10.00' && $r['invoices'] === null && $r['client_id'] === 7 && row($tpay->id)->state === 'refunded');
api_reset();
check('...once: the same refund again (another tab) records nothing and asks nothing', $rp(['do' => 'verify', 'tx' => $rtx]) === 'json:{"status":"refunded"}' && $GLOBALS['api']['calls'] === []);
check('...nor can a second refund be prepared', $rp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig]) === 'json:{"status":"refunded"}' && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, $txid, 10.0);
check('...and Refund in Blesta says it is refunded already', str_contains(json_encode($g->Input->errors()), 'refund.done'));
putenv('HARNESS_MODELS={"Transactions":{"' . $txid . '":{"status":"approved"}}}');
$again = outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtx, 't' => $rt]));
check('marked refunded but Blesta\'s transaction is not (its edit failed): handed to Blesta again, no API call',
    str_contains($again, '"status":"refunded"') && str_starts_with($again, 'returned:') && $GLOBALS['api']['calls'] === []);
putenv('HARNESS_MODELS={"Transactions":{"' . $txid . '":{"status":"refunded"}}}');
check('...once Blesta\'s transaction is refunded: only the answer', $rp(['do' => 'verify', 'tx' => $rtx]) === 'json:{"status":"refunded"}');
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');
HarnessRecord::instance()->where('id', '=', $tpay->id)->update('p2flux_records', ['state' => 'paid']);
$GLOBALS['api']['refund_verdict'] = [200, ['network' => 'tron', 'status' => 'REFUNDED']];
$a = harness_gateway($both);
$first = outcome(fn () => $a->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtx, 't' => $rt]));
$second = outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtx, 't' => $rt]));
check('two verifies of one refund: one refunded transaction', str_starts_with($first, 'returned:') && $second === 'json:{"status":"refunded"}');
$stale = row($tpay->id);
$stale->state = 'paid'; // read before a parallel request marked it refunded
check('...even when both read the payment before either marked it (the mark is atomic)',
    outcome(fn () => invoke(harness_gateway($both), 'refundVerify', ['record' => $stale, 'dup' => false, 'tron' => true, 'wallet' => TRON_WALLET, 'units' => '10000000',
        'original' => ['intent' => $tpay->intent, 'tx_id' => $txid]], $rtx)) === 'json:{"status":"refunded"}');
$g = harness_gateway($both);
check('a webhook for a refunded payment changes nothing', outcome(fn () => $g->validate(['a' => 'hook', 'k' => $tpay->id], [])) === 'returned:null' && row($tpay->id)->state === 'refunded');

echo "Tron payment without a webhook, and lost webhooks\n";
$memo = sys_get_temp_dir() . '/' . P2flux::RECOVER_MEMO . md5('harness-system-key|1');
api_reset();
$GLOBALS['api']['no_watch'] = true;
$nview = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 11.0, [['id' => 201, 'amount' => 11.0]], ['description' => 'Invoice #201']);
$before = count(rows());
$g = harness_gateway($tronOnly);
check('Tron only, P2Flux cannot watch the payment: the checkout is not opened (try later)', outcome(fn () => $g->validate(query($nview['pay_url']), [])) === 'page:P2flux.!error.start.unavailable'
    && count(rows()) === $before && str_contains(json_encode($g->logs), 'no webhook for this Tron payment'));
$nb = harness_gateway($both)->buildProcess(['client_id' => 7], 11.0, [['id' => 201, 'amount' => 11.0]], ['description' => 'Invoice #201']);
check('...a Base payment (both networks) still opens, as in 1.1.0 (the browser reports it)', str_starts_with(outcome(fn () => harness_gateway($both)->validate(query($nb['pay_url']), [])), 'redirect:'));
api_reset();
$lview = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 14.0, [['id' => 201, 'amount' => 14.0]], ['description' => 'Invoice #201']);
$lpay = query($lview['pay_url']);
outcome(fn () => harness_gateway($tronOnly)->validate($lpay, []));
$lrow = newest('pay');
$lstate = ['a' => 'state', 's' => 'pay', 't' => $lpay['t']];
@unlink($memo);
api_reset();
check('the pay page asks: the Tron API is asked once', outcome(fn () => harness_gateway($tronOnly)->validate($lstate, [])) === 'json:{"done":false}'
    && count(api_calls('/tron/v1/payments/verify')) === 1);
check('...and not again within 30 s, however often the page asks', outcome(fn () => harness_gateway($tronOnly)->validate($lstate, [])) === 'json:{"done":false}'
    && count(api_calls('/tron/v1/payments/verify')) === 1);
HarnessRecord::instance()->where('id', '=', $lrow->id)->update('p2flux_records', ['state' => 'ask:' . (time() - 31)]);
$GLOBALS['api']['order_status'] = 'late';
$g = harness_gateway($tronOnly);
check('paid after the window (late): nothing recorded', outcome(fn () => $g->validate($lstate, [])) === 'json:{"done":false}' && empty(row($lrow->id)->tx_hash));
check('...but logged for the merchant, as a failure, with what to do', (bool) array_filter($g->logs, static fn ($l) => $l[1] === false && str_contains((string) $l[2], '"notice":"payment.late"')
    && str_contains((string) $l[2], 'see the payment in P2Flux')));
HarnessRecord::instance()->where('id', '=', $lrow->id)->update('p2flux_records', ['state' => 'ask:' . (time() - 31)]);
$ltx = substr(hexof('lost-webhook', 32), 2);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $lrow->reference, 'tx_id' => $ltx, 'amount' => '14.00'];
$got = outcome(fn () => harness_gateway($tronOnly)->validate($lstate, []));
$r = json_decode(substr($got, 9), true);
check('the webhook never came: the pay page\'s ask records the payment (verified by the API)', ($r['transaction_id'] ?? '') === $ltx && $r['reference_id'] === 'tron:' . $lrow->reference
    && ($r['invoices'][0]['id'] ?? '') === '201' && row($lrow->id)->tx_hash === $ltx);
api_reset();
check('...the page\'s next ask hears "done", no API call', outcome(fn () => harness_gateway($tronOnly)->validate($lstate, [])) === 'json:{"done":true}' && $GLOBALS['api']['calls'] === []);
$old = P2fluxBridge::sign('p2flux|harness-system-key', ['x' => time() - 3601] + P2fluxBridge::open('p2flux|harness-system-key', $lpay['t']));
check('a pay page token over a day old cannot ask any more', outcome(fn () => harness_gateway($tronOnly)->validate(['t' => $old] + $lstate, [])) === 'json:{"done":false}');

// The recovery pass: the client closed the page, the webhook never came.
api_reset();
$rows3 = [];
foreach ([15.0, 16.0, 17.0, 18.0] as $amt) {
    $v = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], $amt, [['id' => 201, 'amount' => $amt]], ['description' => 'Invoice #201']);
    outcome(fn () => harness_gateway($tronOnly)->validate(query($v['pay_url']), []));
    $rows3[] = newest('pay');
}
foreach ($rows3 as $x) {
    HarnessRecord::instance()->where('id', '=', $x->id)->update('p2flux_records', ['created' => time() - 7200]);
}
@unlink($memo);
api_reset();
$base1 = newest('pay');
$g = harness_gateway($tronOnly);
check('a webhook with nothing to record runs the pass: at most three payments asked, nothing found', outcome(fn () => $g->validate(['a' => 'hook', 'k' => $rows3[0]->id], [])) === 'returned:null'
    && count(api_calls('/tron/v1/payments/verify')) === 3);
api_reset();
@unlink($memo);
check('...an asked payment is not asked again soon (a quarter of its age, at least 10 minutes)', outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'hook', 'k' => $rows3[0]->id], [])) === 'returned:null'
    && count(api_calls('/tron/v1/payments/verify')) === 1 && api_calls('/tron/v1/payments/verify')[0]['intent'] === $rows3[3]->intent);
api_reset();
foreach ($rows3 as $x) {
    HarnessRecord::instance()->where('id', '=', $x->id)->update('p2flux_records', ['state' => null]);
}
check('...and the pass runs at most once a minute', outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'hook', 'k' => $rows3[0]->id], [])) === 'returned:null' && $GLOBALS['api']['calls'] === []);
foreach ($rows3 as $x) {
    HarnessRecord::instance()->where('id', '=', $x->id)->update('p2flux_records', ['state' => 'ask:' . time()]);
}
HarnessRecord::instance()->where('id', '=', $rows3[1]->id)->update('p2flux_records', ['state' => 'ask:' . (time() - 1900)]);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $rows3[1]->reference, 'tx_id' => substr(hexof('pass', 32), 2), 'amount' => '16.00',
    'paid' => '16.50'];
@unlink($memo);
$g = harness_gateway($tronOnly);
$got = outcome(fn () => $g->validate(['a' => 'hook', 'k' => $rows3[0]->id], []));
check('...a payment found paid is recorded by the pass (one per request)', str_contains($got, '"transaction_id":"' . substr(hexof('pass', 32), 2) . '"') && str_contains($got, '"amount":"16.00"')
    && !empty(row($rows3[1]->id)->tx_hash));
check('...with more than was asked: the extra logged, not credited', logged($g, '"extra_units":500000', true) && str_contains($got, '"amount":"16.00"'));
@unlink($memo);
api_reset();
foreach ($rows3 as $x) {
    HarnessRecord::instance()->where('id', '=', $x->id)->update('p2flux_records', ['state' => null, 'expires' => time() - 3 * 86400]);
}
outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'hook', 'k' => $rows3[0]->id], []));
check('...payments that expired over two days ago are left alone', $GLOBALS['api']['calls'] === []);
@unlink($memo);

echo "Tron events that pay no invoice (late, underpaid, possible, overpaid)\n";
api_reset();
$pair = sodium_crypto_sign_keypair();
$b64 = static fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
$GLOBALS['api']['keys'] = [['kid' => 'k1', 'alg' => 'Ed25519', 'public_key' => $b64(sodium_crypto_sign_publickey($pair))]];
$signHook = static fn (string $body) => 't=' . time() . ',kid=k1,v1=' . $b64(sodium_crypto_sign_detached(time() . ".$body", sodium_crypto_sign_secretkey($pair)));
$mview = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 19.0, [['id' => 201, 'amount' => 19.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($mview['pay_url']), []));
$mrow = newest('pay');
$ev = static fn (string $type, array $data = []) => json_encode(['id' => '0x' . $type, 'type' => $type, 'data' => ['network' => 'tron', 'intent' => $mrow->intent, 'reference' => $mrow->reference] + $data]);
/** A notice event as P2Flux sends it ($signed false: the same body with no signature, as anyone could POST it). */
$notice = static function (string $body, bool $signed = true, ?object $row = null) use ($tronOnly, $mrow, $signHook) {
    http_response_code(200);
    $_SERVER['HTTP_P2FLUX_SIGNATURE'] = $signed ? $signHook($body) : '';
    $g = harness_gateway($tronOnly);
    $result = invoke($g, 'confirmHook', $row ?? row($mrow->id), $body);
    unset($_SERVER['HTTP_P2FLUX_SIGNATURE']);

    return [$result, $g, http_response_code()];
};
$GLOBALS['api']['order_status'] = 'underpaid';
$before = count($GLOBALS['api']['calls']);
[$res, $g, $code] = $notice($ev('payment.underpaid', ['missing_units' => '90000000']), false);
check('an unsigned notice: 401, nothing logged, no Tron API call', $res === null && $code === 401 && $g->logs === [] && api_calls('/tron/v1/payments/verify') === []);
$body = $ev('payment.underpaid');
$_SERVER['HTTP_P2FLUX_SIGNATURE'] = $signHook($body . ' ');
http_response_code(200);
$g = harness_gateway($tronOnly);
invoke($g, 'confirmHook', row($mrow->id), $body);
unset($_SERVER['HTTP_P2FLUX_SIGNATURE']);
check('a notice with a bad signature: 401, nothing logged, no Tron API call', http_response_code() === 401 && $g->logs === [] && api_calls('/tron/v1/payments/verify') === []);
[$res, $g] = $notice($ev('payment.underpaid', ['missing_units' => '90000000']));
check('underpaid inside the payment window: nothing to tell yet (the rest may come), nothing recorded', $res === null && $g->logs === [] && empty(row($mrow->id)->tx_hash));
HarnessRecord::instance()->where('id', '=', $mrow->id)->update('p2flux_records', ['expires' => time() - 60]);
[$res, $g] = $notice($ev('payment.underpaid', ['missing_units' => '90000000']), true, row($mrow->id));
check('underpaid after the window: confirmed with the Tron API, logged with what to do, nothing recorded', $res === null && empty(row($mrow->id)->tx_hash)
    && logged($g, '"notice":"payment.underpaid"', true) && logged($g, 'see the payment in P2Flux', true));
check('...and none of the event\'s own numbers', !logged($g, '90000000'));
$GLOBALS['api']['order_status'] = 'none';
[, $g] = $notice($ev('payment.possible'));
check('an event the API does not confirm is logged as not confirmed, with no advice', logged($g, '"confirmed":false', true) && !logged($g, 'accept it'));
$otx = substr(hexof('overpaid', 32), 2);
// The real Tron verdict: amount (the price) and paid (what arrived); no extra_units.
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $mrow->reference, 'tx_id' => $otx, 'amount' => '19.00', 'paid' => '25.00'];
[$res, $g] = $notice($ev('payment.overpaid', ['extra_units' => '90000000', 'tx_id' => $otx]), true, row($mrow->id));
check('overpaid before payment.paid arrived: the invoice is paid once, exactly', is_array($res) && $res['amount'] === '19.00' && $res['transaction_id'] === $otx && ($res['invoices'][0]['id'] ?? '') === '201');
check('...and the extra, from the API (paid - amount = 6 USDT), is logged for the merchant, never credited', logged($g, '"extra_units":6000000', true)
    && logged($g, '"notice":"payment.overpaid"', true) && !logged($g, '90000000'));
check('...payment.paid after it records nothing', hook($tronOnly, $mrow->id, ['id' => '0xpaid', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $mrow->intent, 'reference' => $mrow->reference, 'tx_id' => $otx]]) === null);
[$res, $g] = $notice($ev('payment.overpaid'));
check('...the overpaid event again (the invoice paid): logged again, nothing recorded', $res === null && logged($g, 'payment.overpaid', true));
[$res, $g] = $notice($ev('payment.overpaid'), false);
check('...unsigned on a paid invoice: 401, nothing logged', $res === null && $g->logs === []);
// Review 2 P1: a client who paid exactly forges "overpaid by 90 USDT" (signed events only; the API decides the number).
api_reset();
$xv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 22.0, [['id' => 201, 'amount' => 22.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($xv['pay_url']), []));
$xrow = newest('pay');
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $xrow->reference, 'tx_id' => substr(hexof('exact', 32), 2), 'amount' => '22.00', 'paid' => '22.00'];
hook($tronOnly, $xrow->id, ['id' => '0xx', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $xrow->intent, 'reference' => $xrow->reference]]);
$forged = json_encode(['id' => '0xf', 'type' => 'payment.overpaid', 'data' => ['extra_units' => '90000000', 'paid' => '112.00']]);
[, $g] = $notice($forged, false, row($xrow->id));
check('a forged unsigned "overpaid" on an exactly paid invoice: nothing logged', $g->logs === []);
[, $g] = $notice($forged, true, row($xrow->id));
check('...even signed, an exact payment is no overpayment: not confirmed, no refund advice', logged($g, '"confirmed":false', true) && !logged($g, 'refund it'));

echo "coin change into a Tron payment\n";
api_reset();
$cview = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 21.0, [['id' => 201, 'amount' => 21.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($cview['pay_url']), []));
$crow = newest('pay');
$ctx = substr(hexof('cc-tron', 32), 2);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'coin_change' => true, 'reference' => $crow->reference, 'tx_id' => $ctx, 'amount' => '21.00'];
$paid = hook($tronOnly, $crow->id, ['id' => '0xcc', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $crow->intent, 'reference' => $crow->reference, 'tx_id' => $ctx]]);
check('a coin change into a Tron payment (USDC in, USDT delivered on Tron) is a Tron transaction', is_array($paid) && $paid['transaction_id'] === $ctx && $paid['reference_id'] === 'tron:' . $crow->reference);

echo "one automatic payment per service\n";
api_reset();
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]},"202":{"id_code":"INV-202","line_items":[{"service_id":77}]},"203":{"id_code":"INV-203","line_items":[{"service_id":99}]}},"Services":{"77":{"status":"active"},"99":{"status":"active"}}}');
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active', 'subscription_id' => $owner]);
$cv = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 202, 'amount' => 10.0]], ['description' => 'Invoice #202', 'recur' => $recur]);
check('an active automatic payment (Tron) covers the service: no subscribe button, on Base either; Pay stays', array_column($cv['buttons'], 'subscribe') === [false]
    && ($cv['subscribed'] ?? false) === true && !isset($cv['subscribe_url']));
$cv = harness_gateway($both)->buildProcess(['client_id' => 7], 10.0, [['id' => 203, 'amount' => 10.0]], ['description' => 'Invoice #203', 'recur' => $recur]);
check('another service: offered', count(array_filter(array_column($cv['buttons'], 'subscribe'))) === 1 && !isset($cv['subscribed']));
$cv = harness_gateway($both)->buildProcess(['client_id' => 8], 10.0, [['id' => 202, 'amount' => 10.0]], ['description' => 'Invoice #202', 'recur' => $recur]);
check('another client: offered', count(array_filter(array_column($cv['buttons'], 'subscribe'))) === 1);
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'stopped']);
// Signups started earlier in this run and never signed are older than the signing window here (they would hold the service).
foreach (rows() as $r) {
    if ($r['kind'] === 'subscribe' && empty($r['subscription_id'])) {
        HarnessRecord::instance()->where('id', '=', $r['id'])->update('p2flux_records', ['created' => time() - 3600]);
    }
}
$cv = harness_gateway($both)->buildProcess(['client_id' => 7], 10.0, [['id' => 202, 'amount' => 10.0]], ['description' => 'Invoice #202', 'recur' => $recur]);
check('once it is stopped: offered again', count(array_filter(array_column($cv['buttons'], 'subscribe'))) === 1);
// The Tron-link rules below, on a Tron-only gateway (a both-networks one makes one dual link: tested above).
$cv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 202, 'amount' => 10.0]], ['description' => 'Invoice #202', 'recur' => $recur]);
// A page opened while nothing collected ($cv above), clicked once one collects: refused, no link (senior round 3).
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active']);
$links0 = count(api_calls('/tron/v1/links')) + count(api_calls('/v1/links'));
check('a stale page\'s subscribe button while an automatic payment collects: refused, no new link',
    outcome(fn () => harness_gateway($tronOnly)->validate(query($cv['buttons'][1]['url']), [])) === 'page:P2flux.subscribed_already' && count(api_calls('/tron/v1/links')) + count(api_calls('/v1/links')) === $links0);
// A link opened while nothing collected, signed after another one started collecting: the new one is stopped, never the old.
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'stopped']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($cv['buttons'][1]['url']), []));
$second = newest('subscribe');
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active']);
$secondSub = hexof('second-sub', 32);
$GLOBALS['api']['subscribers'][$second->link_id][$secondSub] = ['subscription_id' => $secondSub, 'payer' => PAYER, 'state' => 'active', 'last_period' => 0,
    'tag' => '0x' . $second->id, 'last_tx' => substr(hexof('second-0', 32), 2), 'paid_count' => 1];
$g = harness_gateway($tronOnly);
$res = invoke($g, 'confirmHook', row($second->id), json_encode(['id' => '0xsec', 'type' => 'subscription.charged', 'data' => ['network' => 'tron', 'link_id' => $second->link_id, 'subscription_id' => $secondSub, 'period_index' => 0]]));
$stops = api_calls('/tron/v1/links/stop');
check('a second automatic payment for the same service: its payment recorded (the client paid), the NEW one stopped, the existing one untouched',
    is_array($res) && count($stops) === 1 && strtolower((string) ($stops[0]['subscription_id'] ?? '')) === $secondSub && row($srow->id)->state === 'active');
check('...and logged for the admin with both subscriptions', (bool) array_filter($g->logs, static fn ($l) => $l[1] === false && str_contains((string) $l[2], 'second automatic payment for the same service was stopped')
    && str_contains((string) $l[2], $owner) && str_contains((string) $l[2], $secondSub)));

echo "re-signing a held Tron subscription\n";
api_reset();
$rv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 203, 'amount' => 10.0]], ['description' => 'Invoice #203', 'recur' => $recur]);
outcome(fn () => harness_gateway($tronOnly)->validate(query($rv['buttons'][1]['url']), []));
$hrow = newest('subscribe');
$first = hexof('held-first', 32);
$sub0 = static fn (string $id, array $extra = []) => $GLOBALS['api']['subscribers'][$hrow->link_id][$id] = $extra + ['subscription_id' => $id, 'payer' => PAYER, 'state' => 'active',
    'last_period' => 0, 'tag' => '0x' . $hrow->id, 'last_tx' => substr(hexof("h-$id", 32), 2), 'paid_count' => 1];
$charged = static fn (string $id, int $p = 0) => json_encode(['id' => "0xh$id$p", 'type' => 'subscription.charged', 'data' => ['network' => 'tron', 'link_id' => $hrow->link_id, 'subscription_id' => $id, 'period_index' => $p]]);
$sub0($first);
check('the first subscription pays the signup invoice', is_array($x = invoke(harness_gateway($tronOnly), 'confirmHook', row($hrow->id), $charged($first))) && ($x['invoices'][0]['id'] ?? '') === '203');
// Held for the network fee; the client signs the same link again: core ends the first as REPLACED.
$sub0($first, ['state' => 'ended', 'last_code' => 'REPLACED']);
$again = hexof('held-again', 32);
$sub0($again);
$g = harness_gateway($tronOnly);
$x = invoke($g, 'confirmHook', row($hrow->id), $charged($again));
check('the re-signed subscription is the replacement: its first charge is recorded, as credit (not the signup invoice again)', is_array($x) && $x['invoices'] === null
    && $x['reference_id'] === 'tron:' . $again . ':0' && $x['transaction_id'] === substr(hexof("h-$again", 32), 2));
check('...the record now follows it; nothing was stopped (core ended the old one)', row($hrow->id)->subscription_id === $again && api_calls('/tron/v1/links/stop') === []
    && logged($g, '"replaced":"' . $first . '"'));
$sub0($again, ['last_period' => 1, 'last_tx' => substr(hexof('h-again-1', 32), 2), 'paid_count' => 2]);
check('...its renewals are recorded as usual', is_array($x = invoke(harness_gateway($tronOnly), 'confirmHook', row($hrow->id), $charged($again, 1))) && $x['reference_id'] === 'tron:' . $again . ':1');
check('the old one\'s own later event never takes the record back', invoke(harness_gateway($tronOnly), 'confirmHook', row($hrow->id), $charged($first)) === null && row($hrow->id)->subscription_id === $again);
// The same wallet signing again while the current one still collects: the current one is stopped, never two.
$third = hexof('held-third', 32);
$sub0($third);
api_reset();
$sub0($again, ['last_period' => 1]);
$sub0($third);
$x = invoke(harness_gateway($tronOnly), 'confirmHook', row($hrow->id), $charged($third));
check('same payer, old one still collecting: replaced, and the old one stopped', is_array($x) && in_array($again, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true)
    && row($hrow->id)->subscription_id === $third);
$fourth = hexof('held-fourth', 32);
$sub0($fourth, ['payer' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj']);
check('another wallet with the tag is still a stranger: stopped, not recorded', invoke(harness_gateway($tronOnly), 'confirmHook', row($hrow->id), $charged($fourth)) === null
    && in_array($fourth, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true) && row($hrow->id)->subscription_id === $third);
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');

echo "review 2\n";
api_reset();
$sub0($first, ['state' => 'ended', 'last_code' => 'REPLACED']);
$sub0($third);
$g = harness_gateway($both);
$ended = json_encode(['id' => '0xend', 'type' => 'subscription.updated', 'data' => ['network' => 'tron', 'link_id' => $hrow->link_id, 'subscription_id' => $first]]);
$res = invoke($g, 'confirmHook', row($hrow->id), $ended);
check('a replaced subscription\'s own "ended" event: no stop call, no failure in the log', $res === null
    && api_calls('/tron/v1/links/stop') === [] && !array_filter($g->logs, static fn ($l) => $l[1] === false));
HarnessRecord::instance()->where('id', '=', $second->id)->update('p2flux_records', ['state' => 'stopped']);
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'suspended', 'subscription_id' => $owner]);
$cv = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur]);
check('a suspended automatic payment (collects nothing) does not hide the subscribe button', !isset($cv['subscribed']) && isset($cv['subscribe_url']));
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active']);
$cv = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], ['description' => 'Invoice #201', 'recur' => $recur]);
check('...an active one does', ($cv['subscribed'] ?? false) === true);
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'stopped']);

api_reset();
$uv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 17.0, [['id' => 201, 'amount' => 17.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($uv['pay_url']), []));
$urow = newest('pay');
$GLOBALS['api']['order_status'] = 'underpaid';
$asks = static function (int $n) use ($urow, $tronOnly): int {
    $logged = 0;
    for ($i = 0; $i < $n; $i++) {
        HarnessRecord::instance()->where('id', '=', $urow->id)->update('p2flux_records', ['state' => preg_replace('/^ask:\d+/', 'ask:' . (time() - 31), (string) (row($urow->id)->state ?? ''))]);
        $g = harness_gateway($tronOnly);
        invoke($g, 'recover', row($urow->id), 30);
        $logged += count(array_filter($g->logs, static fn ($l) => str_contains((string) $l[2], '"notice"')));
    }

    return $logged;
};
check('underpaid inside the payment window: asked three times, nothing logged (the rest may come)', $asks(3) === 0 && count(api_calls('/tron/v1/payments/verify')) === 3);
HarnessRecord::instance()->where('id', '=', $urow->id)->update('p2flux_records', ['expires' => time() - 60]);
check('...after the window: logged once, however often it is asked', $asks(3) === 1);
$GLOBALS['api']['order_status'] = 'late';
check('...a new state (late) is logged once more', $asks(2) === 1);
$GLOBALS['api']['order_status'] = 'none';

@unlink($memo);
api_reset();
HarnessRecord::instance()->where('id', '=', $urow->id)->update('p2flux_records', ['state' => null, 'expires' => time() + 600]);
check('?a=state with a made-up token: no recovery pass, no API call', outcome(fn () => harness_gateway($tronOnly)->validate(['a' => 'state', 's' => 'pay', 't' => 'garbage'], [])) === 'json:{"done":false}'
    && $GLOBALS['api']['calls'] === []);

// Both networks: a USDT payment whose webhook was lost is found through the Base API (it looks at the Tron side too).
@unlink($memo);
api_reset();
$dv = harness_gateway($both)->buildProcess(['client_id' => 7], 23.0, [['id' => 201, 'amount' => 23.0]], ['description' => 'Invoice #201']);
$dpay = query($dv['pay_url']);
outcome(fn () => harness_gateway($both)->validate($dpay, []));
$drow = newest('pay');
check('a both-networks payment is one the API can be asked about', P2fluxBridge::dualToken($drow->intent) && !P2fluxBridge::dualToken($tpay->intent));
$dstate = ['a' => 'state', 's' => 'pay', 't' => $dpay['t']];
check('the pay page asks: the Base API\'s recovery, nothing yet', outcome(fn () => harness_gateway($both)->validate($dstate, [])) === 'json:{"done":false}'
    && count(api_calls('/v1/payments/recover')) === 1 && api_calls('/v1/payments/recover')[0] === ['intent' => $drow->intent]);
$dleg = hexof('dual-lost', 32);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'tx_hash' => $dleg, 'reference' => $drow->reference, 'amount' => '23.00', 'received' => '23.00'];
HarnessRecord::instance()->where('id', '=', $drow->id)->update('p2flux_records', ['state' => 'ask:' . (time() - 31)]);
$r = json_decode(substr(outcome(fn () => harness_gateway($both)->validate($dstate, [])), 9), true);
check('...its Tron side paid, webhook lost: recorded as the Tron transaction, reference tron:', ($r['transaction_id'] ?? '') === substr($dleg, 2) && $r['reference_id'] === 'tron:' . $drow->reference);
$bo = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 24.0, [['id' => 201, 'amount' => 24.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($baseOnly)->validate(query($bo['pay_url']), []));
check('a Base-only payment is not (1.1.0: the browser and the webhook)', !P2fluxBridge::dualToken(newest('pay')->intent));
@unlink($memo);

echo "senior round 3: one automatic payment per service (pending signups, two tabs, double click)\n";
$models = getenv('HARNESS_MODELS');
putenv('HARNESS_MODELS={"Invoices":{"301":{"id_code":"INV-301","line_items":[{"service_id":88}]}},"Services":{"88":{"status":"active"}}}');
api_reset();
$page9 = static fn () => harness_gateway($both)->buildProcess(['client_id' => 9], 10.0, [['id' => 301, 'amount' => 10.0]], ['description' => 'Invoice #301', 'recur' => $recur]);
$subs9 = static fn () => array_values(array_filter(rows(), static fn ($r) => $r['kind'] === 'subscribe' && (int) $r['client_id'] === 9));
$tabA = $page9();
$tabB = $page9();
check('R3: nothing started: ONE subscribe button (the wallet picks the network)', count(array_filter(array_column($tabA['buttons'], 'subscribe'))) === 1 && !isset($tabA['pending_signup']));
$baseUrl = $tabA['buttons'][1]['url'];
check('R3: tab A starts on Base: one link, one record', str_starts_with(outcome(fn () => harness_gateway($both)->validate(query($baseUrl), [])), 'redirect:') && count($subs9()) === 1);
check('R3: a double click is the same signup: no second link or record', str_starts_with(outcome(fn () => harness_gateway($both)->validate(query($baseUrl), [])), 'redirect:')
    && count($subs9()) === 1 && count(api_calls('/v1/links')) + count(api_calls('/tron/v1/links')) === 1);
check('R3: tab B (opened before) clicks: the same signup, no second link or record (the network is the wallet\'s, locked by P2Flux)',
    str_starts_with(outcome(fn () => harness_gateway($both)->validate(query($tabB['buttons'][1]['url']), [])), 'redirect:') && count($subs9()) === 1 && count(api_calls('/v1/links')) === 1);
$tabC = $page9();
$subC = array_values(array_filter($tabC['buttons'], static fn ($b) => $b['subscribe']));
check('R3: the page meanwhile: only the started signup\'s own button ("continue"), with when another can start', count($subC) === 1 && $subC[0]['url'] === $baseUrl
    && $subC[0]['label'] === 'P2flux.subscribe_continue' && str_contains((string) ($tabC['pending_signup'] ?? ''), 'P2flux.signup_pending'));
// Two tabs clicking at the same moment: both pass the check; the earlier record wins, the later is void.
$first9 = $subs9()[0];
HarnessRecord::instance()->where('id', '=', $first9['id'])->update('p2flux_records', ['created' => time() - 3600]); // A's window is over
api_reset();
$GLOBALS['api']['on_link'] = static function () use ($both, $tabB): void {
    $GLOBALS['r3_inner'] = outcome(fn () => harness_gateway($both)->validate(query($tabB['buttons'][1]['url']), [])); // tab B reopens A's link, inside the other click
};
// Another page's offer for the same service (its own description), clicked at that moment.
$tabF = harness_gateway($both)->buildProcess(['client_id' => 9], 10.0, [['id' => 301, 'amount' => 10.0]], ['description' => 'Invoice #301 (tab F)', 'recur' => $recur]);
$late = outcome(fn () => harness_gateway($both)->validate(query($tabF['buttons'][1]['url']), []));
$all9 = $subs9();
$void = array_values(array_filter($all9, static fn ($r) => ($r['state'] ?? '') === 'void'));
$live = array_values(array_filter($all9, static fn ($r) => ($r['state'] ?? '') !== 'void'));
check('R3: two signups at the same moment (two tabs, both networks; tab B reopens A\'s earlier Base link): one stays, the other is void and not opened',
    count($all9) === 2 && count($void) === 1 && $late === 'page:P2flux.signup_pending_page' && P2fluxBridge::dualLink((string) $void[0]['link'])
    && count($live) === 1 && $live[0]['id'] === $first9['id'] && (int) $live[0]['created'] >= time() - 5);
// The same with two new links (another page's offer inside this click): the later record steps back.
HarnessRecord::instance()->where('id', '=', $first9['id'])->update('p2flux_records', ['created' => time() - 3600]);
$tabBase = harness_gateway($baseOnly)->buildProcess(['client_id' => 9], 10.0, [['id' => 301, 'amount' => 10.0]], ['description' => 'Invoice #301 (another page)', 'recur' => $recur]);
api_reset();
$GLOBALS['api']['on_link'] = static function () use ($baseOnly, $tabBase): void {
    $GLOBALS['r3_inner'] = outcome(fn () => harness_gateway($baseOnly)->validate(query($tabBase['buttons'][1]['url']), []));
};
$tabG = harness_gateway($both)->buildProcess(['client_id' => 9], 10.0, [['id' => 301, 'amount' => 10.0]], ['description' => 'Invoice #301 (tab G)', 'recur' => $recur]);
$late2 = outcome(fn () => harness_gateway($both)->validate(query($tabG['buttons'][1]['url']), []));
$new2 = array_values(array_filter($subs9(), static fn ($r) => !in_array($r['id'], array_column($all9, 'id'), true)));
check('R3: two new links at the same moment: the one created inside the other\'s click stays, the other is void',
    count($new2) === 2 && str_starts_with($GLOBALS['r3_inner'], 'redirect:') && $late2 === 'page:P2flux.signup_pending_page'
    && count(array_filter($new2, static fn ($r) => ($r['state'] ?? '') === 'void')) === 1);
foreach ($new2 as $r) {
    HarnessRecord::instance()->where('id', '=', $r['id'])->update('p2flux_records', ['state' => 'void']); // out of the way for what follows
}
HarnessRecord::instance()->where('id', '=', $first9['id'])->update('p2flux_records', ['created' => time()]);
$tabD = $page9();
check('R3: a void signup holds nothing and is never continued: the winner\'s button only', count(array_filter(array_column($tabD['buttons'], 'subscribe'))) === 1);
// Active: the status and how to manage it, never a subscribe button.
$win = $live[0];
HarnessRecord::instance()->where('id', '=', $win['id'])->update('p2flux_records', ['state' => 'active', 'subscription_id' => hexof('r3-sub', 32)]);
$tabE = $page9();
check('R3: active: no subscribe button; its status (amount, coin, network, period, since) and how to manage it instead',
    array_filter(array_column($tabE['buttons'], 'subscribe')) === [] && ($tabE['subscribed'] ?? false) === true
    && ($tabE['subscription']['coin'] ?? '') === 'USDC' && $tabE['subscription']['network'] === 'Base' && $tabE['subscription']['amount'] === '10.00' && $tabE['subscription']['since'] === gmdate('Y-m-d'));
check('R3: active: a stale page\'s button is refused, nothing created, the active one untouched', outcome(fn () => harness_gateway($both)->validate(query($tabA['buttons'][1]['url']), [])) === 'page:P2flux.subscribed_already'
    && count($subs9()) === 4 && row($win['id'])->state === 'active' && api_calls('/v1/links/stop') === [] && api_calls('/tron/v1/links/stop') === []);
putenv('HARNESS_MODELS=' . $models);

echo "backend A-H: duplicate payments, refunds by reference, one open refund, the real Tron window\n";
/** A dual (both-networks) payment record for $amount, created through the pay page. */
$dualRow = static function (float $amount) use ($both): object {
    $v = harness_gateway($both)->buildProcess(['client_id' => 7], $amount, [['id' => 201, 'amount' => $amount]], ['description' => 'Invoice #201']);
    outcome(fn () => harness_gateway($both)->validate(query($v['pay_url']), []));

    return newest('pay');
};
/** The gateway log entries of $g that report a duplicate payment. */
$dupLogs = static fn (object $g) => array_values(array_filter(array_map(static fn ($l) => json_decode((string) $l[2], true), $g->logs),
    static fn ($e) => is_array($e) && isset($e['duplicate_payment'])));
$dups = static fn (string $parent) => array_values(array_filter(rows(), static fn ($r) => $r['kind'] === 'dup' && $r['link_id'] === $parent));

// --- B opt-in
api_reset();
$d1 = $dualRow(20.0);
$sent = api_calls('/v1/payments')[0] ?? [];
check('B: a both-networks payment asks P2Flux for payment.duplicate (its own webhook)', ($sent['notify_duplicates'] ?? null) === true && str_contains((string) $sent['notify_url'], 'a=hook'));
api_reset();
$GLOBALS['api']['no_duplicate_events'] = true;
$d0 = $dualRow(20.5);
$sent = api_calls('/v1/payments');
check('B: an API from before duplicate events refuses the opt-in: the payment is still created, once more without it',
    count($sent) === 2 && isset($sent[0]['notify_duplicates']) && !isset($sent[1]['notify_duplicates']) && $sent[1]['tron_recipient'] === TRON_WALLET && P2fluxBridge::dualToken($d0->intent));
api_reset();
$tv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 20.0, [['id' => 201, 'amount' => 20.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($tv['pay_url']), []));
$bv = harness_gateway($baseOnly)->buildProcess(['client_id' => 7], 20.0, [['id' => 201, 'amount' => 20.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($baseOnly)->validate(query($bv['pay_url']), []));
check('B: Tron-only and Base-only payments ask for nothing new', !isset(api_calls('/tron/v1/payments')[0]['notify_duplicates']) && !isset(api_calls('/v1/payments')[0]['notify_duplicates'])
    && array_keys(api_calls('/v1/payments')[0]) === ['recipient', 'amount', 'notify_url', 'merchant_ref']);

// --- E + B: the API's one payment, and the others listed beside it
$leg = hexof('d1-tron', 32);
$dupBase = hexof('d1-dup-base', 32);
$dupTron = substr(hexof('d1-dup-tron', 32), 2);
$coin = hexof('d1-coin-change', 32);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'tx_hash' => $leg, 'reference' => $d1->reference, 'amount' => '20.00', 'refund_reference' => 'tron:' . substr($leg, 2),
    'duplicates' => [
        ['network' => 'base', 'tx_id' => $dupBase, 'amount' => '20.00', 'amount_units' => '20000000', 'refund_reference' => 'base:' . $dupBase],
        ['network' => 'tron', 'tx_id' => $dupTron, 'amount' => '20.5', 'amount_units' => '20500000', 'refund_reference' => 'tron:' . $dupTron],
        ['network' => 'tron', 'tx_id' => $leg, 'amount_units' => '20000000', 'refund_reference' => 'tron:' . substr($leg, 2)], // its own payment: never
        ['network' => 'tron', 'coin_change' => true, 'tx_id' => $coin, 'amount' => '20.00', 'amount_units' => '20000000'],
    ]];
$g = harness_gateway($both);
http_response_code(200);
$paid = invoke($g, 'confirmHook', row($d1->id), json_encode(['id' => '0xd1', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $d1->intent, 'reference' => $d1->reference, 'tx_hash' => $leg]]));
check('E: the invoice is paid once, by the API\'s one payment, for its own amount', is_array($paid) && $paid['transaction_id'] === substr($leg, 2) && $paid['amount'] === '20.00'
    && $paid['invoices'] === json_decode(row($d1->id)->invoices, true) && row($d1->id)->tx_hash === substr($leg, 2));
$rows1 = $dups($d1->id);
$byTx = array_column($rows1, null, 'tx_hash');
check('B: each other payment kept once, on its own refund reference (its own payment never)', count($rows1) === 3 && isset($byTx[$dupBase], $byTx[$dupTron], $byTx[substr($coin, 2)]) && !isset($byTx[substr($leg, 2)]));
check('B: ...with what arrived, the payment\'s client and invoices, refund due', $byTx[$dupTron]['amount'] === '20.50' && $byTx[$dupBase]['amount'] === '20.00'
    && $byTx[$dupBase]['state'] === 'due' && $byTx[$dupTron]['state'] === 'due' && $byTx[$dupBase]['client_id'] === 7 && $byTx[$dupBase]['invoices'] === row($d1->id)->invoices);
check('B: a coin change (no refund reference) is kept for a refund by hand', $byTx[substr($coin, 2)]['state'] === 'manual');
$entries = $dupLogs($g);
$entry = array_column($entries, null, 'tx')[$dupBase] ?? [];
check('B: one failed log entry each: "Duplicate payment received - refund due", network, tx, amount, refund reference, its refund page',
    count($entries) === 3 && ($entry['duplicate_payment'] ?? '') === 'Duplicate payment received - refund due' && $entry['network'] === 'base'
    && $entry['amount'] === '20.00 USDC' && $entry['refund_reference'] === 'base:' . $dupBase && str_contains((string) $entry['refund_page'], 'a=refund&t=')
    && (array_column($entries, null, 'tx')[$dupTron]['amount'] ?? '') === '20.50 USDT' && !isset(array_column($entries, null, 'tx')[substr($coin, 2)]['refund_page'])
    && logged($g, 'Duplicate payment received', true));
$g = harness_gateway($both);
invoke($g, 'recover', row($d1->id), 0);
invoke($g, 'duplicates', row($d1->id), $GLOBALS['api']['verdict']);
check('B: told again (recovery, another answer): nothing new, no second report', count($dups($d1->id)) === 3 && $dupLogs($g) === []);
check('B: a duplicate\'s own record hears no webhook (never paid, no API call)', ($api0 = count($GLOBALS['api']['calls'])) >= 0
    && invoke(harness_gateway($both), 'confirmHook', (object) $byTx[$dupBase], json_encode(['type' => 'subscription.charged', 'data' => []])) === null && count($GLOBALS['api']['calls']) === $api0);

$odd = hexof('d1-odd', 32);
invoke(harness_gateway($both), 'duplicates', row($d1->id), ['duplicates' => [['network' => 'base', 'tx_id' => $odd, 'amount_units' => '1000000', 'refund_reference' => 'base:' . hexof('d1-other', 32)]]]);
check('B: a refund reference that names another transaction is not taken: refunded by hand', (array_column($dups($d1->id), null, 'tx_hash')[$odd]['state'] ?? '') === 'manual');
api_reset();
$d9 = $dualRow(20.25);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'base', 'tx_hash' => hexof('d9-win', 32), 'reference' => $d9->reference, 'amount' => '20.25',
    'duplicates' => [['network' => 'tron', 'tx_id' => hexof('d9-dup', 32), 'amount_units' => '20250000', 'refund_reference' => 'tron:' . substr(hexof('d9-dup', 32), 2)]]];
$r9 = invoke(harness_gateway($both), 'recover', row($d9->id), 0);
check('B: a payment recovered (webhook lost) records its duplicates too; the invoice paid by the winner', is_array($r9) && $r9['transaction_id'] === hexof('d9-win', 32)
    && count($dups($d9->id)) === 1 && $dups($d9->id)[0]['tx_hash'] === substr(hexof('d9-dup', 32), 2));
$unread = hexof('d9-unread', 32);
$g = harness_gateway($both);
invoke($g, 'duplicates', row($d9->id), ['duplicates' => [['network' => 'base', 'tx_id' => $unread, 'refund_reference' => 'base:' . $unread]]]);
$u = array_column($dups($d9->id), null, 'tx_hash')[$unread] ?? [];
$ul = array_column($dupLogs($g), null, 'tx')[$unread] ?? [];
check('B (review 45 L7): an amount P2Flux did not say is still a refund due: kept for a person, logged "amount unknown", no refund page',
    ($u['state'] ?? '') === 'manual' && ($ul['duplicate_payment'] ?? '') === 'Duplicate payment received - refund due' && ($ul['amount'] ?? '') === 'unknown'
    && str_contains((string) ($ul['action'] ?? ''), 'amount unknown') && !isset($ul['refund_page']));

// --- B: payment.duplicate on a paid payment, checked with the API (recover must list that transaction)
api_reset();
$late = hexof('d1-late-dup', 32);
$event = static fn (string $tx, ?object $row = null) => json_encode(['id' => '0xdd', 'type' => 'payment.duplicate', 'data' => ['network' => 'base', 'intent' => ($row ?? $d1)->intent,
    'reference' => ($row ?? $d1)->reference, 'tx_hash' => $tx, 'refund_reference' => 'base:' . $tx]]);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'tx_hash' => $leg, 'reference' => $d1->reference, 'amount' => '20.00', 'duplicates' => []];
$g = harness_gateway($both);
http_response_code(200);
check('B: a payment.duplicate recover does not confirm: nothing kept', invoke($g, 'confirmHook', row($d1->id), $event($late)) === null && count($dups($d1->id)) === 4
    && count(api_calls('/v1/payments/recover')) === 1);
$GLOBALS['api']['verdict']['duplicates'] = [['network' => 'base', 'tx_id' => $late, 'amount_units' => '20000000', 'refund_reference' => 'base:' . $late]];
$g = harness_gateway($both);
check('B: confirmed by recover: kept and reported, the invoice untouched', invoke($g, 'confirmHook', row($d1->id), $event($late)) === null && count($dups($d1->id)) === 5
    && count($dupLogs($g)) === 1 && row($d1->id)->tx_hash === substr($leg, 2) && row($d1->id)->state === 'paid' && http_response_code() === 200);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'tx_hash' => $leg, 'reference' => $d1->reference, 'amount' => '20.00', 'duplicates' => [], 'duplicates_incomplete' => true];
$e = null;
try {
    invoke(harness_gateway($both), 'confirmHook', row($d1->id), $event(hexof('d1-unread', 32)));
} catch (P2FluxBlesta\Vendor\P2Flux\P2FluxException $e) {
}
check('B: the other network unreadable: an exception (validate answers 503, the event comes again), nothing kept', $e && $e->action === 'RETRY_LATER' && count($dups($d1->id)) === 5);
api_reset();
$trow = row($tpay->id);
check('B: a Tron-only payment never opted in: payment.duplicate is not asked about', invoke(harness_gateway($both), 'confirmHook', $trow, $event($late, $trow)) === null && $GLOBALS['api']['calls'] === []);

// --- A + F: refund a duplicate (its own page, its own amount; never a Blesta refund)
api_reset();
$baseLink = (string) $entry['refund_page'];
$dt = query($baseLink)['t'];
check('A: the duplicate\'s link works for 7 days (review 45 L8)', ($dd = P2fluxBridge::open('p2flux|harness-system-key', $dt)) !== null && $dd['dp'] === $byTx[$dupBase]['id'] && $dd['x'] > time() + 6 * 86400 && $dd['x'] <= time() + 7 * 86400);
$dp = static fn (array $post, string $t) => outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], $post + ['t' => $t]));
$page = json_decode(substr(outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $dt], [])), 7), true) ?: [];
check('A: the page: the duplicate, 20.00 USDC, its transaction, signed with the Base wallet', ($page['duplicate'] ?? null) === true && $page['coin'] === 'USDC' && $page['network'] === 'base'
    && $page['amount'] === '20.00' && $page['tx'] === $dupBase && $page['refunded'] === false);
$bsign = json_decode(substr($dp(['do' => 'sign'], $dt), 5), true) ?: [];
check('A (review 45 L8): a USDC duplicate is signed too: the Base merchant-token message for the Base wallet, no call', ($bsign['wallet'] ?? '') === $base
    && str_contains((string) ($bsign['message'] ?? ''), "Wallet: $base\nAPI: https://api-test.p2flux.com\nChain ID: 84532") && $GLOBALS['api']['calls'] === []);
check('A (review 45 L8): a leaked link alone prepares nothing: no signature, nothing asked, nothing reserved', $dp(['do' => 'prepare'], $dt) === 'json:{"error":"signature"}'
    && $GLOBALS['api']['calls'] === [] && row($byTx[$dupBase]['id'])->state === 'due');
check('A (review 45 L8): a malformed signature is refused before any call, the duplicate free again', $dp(['do' => 'prepare', 'wallet' => $base, 'issued_at' => time(), 'signature' => '0x' . str_repeat('ab', 64)], $dt) === 'json:{"error":"signature"}'
    && row($byTx[$dupBase]['id'])->state === 'due');
api_reset();
$bproof = ['do' => 'prepare', 'wallet' => $base, 'issued_at' => time(), 'signature' => $sig];
check('A (review 45 L8): a signature for another Base wallet is refused before any call', $dp(['wallet' => '0x' . str_repeat('cd', 20)] + $bproof, $dt) === 'json:{"error":"signature"}'
    && $GLOBALS['api']['calls'] === [] && row($byTx[$dupBase]['id'])->state === 'due');
$GLOBALS['api']['merchant_token_answer'] = [200, ['expires_at' => time() + 60]];
check('A (review 45 L8): P2Flux gives no merchant token: nothing prepared, the duplicate free again', $dp($bproof, $dt) === 'json:{"error":"signature"}'
    && api_calls('/v1/refunds/prepare') === [] && row($byTx[$dupBase]['id'])->state === 'due');
unset($GLOBALS['api']['merchant_token_answer']);
api_reset();
$GLOBALS['api']['refund_error'] = [400, ['error' => 'INVALID_REQUEST', 'action' => 'INVALID_REQUEST']];
check('A (review 45 L6): an API from before refund references: "refund it by hand", the duplicate free again', $dp($bproof, $dt) === 'json:{"error":"by_hand","code":"INVALID_REQUEST"}'
    && row($byTx[$dupBase]['id'])->state === 'due');
$GLOBALS['api']['refund_error'] = null;
api_reset();
$prepared = $dp($bproof, $dt);
$prep = api_calls('/v1/refunds/prepare')[0] ?? [];
check('A: prepared on the Base API by its refund reference, for what arrived, with the Base wallet\'s token', $prepared === 'json:' . json_encode(['url' => 'https://pay-test.p2flux.com/#/refund/p2r1.k1.e30.mac'])
    && $prep === ['intent' => $d1->intent, 'refund_reference' => 'base:' . $dupBase, 'amount' => '20000000']
    && ($GLOBALS['api']['headers']['/v1/refunds/prepare'][0]['p2flux-merchant-token'] ?? '') === MERCHANT_TOKEN && count(api_calls('/v1/merchant-token')) === 1 && api_calls('/tron/v1/merchant-token') === []);
check('A: reserved first: a second prepare is refused before any call', str_starts_with($dp($bproof, $dt), 'json:{"status":"open"') && count(api_calls('/v1/refunds/prepare')) === 1
    && str_starts_with(row($byTx[$dupBase]['id'])->state, 'rf:') && row($d1->id)->state === 'paid');
$rtxB = hexof('d1-dup-refund', 32);
$GLOBALS['api']['refund_verdict'] = [200, ['status' => 'REFUNDED', 'refund_tx_hash' => $rtxB]];
$g = harness_gateway($both);
$done = outcome(fn () => $g->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $rtxB, 't' => $dt]));
$asked = api_calls('/v1/refunds/verify')[0] ?? [];
check('A: verified by the same reference and amount', ($asked['refund_reference'] ?? '') === 'base:' . $dupBase && ($asked['refund_amount'] ?? '') === '20000000' && ($asked['refund_tx_hash'] ?? '') === $rtxB);
check('A: REFUNDED is recorded on the duplicate only: no Blesta transaction, the payment untouched', $done === 'json:{"status":"refunded"}' && row($byTx[$dupBase]['id'])->state === 'refunded'
    && row($d1->id)->state === 'paid' && logged($g, '"refunded":"' . $dupBase . '"'));
check('A: once refunded: no second prepare, no call', $dp(['do' => 'prepare'], $dt) === 'json:{"status":"refunded"}' && count(api_calls('/v1/refunds/prepare')) === 1);

api_reset();
$tronLink = (string) (array_column($dupLogs(harness_gateway($both)), null, 'tx')[$dupTron]['refund_page'] ?? '');
$tt = P2fluxBridge::sign('p2flux|harness-system-key', ['dp' => $byTx[$dupTron]['id'], 'co' => 1, 'x' => time() + 600]);
check('A: a USDT duplicate needs the Tron wallet\'s signature: refused without it, nothing reserved', $dp(['do' => 'prepare'], $tt) === 'json:{"error":"signature"}'
    && $GLOBALS['api']['calls'] === [] && row($byTx[$dupTron]['id'])->state === 'due');
$sign = json_decode(substr($dp(['do' => 'sign'], $tt), 5), true);
check('A: ...the message is for the Tron wallet the payment named', ($sign['wallet'] ?? '') === TRON_WALLET);
$GLOBALS['api']['refund_error'] = [409, ['error' => 'REFUND_IN_PROGRESS', 'action' => 'WAIT', 'reason' => 'REFUND_EXECUTING', 'refund_amount_units' => '6000000', 'expires_at' => time() + 600, 'reserved' => true]];
$open = $dp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig], $tt);
check('F: P2Flux holds another open refund: shown (its amount, a page sending it), nothing new prepared', str_starts_with($open, 'json:{"status":"open"')
    && str_contains($open, 'P2flux.refund.in_progress') && str_contains($open, '6.00') && str_contains($open, 'USDT') && str_contains($open, 'P2flux.refund.in_progress_reserved'));
$tp = api_calls('/v1/refunds/prepare');
check('F: asked once with the Tron wallet\'s token and the tron: reference (no blind retry); the duplicate is free again',
    count($tp) === 1 && $tp[0]['refund_reference'] === 'tron:' . $dupTron && $tp[0]['amount'] === '20500000'
    && ($GLOBALS['api']['headers']['/v1/refunds/prepare'][0]['p2flux-merchant-token'] ?? '') === MERCHANT_TOKEN && row($byTx[$dupTron]['id'])->state === 'due');
$GLOBALS['api']['refund_error'] = null;
check('A: then prepared: P2Flux\'s Tron refund page', $dp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig], $tt) === 'json:' . json_encode(['url' => 'https://pay-test.p2flux.com/#/refund/p2trefund1.k1.e30.mac']));
$GLOBALS['api']['refund_verdict'] = [400, ['error' => 'REFUND_TRANSACTION_MISMATCH']];
check('A: a transfer P2Flux does not match records nothing', $dp(['do' => 'verify', 'tx' => hexof('nope', 32)], $tt) === 'json:{"status":"mismatch","code":"REFUND_TRANSACTION_MISMATCH"}'
    && str_starts_with(row($byTx[$dupTron]['id'])->state, 'rf:'));
$coinLink = P2fluxBridge::sign('p2flux|harness-system-key', ['dp' => $byTx[substr($coin, 2)]['id'], 'co' => 1, 'x' => time() + 600]);
check('A: a coin change duplicate has no refund page (by hand)', outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $coinLink], [])) === 'page:P2flux.refund.expired');
$forged = P2fluxBridge::sign('p2flux|harness-system-key', ['dp' => $d1->id, 'co' => 1, 'x' => time() + 600]);
check('A: a duplicate link naming a payment record is refused', outcome(fn () => harness_gateway($both)->validate(['a' => 'refund', 't' => $forged], [])) === 'page:P2flux.refund.expired');

// --- A: the both-networks payment itself, paid in USDT: refunded through the Base API by its refund reference
api_reset();
$g = harness_gateway($both);
$g->refund('tron:' . $d1->reference, substr($leg, 2), 20.0);
preg_match('#\?a=refund&t=([^\]\s"]+)#', json_encode($g->Input->errors(), JSON_UNESCAPED_SLASHES), $m);
$at = urldecode($m[1] ?? '');
check('A: Refund in Blesta gives the refund page, no call', $at !== '' && $GLOBALS['api']['calls'] === []);
$moved = ['tron_recipient' => 'TA4Y62o6YC2Zsck9rZVGTvqW1AQ7X9zTnj'] + $both; // the setting changed since the payment
$page = json_decode(substr(outcome(fn () => harness_gateway($moved)->validate(['a' => 'refund', 't' => $at], [])), 7), true) ?: [];
check('A: the page names the Tron wallet the USDT went to (from the payment), signed with TronLink', ($page['wallet'] ?? '') === TRON_WALLET && $page['coin'] === 'USDT' && $page['network'] === 'tron' && $page['duplicate'] === false);
$prepared = $dp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig], $at);
$prep = api_calls('/v1/refunds/prepare')[0] ?? [];
check('A: prepared on the Base API by tron:<id> with the Tron wallet\'s token, in full', str_contains((string) (json_decode(substr($prepared, 5), true)['url'] ?? ''), '/#/refund/p2trefund1') && $prep === ['intent' => $d1->intent, 'refund_reference' => 'tron:' . substr($leg, 2), 'amount' => '20000000']
    && ($GLOBALS['api']['headers']['/v1/refunds/prepare'][0]['p2flux-merchant-token'] ?? '') === MERCHANT_TOKEN && api_calls('/tron/v1/refunds/prepare') === []);
$artx = substr(hexof('d1-refund', 32), 2);
$GLOBALS['api']['refund_verdict'] = [200, ['status' => 'REFUNDED', 'network' => 'tron', 'refund_tx_hash' => '0x' . $artx]];
$done = outcome(fn () => harness_gateway($both)->validate(['a' => 'refund'], ['do' => 'verify', 'tx' => $artx, 't' => $at]));
$asked = api_calls('/v1/refunds/verify')[0] ?? [];
$r = json_decode(substr($done, 9), true) ?: [];
check('A: verified on the Base API by the reference (the Tron id with 0x); Blesta marks the payment refunded once',
    ($asked['refund_reference'] ?? '') === 'tron:' . substr($leg, 2) && ($asked['refund_tx_hash'] ?? '') === '0x' . $artx
    && ($r['status'] ?? '') === 'refunded' && $r['transaction_id'] === substr($leg, 2) && $r['reference_id'] === 'tron:' . $d1->reference && row($d1->id)->state === 'refunded');
check('A: the duplicates stay as they were (their refunds are their own)', row($byTx[$dupBase]['id'])->state === 'refunded' && row($byTx[substr($coin, 2)]['id'])->state === 'manual');

// --- F on a Tron payment's own refund
api_reset();
HarnessRecord::instance()->where('id', '=', $tpay->id)->update('p2flux_records', ['state' => 'paid']);
$GLOBALS['api']['refund_error'] = [409, ['error' => 'REFUND_IN_PROGRESS', 'action' => 'WAIT', 'reason' => 'REFUND_SENT_UNVERIFIED', 'refund_amount_units' => '10000000', 'reserved' => false, 'refund_tx_id' => 'ab' . str_repeat('cd', 31)]];
$open = $dp(['do' => 'prepare', 'wallet' => TRON_WALLET, 'issued_at' => time(), 'signature' => $sig], $rt);
check('F: a Tron payment\'s open refund (its transfer already seen) is shown, asked once, the payment free again', str_contains($open, '"status":"open"')
    && str_contains($open, 'P2flux.refund.in_progress_tx') && str_contains($open, 'ab' . str_repeat('cd', 31)) && count(api_calls('/tron/v1/refunds/prepare')) === 1 && row($tpay->id)->state === 'paid');
$lang = [];
include __DIR__ . '/../p2flux/language/en_us/p2flux.php';
check('F: the words for it say never to send another', str_contains($lang['P2flux.refund.in_progress'], 'never send another') && isset($lang['P2flux.refund.in_progress_reserved'], $lang['P2flux.refund.in_progress_until'], $lang['P2flux.refund.in_progress_tx']));

// --- G: the real Tron payment window
api_reset();
$gv = harness_gateway($tronOnly)->buildProcess(['client_id' => 7], 31.0, [['id' => 201, 'amount' => 31.0]], ['description' => 'Invoice #201']);
outcome(fn () => harness_gateway($tronOnly)->validate(query($gv['pay_url']), []));
$grow = newest('pay');
HarnessRecord::instance()->where('id', '=', $grow->id)->update('p2flux_records', ['expires' => time() - 60]);
$GLOBALS['api']['order_status'] = 'underpaid';
$GLOBALS['harness_window'] = ['window' => 'open', 'expires_at' => time() + 900];
$GLOBALS['api']['verdict'] = null;
$wrap = $GLOBALS['harness_api'];
$GLOBALS['harness_api'] = static function (string $path, array $payload, array $headers = []) use ($wrap) {
    [$status, $body] = $wrap($path, $payload, $headers);

    return [$status, str_starts_with($path, '/tron/v1/payments/') && is_array($body) ? ($GLOBALS['harness_window'] ?? []) + $body : $body];
};
$g = harness_gateway($tronOnly);
invoke($g, 'recover', row($grow->id), 0);
check('G: underpaid, its window extended by a part payment: not "refund it" yet; the wait is the real one', !logged($g, 'payment.underpaid') && (int) row($grow->id)->expires === $GLOBALS['harness_window']['expires_at']);
$GLOBALS['harness_window'] = ['window' => 'open', 'expires_at' => time() - 3600];
HarnessRecord::instance()->where('id', '=', $grow->id)->update('p2flux_records', ['state' => null]);
invoke(harness_gateway($tronOnly), 'recover', row($grow->id), 0);
check('G: never shortened', (int) row($grow->id)->expires > time());
$GLOBALS['harness_window'] = ['window' => 'not_started', 'start_by' => time() + 99999, 'expires_at' => time() + 99999];
HarnessRecord::instance()->where('id', '=', $grow->id)->update('p2flux_records', ['state' => null, 'expires' => time() - 60]);
$g = harness_gateway($tronOnly);
invoke($g, 'recover', row($grow->id), 0);
check('G: "not started" invents no window: the closed one stands (underpaid is told once)', (int) row($grow->id)->expires < time() && logged($g, 'payment.underpaid', true));
$GLOBALS['harness_api'] = $wrap;
$GLOBALS['api']['order_status'] = 'none';

// --- Base-only stores: nothing of this
check('Base-only: no duplicate record ever comes from a Base-only payment', invoke(harness_gateway($baseOnly), 'duplicates', (object) ['intent' => newest('pay')->intent, 'tx_hash' => null, 'company_id' => 1],
    ['duplicates' => [['network' => 'base', 'tx_id' => hexof('x1', 32), 'amount_units' => '1000000', 'refund_reference' => 'base:' . hexof('x1', 32)]]]) === null
    && !array_filter(rows(), static fn ($r) => $r['kind'] === 'dup' && str_contains((string) $r['tx_hash'], substr(hexof('x1', 32), 2))));

echo "texts and limits\n";
check('periods over 366 days (both APIs refuse them) offer no automatic payment', P2fluxBridge::periodSeconds(2, 'year') === null && P2fluxBridge::periodSeconds(366, 'day') === 31622400
    && !P2fluxBridge::canSubscribe(true, 10.0, ['amount' => 10.0, 'term' => 2, 'period' => 'year']));
check('Tron only with a wallet that no longer validates: the coin-neutral "not available"', harness_gateway(['tron_recipient' => 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU8'] + $tronOnly)
    ->buildProcess(['client_id' => 7], 10.0, [['id' => 201, 'amount' => 10.0]], [])['unavailable'] === 'P2flux.unavailable');
$lang = [];
include __DIR__ . '/../p2flux/language/en_us/p2flux.php';
check('the gateway name is true for every configuration (no coin)', $lang['P2flux.name'] === 'P2Flux');
check('"not available" names no coin', !preg_match('/USDC|USDT/', $lang['P2flux.unavailable']));
check('the settings text no longer promises a refund Blesta records without P2Flux confirming it', str_contains($lang['P2flux.refunds'], 'once P2Flux confirms'));

echo "uninstall\n";
api_reset();
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active']); // collecting again
harness_gateway($both)->uninstall(1, false);
check('uninstall stops Tron subscriptions through the Tron API', in_array($owner, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true));

@unlink(getenv('HARNESS_DB'));
@unlink(getenv('HARNESS_DB') . '.lock');
echo $failures === 0 ? "\ntron: all checks passed\n" : "\ntron: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
