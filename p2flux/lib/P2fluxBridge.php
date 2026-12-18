<?php
/**
 * Pure helpers for the P2Flux gateway: no Blesta classes, no I/O, so tests/bridge.php can run them
 * under plain PHP.
 */
final class P2fluxBridge
{
    /** Blesta's recurring periods in seconds. P2Flux bills on fixed intervals: a "month" is 30 days. */
    private const PERIOD_SECONDS = ['day' => 86400, 'week' => 604800, 'month' => 2592000, 'year' => 31536000];

    /** Shortest period and smallest amount a P2Flux subscription link accepts. */
    public const MIN_PERIOD = 86400;
    /** The longest period both APIs take (366 days). */
    public const MAX_PERIOD = 31622400;
    public const MIN_SUBSCRIPTION_UNITS = 1000000;

    /**
     * A signed, URL-safe token for the "start a payment" links on Blesta's pay page. It binds the
     * client, the invoices and the amount, so a visitor cannot change who or what a payment is for.
     */
    public static function sign(string $key, array $data): string
    {
        $body = rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), '+/', '-_'), '=');

        return $body . '.' . hash_hmac('sha256', 'p2flux-blesta|' . $body, $key);
    }

    /**
     * What a token offers, without its expiry: the pay page renders a new token on every visit, and every
     * one of them is the same offer (so a second click reuses the payment, and a paid one stays paid).
     */
    public static function offer(array $data): string
    {
        unset($data['x']);
        ksort($data);

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** The data inside a token, or null when it was not made with this key or is malformed. */
    public static function open(string $key, string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', 'p2flux-blesta|' . $parts[0], $key), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    /** Seconds per billing cycle, or null when the period cannot be a P2Flux subscription. */
    public static function periodSeconds($term, $period): ?int
    {
        $term = (int) $term;
        if ($term < 1 || !isset(self::PERIOD_SECONDS[$period])) {
            return null;
        }
        $seconds = $term * self::PERIOD_SECONDS[$period];

        // Both APIs refuse a period above 366 days (PERIOD_OUT_OF_BOUNDS): no button that cannot work.
        return $seconds >= self::MIN_PERIOD && $seconds <= self::MAX_PERIOD ? $seconds : null;
    }

    /** A decimal amount to integer micro-USDC, exactly (no floats): "10.5" -> 10500000. Null when not a plain amount. */
    public static function units($amount): ?int
    {
        $text = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);
        if (preg_match('/^(\d{1,12})(?:\.(\d{1,6}))?$/', $text, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 1000000 + (int) str_pad($m[2] ?? '', 6, '0');
    }

    /** Blesta's amount (a float) as the 2-decimal string P2Flux expects. */
    public static function decimal($amount): string
    {
        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    /**
     * Whether the pay page may offer a subscription: the merchant allows it, Blesta says the invoice
     * recurs, the recurring amount is what is paid now (P2Flux charges one fixed amount per period),
     * and the link limits hold.
     */
    public static function canSubscribe(bool $allowed, $amount, ?array $recur): bool
    {
        if (!$allowed || !$recur || !isset($recur['amount'], $recur['term'], $recur['period'])) {
            return false;
        }
        $now = self::units(self::decimal($amount));
        $each = self::units(self::decimal($recur['amount']));

        return $now !== null && $now === $each && $each >= self::MIN_SUBSCRIPTION_UNITS
            && self::periodSeconds($recur['term'], $recur['period']) !== null;
    }

    /**
     * The description as a P2Flux link label (shown to the buyer): only the characters P2Flux accepts,
     * at most 60, nothing that looks like an address. Null when nothing usable is left.
     */
    public static function label(?string $description): ?string
    {
        $text = preg_replace('/[^A-Za-z0-9 .,:;\'()#&+_!?%\/-]/', '', (string) $description);
        $text = trim(preg_replace('/\s+/', ' ', $text));
        $text = rtrim(substr($text, 0, 60));
        if ($text === '' || preg_match('/\.[A-Za-z]/', $text) === 1 || stripos($text, 'p2flux') !== false) {
            return null;
        }

        return $text;
    }

    /** A random record id; 32 hex is also the shape of a checkout link tag. */
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Invoices as Blesta passes them ([['id' => .., 'amount' => ..]]), kept only when well formed. */
    public static function invoices($list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $invoice) {
            if (isset($invoice['id'], $invoice['amount']) && ctype_digit((string) $invoice['id']) && self::units(self::decimal($invoice['amount'])) !== null) {
                $out[] = ['id' => (string) $invoice['id'], 'amount' => self::decimal($invoice['amount'])];
            }
        }

        return $out;
    }

    /**
     * The invoice numbers bookkeepers see ('code', Blesta's id_code; the id when there is none) joined
     * with '/' as P2Flux's merchant_ref, or null when P2Flux would not accept that as is (more than 64
     * characters, or a character outside its set).
     */
    public static function merchantRef(array $invoices): ?string
    {
        $ref = implode('/', array_map(static fn (array $i): string => (string) ($i['code'] ?? $i['id'] ?? ''), $invoices));

        return preg_match('~^[A-Za-z0-9._:/#-]{1,64}$~D', $ref) === 1 ? $ref : null;
    }

    /** The P2Flux checkout's origin for the environment: messages from the popup are accepted from it only. */
    public static function checkoutOrigin(string $env): string
    {
        return $env === 'test' ? 'https://pay-test.p2flux.com' : 'https://pay.p2flux.com';
    }

    public static function apiUrl(string $env): string
    {
        return $env === 'test' ? 'https://api-test.p2flux.com' : 'https://api.p2flux.com';
    }

    /** The Base chain of an environment (Base, or Base Sepolia for test): what a Base merchant-token message names. */
    public static function baseChain(string $env): int
    {
        return $env === 'test' ? 84532 : 8453;
    }

    public static function validWallet($address): bool
    {
        return is_string($address) && preg_match('/^0x[0-9a-fA-F]{40}$/', $address) === 1
            && strtolower($address) !== '0x' . str_repeat('0', 40);
    }

    // --- USDT on Tron -----------------------------------------------------------------------------
    //
    // A Tron address is base58 and case-sensitive: it is never lowercased. Everything from before 1.2.0 is
    // Base, and nothing written then says so: settings without `networks` are Base only, a record whose
    // tokens are not Tron's is a Base record. That is the whole upgrade path - no migration.

    /** The settings choice: which networks the gateway takes. Absent (every install before 1.2.0) = base. */
    public const NETWORK_CHOICES = ['base', 'tron', 'both'];

    /** The Tron API takes payments and subscription links from 1 USDT. */
    public const TRON_MIN_UNITS = 1000000;

    /** Chain ids inside P2Flux link tokens that belong to the Tron API (mainnet, Nile). */
    private const TRON_CHAINS = [728126428, 3448148188];

    /** The Tron chain of an environment (Tron mainnet, or Nile for test): what a merchant-token message names. */
    public static function tronChain(string $env): int
    {
        return $env === 'test' ? self::TRON_CHAINS[1] : self::TRON_CHAINS[0];
    }

    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /**
     * A Tron address: base58check, 25 bytes, version 0x41, checksum = the first four bytes of a double SHA-256,
     * not the zero address. A typo almost always fails the checksum - USDT sent to a mistyped address is gone.
     */
    public static function validTronWallet($address): bool
    {
        if (!is_string($address) || preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $address) !== 1) {
            return false;
        }
        $bytes = self::base58Decode($address);
        if ($bytes === null || strlen($bytes) !== 25 || $bytes[0] !== "\x41") {
            return false;
        }
        $check = substr(hash('sha256', hash('sha256', substr($bytes, 0, 21), true), true), 0, 4);

        return hash_equals($check, substr($bytes, 21, 4)) && substr($bytes, 1, 20) !== str_repeat("\0", 20);
    }

    /**
     * The networks the gateway takes right now: chosen in the settings AND with a valid wallet for it, Base
     * first. A network without a wallet is never offered.
     *
     * @return list<string>
     */
    public static function networks(array $meta): array
    {
        $choice = (string) ($meta['networks'] ?? 'base');
        $out = [];
        if ($choice !== 'tron' && self::validWallet($meta['recipient'] ?? null)) {
            $out[] = 'base';
        }
        if (($choice === 'tron' || $choice === 'both') && self::validTronWallet($meta['tron_recipient'] ?? null)) {
            $out[] = 'tron';
        }

        return $out;
    }

    /** Is this P2Flux token the Tron API's: its own (`p2t...`), or a payment link carrying a Tron chain id? */
    public static function tronToken($token): bool
    {
        if (!is_string($token)) {
            return false;
        }
        if (str_starts_with($token, 'p2t')) {
            return true;
        }
        if (!str_starts_with($token, 'p2l1.') && !str_starts_with($token, 'p2lm1.')) {
            return false;
        }
        $payload = self::payload($token);

        return is_array($payload) && in_array($payload['c'] ?? null, self::TRON_CHAINS, true);
    }

    /**
     * A P2Flux token's payload (<prefix>.<kid>.<payload>.<mac>), read without checking the MAC: the API checks it.
     * Only ever used to pick the API, or the wallet a payment went to; never to decide that money arrived.
     */
    public static function payload($token): ?array
    {
        $json = is_string($token) ? base64_decode(strtr(explode('.', $token)[2] ?? '', '-_', '+/'), true) : false;
        $payload = is_string($json) ? json_decode($json, true) : null;

        return is_array($payload) ? $payload : null;
    }

    /** Micro-units as a decimal with at least 2 places, exactly: 13000000 -> "13.00", 12860100 -> "12.8601". */
    public static function fromUnits(int $units): string
    {
        $fraction = rtrim(str_pad((string) ($units % 1000000), 6, '0', STR_PAD_LEFT), '0');

        return intdiv($units, 1000000) . '.' . str_pad($fraction, 2, '0');
    }

    /** A both-networks subscription link (P2F-DUAL-SUB-001): a Base link whose terms name the Tron wallet and `q`. */
    public static function dualLink($token): bool
    {
        if (!is_string($token) || !str_starts_with($token, 'p2l1.') || self::tronToken($token)) {
            return false;
        }
        $payload = self::payload($token);

        return is_array($payload) && isset($payload['q'], $payload['d']);
    }

    /** A Base payment that also takes USDT on Tron (its intent names a Tron wallet, `tr`). */
    public static function dualToken($token): bool
    {
        return is_string($token) && str_starts_with($token, 'p2f1.') && is_string(self::payload($token)['tr'] ?? null);
    }

    /**
     * The Tron wallet a payment's USDT goes to, as base58: a Tron payment's (`p2t2` intent) recipient, or the Tron wallet
     * (`tr`) of a Base payment that also takes USDT. Null when the intent does not say.
     */
    public static function intentRecipient($intent): ?string
    {
        $payload = is_string($intent) ? self::payload($intent) : null;
        $hex = match (true) {
            is_string($intent) && str_starts_with($intent, 'p2t') => $payload['recipient'] ?? null,
            self::dualToken($intent) => $payload['tr'] ?? null,
            default => null,
        };
        if (!is_string($hex) || preg_match('/^0x[0-9a-fA-F]{40}$/D', $hex) !== 1) {
            return null;
        }
        $bytes = "\x41" . hex2bin(substr($hex, 2));
        $address = self::base58Encode($bytes . substr(hash('sha256', hash('sha256', $bytes, true), true), 0, 4));

        return self::validTronWallet($address) ? $address : null;
    }

    /**
     * A Tron transaction id as Blesta keeps it: 64 hex without 0x, as Tronscan shows it - so it can never be taken
     * for a Base hash (always 0x). Null when $id is not one.
     */
    public static function tronTx($id): ?string
    {
        $bare = strtolower((string) preg_replace('/^0x/i', '', (string) $id));

        return preg_match('/^[0-9a-f]{64}$/D', $bare) === 1 ? $bare : null;
    }

    /** Bytes to base58 (the inverse of base58Decode). */
    private static function base58Encode(string $bytes): string
    {
        $digits = [];
        foreach (str_split($bytes) as $char) {
            $carry = ord($char);
            foreach ($digits as $j => $digit) {
                $carry += $digit << 8;
                $digits[$j] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $digits[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }
        $out = '';
        for ($i = 0; $i < strlen($bytes) && $bytes[$i] === "\0"; $i++) {
            $out .= '1';
        }
        foreach (array_reverse($digits) as $digit) {
            $out .= self::BASE58[$digit];
        }

        return $out;
    }

    /** Base58 to bytes, or null. Pure PHP: no bcmath or gmp needed. */
    private static function base58Decode(string $text): ?string
    {
        $bytes = [];
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $carry = strpos(self::BASE58, $text[$i]);
            if ($carry === false) {
                return null;
            }
            foreach ($bytes as $j => $byte) {
                $carry += $byte * 58;
                $bytes[$j] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xff;
                $carry >>= 8;
            }
        }
        for ($i = 0; $i < $len && $text[$i] === '1'; $i++) {
            $bytes[] = 0;
        }

        return implode('', array_map('chr', array_reverse($bytes)));
    }
}
