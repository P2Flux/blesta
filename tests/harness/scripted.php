<?php
/**
 * A scripted P2Flux API (Base and Tron) for tests/tron.php and tests/upgrade.php: no network. Every request is
 * kept in $GLOBALS['api']['calls'] as [path, payload]; answers follow the shapes of core e209537 (Base API, and
 * the Tron API under /tron) as far as the gateway and the SDK read them.
 *
 * Tests steer it through $GLOBALS['api']: 'verdict' (the next verify answer), 'subscribers' (link id => list),
 * 'refund_error' (a code the refund prepare answers with), 'keys' (webhook signing keys).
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

function api_reset(): void
{
    // `n` survives a reset: references and link ids stay unique within a run.
    $GLOBALS['api'] = ['calls' => [], 'n' => $GLOBALS['api']['n'] ?? 0, 'subscribers' => [], 'verdict' => null, 'refund_error' => null, 'keys' => []];
}

/** The calls to $path, oldest first (payloads). */
function api_calls(string $path): array
{
    return array_values(array_map(static fn ($c) => $c[1], array_filter($GLOBALS['api']['calls'], static fn ($c) => $c[0] === $path)));
}

api_reset();
$GLOBALS['harness_api'] = static function (string $path, array $payload) {
    $api = &$GLOBALS['api'];
    $api['calls'][] = [$path, $payload];
    $tron = str_starts_with($path, '/tron/');
    $route = $tron ? substr($path, 5) : $path;
    switch ($route) {
        case '/v1/capabilities':
            return [200, ['webhook_signing_keys' => $api['keys']]];
        case '/v1/payments':
            $n = ++$api['n'];
            $reference = hexof("ref$n", 32);

            return [200, ['intent' => token($tron ? 'p2t2' : 'p2f1', ['reference' => $reference]), 'reference' => $reference, 'amount' => $payload['amount'],
                'expires_at' => time() + 3600, 'notify_url' => $payload['notify_url'] ?? null, 'pay' => []] + ($tron ? ['network' => 'tron'] : [])];
        case '/v1/payments/verify':
            return is_array($api['verdict']) ? [200, $api['verdict']] : [404, ['error' => 'PAYMENT_NOT_FOUND']];
        case '/v1/links':
            $n = ++$api['n'];
            $id = hexof("link$n", 16);
            $terms = ['c' => $tron ? NILE : BASE_SEPOLIA, 'i' => $id];

            return [200, ['link' => token('p2l1', $terms), 'manage' => token('p2lm1', $terms), 'id' => $id, 'kind' => 'subscription',
                'expires_at' => time() + 86400 * 365] + ($tron ? ['network' => 'tron'] : [])];
        case '/v1/links/status':
            $json = base64_decode(strtr(explode('.', $payload['manage'])[2], '-_', '+/'));
            $id = json_decode($json, true)['i'];

            return [200, ['id' => $id, 'kind' => 'subscription', 'subscribers' => array_values($api['subscribers'][$id] ?? [])] + ($tron ? ['network' => 'tron'] : [])];
        case '/v1/links/stop':
            return [200, ['subscription_id' => $payload['subscription_id'], 'state' => 'stopped']];
        case '/v1/refunds/prepare':
            return $api['refund_error'] ? [400, ['error' => $api['refund_error']]] : [200, ['refund_token' => 'p2trefund1.k1.e30.mac', 'refund_amount' => '1']];
    }

    return [404, ['error' => 'NOT_FOUND']];
};
