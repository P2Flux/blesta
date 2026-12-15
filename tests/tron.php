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
    }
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
check('both: one payment (USDC or USDT), a subscription button per network', $labels[0] === 'P2flux.pay_both' && str_starts_with($labels[1], 'P2flux.subscribe_base') && str_starts_with($labels[2], 'P2flux.subscribe_tron'));
check('...the payment and the Tron subscription are polled, the Base subscription is not', array_map(static fn ($s) => $s !== '', array_column($bview['buttons'], 'state')) === [true, false, true]);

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
check('a forged state token is refused the same way', outcome(fn () => harness_gateway($tronOnly)->validate(['t' => $pay['t'] . 'x'] + $state, [])) === 'json:{"done":false}');
$txid = substr(hexof('tron-tx-1', 32), 2);
$GLOBALS['api']['verdict'] = ['valid' => true, 'network' => 'tron', 'reference' => $tpay->reference, 'tx_id' => $txid, 'amount' => '10.00', 'paid' => '10.000123'];
$event = ['id' => '0xe1', 'type' => 'payment.paid', 'data' => ['network' => 'tron', 'intent' => $tpay->intent, 'reference' => $tpay->reference, 'tx_id' => $txid, 'amount' => '10.00']];
$paid = hook($tronOnly, $tpay->id, $event);
check('the Tron webhook is verified with the Tron API', count(api_calls('/tron/v1/payments/verify')) === 1 && (api_calls('/tron/v1/payments/verify')[0]['tx_id'] ?? '') === $txid);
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
$sub = query($bview['buttons'][2]['url']);
$started = outcome(fn () => harness_gateway($both)->validate($sub, []));
$link = api_calls('/tron/v1/links')[0] ?? [];
$srow = newest('subscribe');
check('the Tron button makes a Tron subscription link to the Tron wallet', ($link['recipient'] ?? '') === TRON_WALLET && ($link['kind'] ?? '') === 'subscription'
    && ($link['period'] ?? 0) === 2592000 && ($link['amount'] ?? '') === '10.00' && str_contains($link['notify_url'] ?? '', 'a=hook&k=' . $srow->id) && api_calls('/v1/links') === []);
check('...its checkout is the link, tagged with the record', $started === 'redirect:https://pay-test.p2flux.com/#/link/' . rawurlencode($srow->link) . '~0x' . $srow->id);
check('...and the record is a Tron one by its tokens', P2fluxBridge::tronToken($srow->link) && P2fluxBridge::tronToken($srow->manage) && $srow->service_ids === '[77]');
$tag = '0x' . $srow->id;
$owner = hexof('tron-owner', 32);
/** A Tron subscription event (data as core e209537 sends it) with the link's status set to match. */
$tronCharge = static function (string $sub, int $period, string $type = 'subscription.charged', array $extra = []) use ($srow, $tag): array {
    $GLOBALS['api']['subscribers'][$srow->link_id][$sub] = ['subscription_id' => $sub, 'payer' => TRON_WALLET, 'state' => 'active', 'last_period' => $period,
        'tag' => $tag, 'last_tx' => substr(hexof("ttx-$sub-$period", 32), 2), 'paid_count' => $period + 1] + $extra;

    return ['id' => "0xs$period$type", 'type' => $type, 'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $sub, 'period_index' => $period] + ($type === 'subscription.held' ? ['reason' => 'NETWORK_FEE_HIGH'] : [])];
};
check('the pay page asks: not recorded yet', outcome(fn () => harness_gateway($both)->validate(['a' => 'state', 's' => 'subscribe', 't' => $sub['t']], [])) === 'json:{"done":false}');
$signup = hook($both, $srow->id, $tronCharge($owner, 0));
check('the signup charge (period 0) pays the invoice, Tron transaction, reference tron:', is_array($signup) && ($signup['invoices'][0]['id'] ?? '') === '201'
    && $signup['transaction_id'] === substr(hexof("ttx-$owner-0", 32), 2) && $signup['reference_id'] === 'tron:' . $owner . ':0' && $signup['amount'] === '10.00');
check('...confirmed with the Tron link status, not the Base one', count(api_calls('/tron/v1/links/status')) === 1 && api_calls('/v1/links/status') === []);
check('the pay page now hears it', outcome(fn () => harness_gateway($both)->validate(['a' => 'state', 's' => 'subscribe', 't' => $sub['t']], [])) === 'json:{"done":true}');
$renewal = hook($both, $srow->id, $tronCharge($owner, 1));
check('a renewal is credit (Blesta applies it to the renewal invoice)', is_array($renewal) && $renewal['invoices'] === null && $renewal['reference_id'] === 'tron:' . $owner . ':1');
check('the same renewal again records nothing', hook($both, $srow->id, $tronCharge($owner, 1)) === null);
$GLOBALS['api']['subscribers'][$srow->link_id][$owner]['last_period'] = 2;
check('an older period announced after a newer one is not credited (NOT_CURRENT)', hook($both, $srow->id, ['id' => '0xold', 'type' => 'subscription.charged',
    'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $owner, 'period_index' => 1]]) === null);
$g = harness_gateway($both);
$held = invoke($g, 'confirmHook', row($srow->id), json_encode($tronCharge($owner, 2, 'subscription.held')));
check('a held renewal records nothing (the invoice stays open: Blesta\'s suspension settings apply)', $held === null && http_response_code() === 200);
check('...and is in the gateway log as a failure with its reason', (bool) array_filter($g->logs, static fn ($l) => $l[1] === false && str_contains((string) $l[2], 'renewal_on_hold') && str_contains((string) $l[2], 'NETWORK_FEE_HIGH')));
$GLOBALS['api']['subscribers'][$srow->link_id][$owner]['last_tx'] = null;
$learned = hook($both, $srow->id, ['id' => '0xl', 'type' => 'subscription.charged', 'data' => ['network' => 'tron', 'link_id' => $srow->link_id, 'subscription_id' => $owner, 'period_index' => 2]]);
check('a renewal without a transaction is still credited once', is_array($learned) && $learned['transaction_id'] === $owner . ':2' && $learned['reference_id'] === 'tron:' . $owner . ':2');
$stranger = hexof('tron-stranger', 32);
check('a stranger on the same link is not credited', hook($both, $srow->id, $tronCharge($stranger, 0)) === null);
check('...and is stopped on Tron', in_array($stranger, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true) && api_calls('/v1/links/stop') === []);
putenv('HARNESS_MODELS={"Services":{"77":{"status":"canceled"}}}');
$after = hook($both, $srow->id, $tronCharge($owner, 3));
check('a charge after the service was cancelled is credit, and collection stops', is_array($after) && $after['invoices'] === null
    && in_array($owner, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true));
putenv('HARNESS_MODELS={"Invoices":{"201":{"id_code":"INV-201","line_items":[{"service_id":77}]}},"Services":{"77":{"status":"active"}}}');

echo "subscriptions on Base with both networks\n";
api_reset();
outcome(fn () => harness_gateway($both)->validate(query($bview['buttons'][1]['url']), []));
check('the Base button makes a Base link, exactly as 1.1.0 (no Tron field)', count(api_calls('/v1/links')) === 1 && api_calls('/v1/links')[0]['recipient'] === $base
    && !isset(api_calls('/v1/links')[0]['tron_recipient']) && api_calls('/tron/v1/links') === []);

echo "refunds\n";
api_reset();
$g = harness_gateway($both);
$g->refund($tpay->reference, '0x' . $txid, 10.0);
check('Base transaction: unsupported, as before, no API call', $g->Input->errors() === ['gateway' => ['unsupported' => 'unsupported']] && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$result = $g->refund('tron:' . $tpay->reference, $txid, 4.0);
$prep = api_calls('/tron/v1/refunds/prepare')[0] ?? [];
check('Tron payment: the Tron API prepares it (intent, tx id, amount in units)', ($prep['intent'] ?? '') === $tpay->intent && ($prep['tx_id'] ?? '') === $txid && ($prep['amount'] ?? '') === '4000000');
check('...the admin is sent to the refund page, and Blesta records no refund', $result === null && str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.tron_page')
    && str_contains(json_encode($g->Input->errors(), JSON_UNESCAPED_SLASHES), 'https://pay-test.p2flux.com/#/refund/p2trefund1.k1.e30.mac'));
$GLOBALS['api']['refund_error'] = 'REFUND_RECORDED_ELSEWHERE';
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, $txid, 10.0);
check('...a refusal is named, nothing recorded', str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.failed') && str_contains(json_encode($g->Input->errors()), 'REFUND_RECORDED_ELSEWHERE'));
api_reset();
$g = harness_gateway($both);
$g->refund('tron:' . $dual->reference, substr($tronLeg, 2), 10.0);
check('both-networks payment paid on Tron: by hand (the API cannot yet), no call', str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.tron_manual') && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $owner . ':1', $renewal['transaction_id'], 10.0);
check('Tron subscription charge: by hand, no call', str_contains(json_encode($g->Input->errors()), 'P2flux.!error.refund.tron_manual') && $GLOBALS['api']['calls'] === []);
$g = harness_gateway($both);
$g->refund('tron:' . $tpay->reference, substr(hexof('x', 32), 2), 10.0);
check('a transaction that is not the recorded one: by hand, no call', str_contains(json_encode($g->Input->errors()), 'tron_manual') && $GLOBALS['api']['calls'] === []);

echo "uninstall\n";
api_reset();
HarnessRecord::instance()->where('id', '=', $srow->id)->update('p2flux_records', ['state' => 'active']); // collecting again
harness_gateway($both)->uninstall(1, false);
check('uninstall stops Tron subscriptions through the Tron API', in_array($owner, array_column(api_calls('/tron/v1/links/stop'), 'subscription_id'), true));

@unlink(getenv('HARNESS_DB'));
@unlink(getenv('HARNESS_DB') . '.lock');
echo $failures === 0 ? "\ntron: all checks passed\n" : "\ntron: {$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
