<?php
/**
 * A scripted P2Flux API (Base and Tron) for tests/tron.php and tests/upgrade.php: no network. Every request is
 * kept in $GLOBALS['api']['calls'] as [path, payload]; answers follow the shapes of core e209537 (Base API, and
 * the Tron API under /tron) as far as the gateway and the SDK read them.
 *
 * Tests steer it through $GLOBALS['api']: 'verdict' (the next verify answer), 'order_status' (a Tron payment not
 * found: where it stands), 'subscribers' (link id => list), 'refund_error' (a code the refund prepare answers with),
 * 'refund_verdict' (the refund verify answer: [http status, body]), 'no_watch' (payments created without a webhook,
 * as when P2Flux's watch capacity is full), 'keys' (webhook signing keys). Headers sent are
 * kept in $GLOBALS['api']['headers'] (path => list).
 *
 * Backend A-H: a both-networks payment's `notify_duplicates` is echoed (signed into the intent as `nd`), or refused as
 * INVALID_REQUEST with 'no_duplicate_events' (an API from before it); a Base refund by `refund_reference` `tron:` needs
 * the Tron wallet's merchant token; 'refund_error' may be a whole [status, body] (REFUND_IN_PROGRESS).
 *
 * As e209537: a Tron push refund (`p2t2` intent) is prepared only with a merchant token for the receiving wallet
 * (`p2flux-merchant-token`, from /tron/v1/merchant-token), else EXCHANGE_NOT_SELLER / MERCHANT_TOKEN_REQUIRED.
 */
const NILE = 3448148188;
const BASE_SEPOLIA = 84532;
const TRON_WALLET = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';

function hexof(string $seed, int $bytes): string
{
    return '0x' . substr(hash('sha256', $seed), 0, $bytes * 2);
}

/** A P2Flux-shaped token: <prefix>.<kid>.<payload>.<mac>. Only the payload is read (by the SDK, to route). */
function token(string $prefix, array $payload): string
{
    return $prefix . '.k1.' . rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=') . '.mac';
}

/** A Tron address as P2Flux tokens carry it: 0x + the 20 bytes after 0x41. */
function tron_hex(string $address): string
{
    return '0x' . bin2hex(substr((new ReflectionMethod('P2fluxBridge', 'base58Decode'))->invoke(null, $address), 1, 20));
}

function api_reset(): void
{
    // `n` survives a reset: references and link ids stay unique within a run.
    $GLOBALS['api'] = ['calls' => [], 'headers' => [], 'n' => $GLOBALS['api']['n'] ?? 0, 'subscribers' => [], 'verdict' => null, 'order_status' => 'none',
        'refund_error' => null, 'refund_verdict' => null, 'keys' => []];
}

/** The calls to $path, oldest first (payloads). */
function api_calls(string $path): array
{
    return array_values(array_map(static fn ($c) => $c[1], array_filter($GLOBALS['api']['calls'], static fn ($c) => $c[0] === $path)));
}

api_reset();
/** The merchant token the scripted Tron API issues for TRON_WALLET (one per run). */
const MERCHANT_TOKEN = 'p2tmt1.k1.e30.mac';

$GLOBALS['harness_api'] = static function (string $path, array $payload, array $headers = []) {
    $api = &$GLOBALS['api'];
    $api['calls'][] = [$path, $payload];
    $api['headers'][$path][] = $headers;
    $tron = str_starts_with($path, '/tron/');
    $route = $tron ? substr($path, 5) : $path;
    switch ($route) {
        case '/v1/capabilities':
            return [200, ['webhook_signing_keys' => $api['keys']]];
        case '/v1/payments':
            if (!empty($api['no_duplicate_events']) && isset($payload['notify_duplicates'])) {
                return [400, ['error' => 'INVALID_REQUEST']];
            }
            $n = ++$api['n'];
            $reference = hexof("ref$n", 32);

            // The payload as core signs it: a Tron intent names its recipient, a Base one its Tron wallet (`tr`) if any.
            $own = ['reference' => $reference] + ($tron ? ['recipient' => tron_hex($payload['recipient'])] : [])
                + (!$tron && isset($payload['tron_recipient']) ? ['tr' => tron_hex($payload['tron_recipient'])] : [])
                + (!empty($payload['notify_duplicates']) ? ['nd' => 1] : []);

            return [200, ['intent' => token($tron ? 'p2t2' : 'p2f1', $own), 'reference' => $reference, 'amount' => $payload['amount'],
                'expires_at' => time() + 3600, 'notify_url' => empty($api['no_watch']) ? ($payload['notify_url'] ?? null) : null, 'pay' => []] + ($tron ? ['network' => 'tron'] : [])
                + (!empty($payload['notify_duplicates']) ? ['notify_duplicates' => true] : [])];
        case '/v1/payments/verify':
            if (is_array($api['verdict'])) {
                return [200, $api['verdict']];
            }

            // The Tron API answers "not paid" with 200 and where the order stands; the Base API with a 404.
            return $tron ? [200, ['valid' => false, 'code' => 'PAYMENT_NOT_FOUND', 'status' => $api['order_status']]] : [404, ['error' => 'PAYMENT_NOT_FOUND']];
        case '/v1/payments/recover':
            // The Base API's search (recoverAny: a both-networks payment's Tron side too).
            return is_array($api['verdict']) ? [200, ['found' => true] + $api['verdict']] : [404, ['error' => 'PAYMENT_NOT_FOUND', 'found' => false]];
        case '/v1/merchant-token':
            // The Tron API: the store's Tron wallet; the Base API: the store's Base wallet (tests/tron.php $base).
            if (isset($api['merchant_token_answer'])) {
                return $api['merchant_token_answer'];
            }
            return ($payload['wallet'] ?? '') === ($tron ? TRON_WALLET : '0x' . str_repeat('ab', 20)) && preg_match('/^0x[0-9a-f]{130}$/', (string) ($payload['signature'] ?? '')) === 1
                ? [200, ['merchant_token' => MERCHANT_TOKEN, 'expires_at' => time() + 30 * 86400]]
                : [401, ['error' => 'INVALID_SIGNATURE']];
        case '/v1/links':
            // A test may act while P2Flux creates the link (another tab clicking at the same moment).
            if (is_callable($api['on_link'] ?? null)) {
                $act = $api['on_link'];
                $GLOBALS['api']['on_link'] = null;
                $act();
            }
            // P2F-DUAL-SUB-001: a Base subscription link with the Tron wallet (`d`, `q`), or refused as by an API without it.
            $dual = !$tron && isset($payload['tron_recipient']) && ($payload['kind'] ?? '') === 'subscription';
            if ($dual && !empty($api['no_dual_subscriptions'])) {
                return [400, ['error' => 'INVALID_REQUEST', 'reason' => 'DUAL_SUBSCRIPTIONS_OFF']];
            }
            $n = ++$api['n'];
            $id = hexof("link$n", 16);
            $terms = ['c' => $tron ? NILE : BASE_SEPOLIA, 'i' => $id] + ($dual ? ['d' => tron_hex($payload['tron_recipient']), 'q' => !empty($payload['single']) ? 2 : 1] : []);

            return [200, ['link' => token('p2l1', $terms), 'manage' => token('p2lm1', $terms), 'id' => $id, 'kind' => 'subscription',
                'expires_at' => time() + 86400 * 365] + ($tron ? ['network' => 'tron'] : []) + ($dual ? ['dual' => true, 'single' => !empty($payload['single'])] : [])];
        case '/v1/links/status':
            $json = base64_decode(strtr(explode('.', $payload['manage'])[2], '-_', '+/'));
            $id = json_decode($json, true)['i'];

            return [200, ['id' => $id, 'kind' => 'subscription', 'subscribers' => array_values($api['subscribers'][$id] ?? [])] + ($tron ? ['network' => 'tron'] : [])];
        case '/v1/links/stop':
            return [200, ['subscription_id' => $payload['subscription_id'], 'state' => 'stopped']];
        case '/v1/refunds/prepare':
            if ($tron && str_starts_with((string) ($payload['intent'] ?? ''), 'p2t2.') && ($headers['p2flux-merchant-token'] ?? '') !== MERCHANT_TOKEN) {
                return [403, ['error' => 'EXCHANGE_NOT_SELLER', 'action' => 'INVALID_REQUEST', 'reason' => 'MERCHANT_TOKEN_REQUIRED']];
            }

            // A dual payment's USDT (`tron:` reference) on the Base API: only for the Tron wallet's merchant token.
            if (!$tron && str_starts_with((string) ($payload['refund_reference'] ?? ''), 'tron:') && ($headers['p2flux-merchant-token'] ?? '') !== MERCHANT_TOKEN) {
                return [403, ['error' => 'EXCHANGE_NOT_SELLER', 'action' => 'INVALID_REQUEST', 'reason' => 'MERCHANT_TOKEN_REQUIRED']];
            }
            if (is_array($api['refund_error'])) {
                return $api['refund_error'];
            }
            $usdt = $tron || str_starts_with((string) ($payload['refund_reference'] ?? ''), 'tron:');

            return $api['refund_error'] ? [400, ['error' => $api['refund_error']]] : [200, ['refund_token' => $usdt ? 'p2trefund1.k1.e30.mac' : 'p2r1.k1.e30.mac', 'refund_amount' => '1']];
        case '/v1/refunds/verify':
            return $api['refund_verdict'] ?? [409, ['network' => 'tron', 'status' => 'CONFIRMING', 'state' => 'confirming', 'refund_tx_id' => $payload['refund_tx_id'] ?? '']];
    }

    return [404, ['error' => 'NOT_FOUND']];
};
