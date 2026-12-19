<?php
/**
 * P2Flux gateway for Blesta: USDC on Base and USDT on Tron, payments and subscriptions, non-custodial.
 *
 * The buyer pays in P2Flux's hosted checkout (a popup); the money goes straight from the buyer's wallet
 * to the merchant's wallet, never through P2Flux or Blesta. Blesta learns about a payment through the
 * gateway callback, which only ever records what the P2Flux API itself confirms on chain:
 *
 *   ?a=pay|subscribe&t=<signed token>  start: mint the payment (or subscription link), go to the checkout
 *   ?a=return&r=<reference>&tx=<hash>  the buyer's browser, right after paying (fast path)
 *   ?a=hook&k=<record>                 P2Flux's webhook (authoritative; retried for ~18 hours)
 *   ?a=state&s=pay|subscribe&t=<token> the pay page asks whether its payment is recorded (Tron's checkout
 *                                      window tells the page nothing): for a Tron payment it also asks the API,
 *                                      so a lost webhook does not leave the invoice unpaid
 *   ?a=refund&t=<token>                the admin's Tron refund page (the token comes from Refund in Blesta)
 *
 * Client, invoices and amount come from this gateway's own record, never from query parameters;
 * the amount paid comes from the API's verdict. transaction_id is the chain transaction hash, so a
 * repeated callback edits the same Blesta transaction instead of adding one.
 *
 * Networks: USDC on Base (every install before 1.2.0, and the default) and USDT on Tron. A record's network
 * is its tokens' (P2fluxBridge::tronToken); a Tron transaction is kept as Tronscan shows it (64 hex, no 0x)
 * and its Blesta reference_id starts with `tron:`. A Base-only install reads and writes exactly what 1.1.0 did.
 *
 * @link https://p2flux.com/docs/blesta.html
 */
use P2FluxBlesta\Vendor\P2Flux\P2FluxClient;
use P2FluxBlesta\Vendor\P2Flux\P2FluxException;

class P2flux extends NonmerchantGateway
{
    private const TABLE = 'p2flux_records';

    /** @var array Gateway settings */
    private $meta;

    public function __construct()
    {
        foreach (['P2FluxException', 'ChargeResult', 'CurlTransport', 'P2FluxClient'] as $file) {
            require_once dirname(__FILE__) . DS . 'vendor' . DS . 'p2flux' . DS . $file . '.php';
        }
        require_once dirname(__FILE__) . DS . 'lib' . DS . 'P2fluxBridge.php';

        Language::loadLang('p2flux', null, dirname(__FILE__) . DS . 'language' . DS);
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');
        Loader::loadComponents($this, ['Input', 'Record']);
    }

    // --- install --------------------------------------------------------------------------------

    public function install()
    {
        try {
            $this->Record
                ->setField('id', ['type' => 'varchar', 'size' => 32])
                ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('kind', ['type' => 'varchar', 'size' => 12])
                ->setField('token_hash', ['type' => 'char', 'size' => 64])
                ->setField('client_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('invoices', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('amount', ['type' => 'varchar', 'size' => 32])
                ->setField('env', ['type' => 'varchar', 'size' => 8])
                ->setField('intent', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('reference', ['type' => 'varchar', 'size' => 66, 'is_null' => true, 'default' => null])
                ->setField('link_id', ['type' => 'varchar', 'size' => 34, 'is_null' => true, 'default' => null])
                ->setField('link', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('manage', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('service_ids', ['type' => 'text', 'is_null' => true, 'default' => null])
                ->setField('subscription_id', ['type' => 'varchar', 'size' => 66, 'is_null' => true, 'default' => null])
                ->setField('state', ['type' => 'varchar', 'size' => 16, 'is_null' => true, 'default' => null])
                ->setField('tx_hash', ['type' => 'varchar', 'size' => 66, 'is_null' => true, 'default' => null])
                ->setField('created', ['type' => 'int', 'size' => 10, 'unsigned' => true])
                ->setField('expires', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
                ->setKey(['id'], 'primary')
                ->setKey(['token_hash'], 'index')
                ->setKey(['reference'], 'index')
                ->setKey(['expires'], 'index')
                ->create(self::TABLE, true);
        } catch (Exception $e) {
            $this->Input->setErrors(['db' => ['create' => $e->getMessage()]]);
        }
    }

    public function uninstall($gateway_id, $last_instance)
    {
        /* The links keep charging buyers' wallets after the gateway is gone, and their manage tokens live
         * only in this table: stop this company's active subscriptions first (best effort). */
        $company = (int) Configure::get('Blesta.company_id');
        $rows = $this->Record->select()->from(self::TABLE)->where('kind', '=', 'subscribe')->where('company_id', '=', $company)->fetchAll();
        foreach ($rows as $row) {
            if (!empty($row->subscription_id) && !in_array($row->state, ['stopped', 'ended'], true)) {
                try {
                    $this->client((string) $row->env)->stopPaymentLink((string) $row->manage, (string) $row->subscription_id);
                } catch (Throwable $e) {
                    // Not log(): Blesta has already removed the gateway row, and log() needs it.
                    error_log('p2flux: stop on uninstall failed for ' . $row->subscription_id . ': ' . $e->getMessage());
                }
            }
        }
        // The records are the only proof of which wallet payment belongs to which invoice: kept unless
        // this is the last P2Flux gateway installed anywhere.
        if ($last_instance) {
            $this->Record->drop(self::TABLE);
        }
    }

    // --- settings -------------------------------------------------------------------------------

    public function setMeta(?array $meta = null)
    {
        $this->meta = $meta;
    }

    public function setCurrency($currency)
    {
        $this->currency = $currency;
    }

    public function encryptableFields()
    {
        // P2Flux has no API key or secret: nothing to encrypt.
        return [];
    }

    public function getSettings(?array $meta = null)
    {
        $this->view = $this->makeView('settings', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        $this->view->set('meta', $meta);
        $this->view->set('environments', [
            'live' => Language::_('P2flux.environment.live', true),
            'test' => Language::_('P2flux.environment.test', true),
        ]);
        $this->view->set('networks', [
            'base' => Language::_('P2flux.networks.base', true),
            'tron' => Language::_('P2flux.networks.tron', true),
            'both' => Language::_('P2flux.networks.both', true),
        ]);
        $this->view->set('callback_url', $this->callbackUrl([], $meta ?? []));

        return $this->view->fetch();
    }

    public function editSettings(array $meta)
    {
        foreach (['gas_mode', 'subscriptions'] as $flag) {
            $meta[$flag] = (($meta[$flag] ?? 'false') === 'true') ? 'true' : 'false';
        }
        $meta['recipient'] = trim($meta['recipient'] ?? '');
        $meta['callback_base'] = rtrim(trim($meta['callback_base'] ?? ''), '/');
        // Settings saved before 1.2.0 have neither: Base only, as they always were. A Tron address keeps its case.
        $meta['networks'] = (string) ($meta['networks'] ?? 'base');
        $meta['tron_recipient'] = trim($meta['tron_recipient'] ?? '');

        $this->Input->setRules([
            'recipient' => ['valid' => [
                'rule' => [[$this, 'validWalletFor'], 'base', $meta['networks']],
                'message' => Language::_('P2flux.!error.recipient.valid', true),
            ]],
            'environment' => ['valid' => [
                'rule' => ['in_array', ['live', 'test']],
                'message' => Language::_('P2flux.!error.environment.valid', true),
            ]],
            'callback_base' => ['valid' => [
                'if_set' => true,
                'rule' => [[$this, 'validCallbackBase']],
                'message' => Language::_('P2flux.!error.callback_base.valid', true),
            ]],
            'networks' => ['valid' => [
                'rule' => ['in_array', P2fluxBridge::NETWORK_CHOICES],
                'message' => Language::_('P2flux.!error.networks.valid', true),
            ]],
            'tron_recipient' => ['valid' => [
                'rule' => [[$this, 'validWalletFor'], 'tron', $meta['networks']],
                'message' => Language::_('P2flux.!error.tron_recipient.valid', true),
            ]],
        ]);
        $this->Input->validates($meta);

        return $meta;
    }

    /**
     * A wallet setting: required (and valid) when the chosen networks take that network, otherwise empty or
     * valid - a Tron-only merchant needs no Base wallet, a Base-only one no Tron wallet.
     */
    public function validWalletFor($value, string $network, string $choice): bool
    {
        $needed = $network === 'tron' ? $choice !== 'base' : $choice !== 'tron';
        if (!$needed && (string) $value === '') {
            return true;
        }

        return $network === 'tron' ? P2fluxBridge::validTronWallet($value) : P2fluxBridge::validWallet($value);
    }

    /** Empty, or an https base URL ending in .../callback/gw (no query, no fragment). */
    public function validCallbackBase($value)
    {
        return $value === '' || preg_match('#^https://[^\s?\#]+/callback/gw$#', (string) $value) === 1;
    }

    // --- pay page -------------------------------------------------------------------------------

    public function buildProcess(array $contact_info, $amount, ?array $invoice_amounts = null, ?array $options = null)
    {
        $env = $this->env();
        $networks = P2fluxBridge::networks($this->meta ?? []);
        $base = in_array('base', $networks, true);
        $data = [
            'co' => (int) Configure::get('Blesta.company_id'),
            'c' => (int) ($contact_info['client_id'] ?? 0),
            'i' => P2fluxBridge::invoices($invoice_amounts),
            'a' => P2fluxBridge::decimal($amount),
            'e' => $env,
            // The wallet and network at render time: a switch in the settings invalidates open pay pages.
            // ('' when Base is off; a Tron offer adds its Tron wallet as `tr`.)
            'r' => $base ? strtolower((string) $this->meta['recipient']) : '',
            'd' => mb_substr((string) ($options['description'] ?? ''), 0, 80),
            // The page renders fresh links on every visit; an old one stops working after a day.
            'x' => time() + 86400,
        ];
        $this->view = $this->makeView('process', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        // USDT on Tron from 1 USDT (the Tron API's least); below it a store that also takes Base offers Base only.
        $tron = in_array('tron', $networks, true) && P2fluxBridge::units($data['a']) >= P2fluxBridge::TRON_MIN_UNITS;
        if ($data['c'] < 1 || (!$base && !$tron)) {
            $this->view->set('unavailable', $networks === ['tron'] && $data['c'] > 0 ? 'P2flux.unavailable_tron_min' : 'P2flux.unavailable');

            return $this->view->fetch();
        }
        $tronData = $tron ? ['tr' => (string) $this->meta['tron_recipient']] : [];

        // Nothing is created at P2Flux until the buyer clicks: this page renders on every visit.
        // One payment either way: with both networks it is a Base payment that also takes USDT (the checkout asks).
        $payToken = P2fluxBridge::sign($this->key(), $data + $tronData);
        $payUrl = $this->browserUrl(['a' => 'pay', 't' => $payToken]);
        $this->view->set('pay_url', $payUrl);
        $buttons = [[
            'url' => $payUrl,
            'label' => Language::_($tron ? ($base ? 'P2flux.pay_both' : 'P2flux.pay_tron') : 'P2flux.pay', true),
            'state' => $tron ? $this->browserUrl(['a' => 'state', 's' => 'pay', 't' => $payToken]) : '',
            'subscribe' => false,
        ]];
        $recur = $options['recur'] ?? null;
        $canSubscribe = P2fluxBridge::canSubscribe(($this->meta['subscriptions'] ?? 'true') === 'true', $amount, $recur);
        $services = $canSubscribe ? $this->serviceIds($data['i']) : [];
        $active = $canSubscribe ? $this->covering($data['c'], $services) : [];
        $pending = $canSubscribe && $active === [] ? $this->pendingSignups($data['c'], $services) : [];
        $every = $canSubscribe ? $this->every((int) $recur['term'], (string) $recur['period']) : '';
        if ($active !== []) {
            /* An automatic payment already pays for these services (either network): never a second one alongside it,
             * and never a replacement from here. Its status and how to manage it are shown instead (senior round 3). */
            $this->view->set('subscribed', true);
            $this->view->set('subscription', $this->subscriptionStatus($active[0], $every));
        } elseif ($canSubscribe) {
            $data['p'] = P2fluxBridge::periodSeconds($recur['term'], $recur['period']);
            $data['t'] = (int) $recur['term'];
            $data['u'] = (string) $recur['period'];
            $this->view->set('every', $every);
            /* Both networks (P2F-DUAL-SUB-001): ONE button. The client's wallet in P2Flux's checkout decides - USDC on Base or
             * USDT on Tron - and the subscription stays on that network. One network: its own button, as before. */
            if ($base && $tron) {
                $dual = $data + $tronData + ['n' => 'both'];
                $token = P2fluxBridge::sign($this->key(), $dual);
                $url = $this->browserUrl(['a' => 'subscribe', 't' => $token]);
                $this->view->set('subscribe_url', $url);
                // Polled like a Tron one: a client who subscribes with TronLink is told by the server, not the checkout.
                $buttons[] = ['url' => $url, 'label' => Language::_('P2flux.subscribe_both', true, $every),
                    'state' => $this->browserUrl(['a' => 'state', 's' => 'subscribe', 't' => $token]), 'subscribe' => true,
                    'offer' => hash('sha256', 'subscribe|' . P2fluxBridge::offer($dual))];
            } elseif ($base) {
                $url = $this->browserUrl(['a' => 'subscribe', 't' => P2fluxBridge::sign($this->key(), $data)]);
                $this->view->set('subscribe_url', $url);
                $buttons[] = ['url' => $url, 'label' => Language::_($tron ? 'P2flux.subscribe_base' : 'P2flux.subscribe', true, $every), 'state' => '', 'subscribe' => true,
                    'offer' => hash('sha256', 'subscribe|' . P2fluxBridge::offer($data))];
            }
            if ($tron && !$base) {
                $token = P2fluxBridge::sign($this->key(), $data + $tronData + ['n' => 'tron']);
                $url = $this->browserUrl(['a' => 'subscribe', 't' => $token]);
                $this->view->set('subscribe_tron_url', $url);
                $buttons[] = ['url' => $url, 'label' => Language::_('P2flux.subscribe_tron', true, $every),
                    'state' => $this->browserUrl(['a' => 'state', 's' => 'subscribe', 't' => $token]), 'subscribe' => true,
                    'offer' => hash('sha256', 'subscribe|' . P2fluxBridge::offer($data + $tronData + ['n' => 'tron']))];
            }
            if ($pending !== []) {
                /* A signup for these services was started a moment ago and waits for its wallet: only its own button stays
                 * (it continues the same link: a double click or a second tab is the same signup), never another one. */
                $buttons = array_values(array_filter($buttons, static fn ($b) => !$b['subscribe'] || ($b['offer'] ?? '') === $pending[0]->token_hash));
                foreach ($buttons as &$button) {
                    if ($button['subscribe']) {
                        $button['label'] = Language::_('P2flux.subscribe_continue', true);
                    }
                }
                unset($button);
                $this->view->set('pending_signup', Language::_('P2flux.signup_pending', true, gmdate('H:i', (int) $pending[0]->created) . ' UTC',
                    gmdate('H:i', (int) $pending[0]->created + self::SIGNUP_PENDING) . ' UTC'));
            }
        }
        $this->view->set('buttons', $buttons);
        $this->view->set('tron', $tron);
        // The USDT on Tron note only where Tron is the only coin: with both, no coin is named before the wallet decides.
        $this->view->set('tron_note', $tron && !$base);
        $this->view->set('origin', P2fluxBridge::checkoutOrigin($env));
        $this->view->set('return_url', (string) ($options['return_url'] ?? ''));
        $this->view->set('callback_url', $this->browserUrl(['a' => 'return']));
        $this->view->set('test_mode', $env === 'test');

        return $this->view->fetch();
    }

    // --- callback -------------------------------------------------------------------------------

    public function validate(array $get, array $post)
    {
        $action = (string) ($get['a'] ?? '');
        if ($action === 'pay' || $action === 'subscribe') {
            return $this->start($action, (string) ($get['t'] ?? ''));
        }
        if ($action === 'state') {
            return $this->state((string) ($get['s'] ?? ''), (string) ($get['t'] ?? ''));
        }
        if ($action === 'refund') {
            return $this->refundPage($get, $post);
        }
        $record = $this->record($get);
        if (!$record) {
            $this->Input->setErrors($this->getCommonError('invalid'));

            return;
        }
        if ($record->env === 'test' && $this->env() === 'live') {
            // A test payment after the switch to Mainnet: never recorded. (Live money made while the gateway
            // is temporarily in test mode is still recorded: it is verified on its own network.)
            $this->log($this->requestUri(), json_encode(['ignored' => 'test payment, gateway is live']), 'output', false);

            return;
        }
        $hookType = $action === 'hook' ? (string) (json_decode((string) file_get_contents('php://input'), true)['type'] ?? '') : '';
        // A paid payment still hears of money beside it: a notice (late, overpaid, ...) or a duplicate payment.
        if ($record->kind === 'pay' && !empty($record->tx_hash) && !self::isNotice($hookType) && $hookType !== 'payment.duplicate') {
            // Already recorded: nothing left to do, and no API call for a repeat or a replay. A browser naming another
            // transaction (the client paid twice, e.g. once per network) is logged: that money is to be refunded.
            $tx = strtolower((string) ($get['tx'] ?? ''));
            if ($action === 'return' && $tx !== '' && preg_replace('/^0x/', '', $tx) !== preg_replace('/^0x/', '', (string) $record->tx_hash)) {
                $this->log($this->requestUri(), json_encode(['warning' => 'another transaction for a paid invoice: check it in your wallet and refund it if it arrived', 'tx' => substr($tx, 0, 66), 'recorded' => $record->tx_hash]), 'output', false);
            }

            return;
        }
        if ($action === 'hook') {
            // Claim and record must not be split by a client disconnect or a slow stop call.
            ignore_user_abort(true);
            @set_time_limit(120);
        }
        try {
            if ($action === 'return' && $record->kind === 'pay') {
                return $this->confirmReturn($record, (string) ($get['tx'] ?? ''));
            }
            if ($action === 'hook') {
                // Nothing of its own to record: the turn of a Tron payment whose webhook never came (recoverPending).
                return $this->confirmHook($record, (string) file_get_contents('php://input'))
                    ?? ($this->Input->errors() || http_response_code() >= 400 ? null : $this->recoverPending());
            }
        } catch (P2FluxException $e) {
            // Not final yet (still confirming) or P2Flux unreachable: answer 5xx so the webhook comes again.
            $this->log($this->requestUri(), json_encode(['status' => $e->status, 'action' => $e->action]), 'output', false);
            if ($action === 'hook') {
                http_response_code(503);
            }

            return;
        } catch (InvalidArgumentException | TypeError $e) {
            // A malformed request or answer: refused, never a 500.
            $this->log($this->requestUri(), json_encode(['error' => get_class($e)]), 'output', false);
        }
        $this->Input->setErrors($this->getCommonError('invalid'));
    }

    public function success(array $get, array $post)
    {
        $record = $this->record($get);
        /* Only a payment validate() already recorded: anything else (still confirming) shows Blesta's
         * generic page, so a refresh can never record a pending transaction without an id. */
        if (!$record || $record->kind !== 'pay' || empty($record->tx_hash)
            || (isset($get['client_id']) && (int) $get['client_id'] !== (int) $record->client_id)) {
            return;
        }

        // A Tron payment (kept without 0x) also gets the reference_id validate() gave it; a Base one as before.
        $tron = P2fluxBridge::tronTx($record->tx_hash) === $record->tx_hash;

        return [
            'client_id' => (int) $record->client_id,
            'amount' => $record->amount,
            'currency' => 'USD',
            'invoices' => json_decode((string) $record->invoices, true) ?: null,
            'status' => 'approved',
            'transaction_id' => $record->tx_hash,
            'parent_transaction_id' => null,
        ] + ($tron ? ['reference_id' => 'tron:' . $record->reference] : []);
    }

    /**
     * A P2Flux refund is a transfer the merchant signs in their own wallet: Blesta cannot send it. For a USDT payment
     * made on Tron the error names the gateway's refund page (a link for an hour): there the merchant's Tron wallet
     * signs in TronLink, P2Flux prepares the refund, P2Flux's refund page sends it, and the transaction is marked
     * refunded in Blesta only once the Tron API confirms that refund (refundPage).
     */
    public function refund($reference_id, $transaction_id, $amount, $notes = null)
    {
        $tx = P2fluxBridge::tronTx($transaction_id);
        if (!str_starts_with((string) $reference_id, 'tron:') || $tx !== (string) $transaction_id) {
            // USDC on Base: the P2Flux refund page, as always.
            $this->Input->setErrors($this->getCommonError('unsupported'));

            return;
        }
        $reference = strtolower(substr((string) $reference_id, 5));
        $record = preg_match('/^0x[0-9a-f]{64}$/', $reference) === 1
            ? $this->Record->select()->from(self::TABLE)->where('reference', '=', $reference)
                ->where('company_id', '=', (int) Configure::get('Blesta.company_id'))->fetch()
            : null;
        // A Tron payment, or the Tron side of a both-networks payment (refunded by its refund reference). Subscription
        // charges: by hand (the Tron API has no refund for them).
        if (!$record || !self::refundable($record) || $record->tx_hash !== $tx) {
            $message = 'P2flux.!error.refund.tron_manual';
        } elseif (self::refundStage($record) === 'refunded') {
            $message = 'P2flux.!error.refund.done';
        } elseif (self::refundStage($record) === '' || P2fluxBridge::units(P2fluxBridge::decimal($amount)) !== P2fluxBridge::units($record->amount)) {
            // A different amount was paid, or a part is to be refunded: Blesta marks the whole transaction refunded.
            $message = 'P2flux.!error.refund.full_only';
        } else {
            // Paid, or a refund prepared and not confirmed yet: the page (it refuses a second prepare, takes a paste).
            $page = $this->browserUrl(['a' => 'refund', 't' => P2fluxBridge::sign($this->key(), [
                'rf' => $record->id, 'co' => (int) Configure::get('Blesta.company_id'), 'x' => time() + 3600,
            ])]);
            $this->Input->setErrors(['refund' => ['tron' => Language::_('P2flux.!error.refund.tron_page', true, $page)]]);

            return;
        }
        $this->Input->setErrors(['refund' => ['tron' => Language::_($message, true)]]);
    }

    /**
     * A one-time payment recorded as USDT on Tron: a Tron payment (refunded through the Tron API), or the Tron side of a
     * both-networks payment (through the Base API, by its refund reference `tron:<id>`).
     */
    private static function refundable($record): bool
    {
        return $record->kind === 'pay' && (P2fluxBridge::tronToken((string) $record->intent) || P2fluxBridge::dualToken((string) $record->intent))
            && !empty($record->tx_hash) && P2fluxBridge::tronTx($record->tx_hash) === $record->tx_hash;
    }

    /** How long a prepared refund holds the payment (P2Flux's refund token lives 15 minutes, plus settling). */
    private const REFUND_HOLD = 1200;

    /**
     * Where a recorded payment (or a duplicate payment) stands for a refund: 'paid' (a duplicate: `due`), 'refunding'
     * (prepared at `rf:<unix>`, not confirmed), 'refunded', or '' (paid a different amount: credit, refunded by hand;
     * a duplicate P2Flux has no refund reference for: `manual`).
     */
    private static function refundStage($record): string
    {
        $state = (string) ($record->state ?? '');

        return match (true) {
            $state === 'paid', $state === 'due' => 'paid',
            $state === 'refunded' => $state,
            str_starts_with($state, 'rf:') => 'refunding',
            default => '',
        };
    }

    /**
     * The refund page, opened from a signed link: for a payment recorded as USDT on Tron (`rf`, from Refund in Blesta,
     * an hour), or for one duplicate payment (`dp`, from the gateway log entry that reported it, 7 days). The page
     * itself (GET) and three calls from it (POST, the token in the body, same origin):
     *   sign     the merchant-token message for the wallet the money went to (TronLink, or a Base wallet with
     *            personal_sign, signs it in the admin's browser: it moves nothing). Every refund needs it, so a leaked
     *            link alone prepares nothing;
     *   prepare  the payment is reserved first (`rf:<unix>`, atomic), then (USDT) the signature -> a merchant token, used
     *            for this one prepare call and never kept -> P2Flux's refund page for the full amount. While a prepared
     *            refund may still be sent (20 minutes) no second one is prepared; P2Flux's own open refund
     *            (REFUND_IN_PROGRESS) is shown, never prepared around; a definite failure frees the payment at once;
     *   verify   a refund transaction (from P2Flux's page, or pasted) -> the API's verdict. REFUNDED marks the Blesta
     *            transaction refunded, once (a duplicate: recorded on the duplicate only, never in Blesta's books);
     *            CONFIRMING asks to wait; anything else records nothing.
     */
    private function refundPage(array $get, array $post)
    {
        $do = (string) ($post['do'] ?? '');
        $subject = $this->refundSubject(P2fluxBridge::open($this->key(), (string) ($do === '' ? ($get['t'] ?? '') : ($post['t'] ?? ''))));
        if (!$subject) {
            return $do === '' ? $this->page('P2flux.refund.expired') : $this->json(['error' => 'expired']);
        }
        ['record' => $record, 'tron' => $tron, 'wallet' => $wallet, 'units' => $units, 'original' => $original] = $subject;
        $env = (string) $record->env;
        if ($do === '') {
            $this->view = $this->makeView('refund', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
            Loader::loadHelpers($this, ['Html']);
            foreach (['token' => (string) $get['t'], 'amount' => $record->amount, 'tx' => $record->tx_hash, 'wallet' => $wallet,
                'refunded' => self::refundStage($record) === 'refunded', 'action' => $this->browserUrl(['a' => 'refund']),
                'origin' => P2fluxBridge::checkoutOrigin($env), 'test_mode' => $env === 'test',
                'duplicate' => $subject['dup'], 'coin' => $tron ? 'USDT' : 'USDC', 'network' => $tron ? 'tron' : 'base'] as $k => $v) {
                $this->view->set($k, $v);
            }

            return $this->output($this->view->fetch());
        }
        // Only this page's own scripts: a POST, from Blesta's own origin when the browser names one.
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $own = parse_url((string) Configure::get('Blesta.gw_callback_url'));
        if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST'
            || ($origin !== '' && $origin !== ($own['scheme'] ?? '') . '://' . ($own['host'] ?? '') . (isset($own['port']) ? ':' . $own['port'] : ''))) {
            return $this->json(['error' => 'forbidden']);
        }
        if ($tron ? !P2fluxBridge::validTronWallet($wallet) : !P2fluxBridge::validWallet($wallet)) {
            return $this->json(['error' => 'no_wallet']);
        }
        $claim = null;
        try {
            if ($do === 'sign') {
                $issued = time();

                return $this->json(['wallet' => $wallet, 'issued_at' => $issued, 'message' => $tron
                    ? P2FluxClient::tronMerchantTokenMessage(P2fluxBridge::tronChain($env), $wallet, $issued, P2fluxBridge::apiUrl($env))
                    : P2FluxClient::merchantTokenMessage(P2fluxBridge::baseChain($env), $wallet, $issued, P2fluxBridge::apiUrl($env))]);
            }
            if ($do === 'prepare') {
                if (self::refundStage($record) === 'refunded') {
                    return $this->json(['status' => 'refunded']);
                }
                $signature = (string) ($post['signature'] ?? '');
                $issued = (int) ($post['issued_at'] ?? 0);
                // Tron addresses are case-sensitive, Base ones are not (the page sends them lowercase).
                if ((string) ($post['wallet'] ?? '') !== $wallet || abs(time() - $issued) > 240 || preg_match('/^(0x)?[0-9a-fA-F]{130}$/D', $signature) !== 1) {
                    return $this->json(['error' => 'signature']);
                }
                // One open refund per payment (the SDK leaves this to us): reserved before any token is asked for.
                $since = (int) substr((string) $record->state, 3);
                if (self::refundStage($record) === 'refunding' && $since > time() - self::REFUND_HOLD) {
                    return $this->refundOpen($since);
                }
                $claim = 'rf:' . time();
                if ($this->Record->where('id', '=', $record->id)->where('state', '=', (string) $record->state)->update(self::TABLE, ['state' => $claim])->rowCount() === 0) {
                    return $this->refundOpen(time());
                }
                // P2Flux checks the signature: only the wallet the money went to gets a token.
                $token = $this->client($env)->createMerchantToken(['wallet' => $wallet, 'signature' => $signature, 'issued_at' => $issued]);
                if (!is_string($token['merchant_token'] ?? null) || $token['merchant_token'] === '') {
                    $this->release($record, $claim);

                    return $this->json(['error' => 'signature']);
                }
                // For this one call: never stored, never logged.
                $options = ['merchantToken' => $token['merchant_token']];
                unset($token);
                $prepared = $this->client($env, $options)->prepareRefund($original, $units);
                unset($options);

                return $this->json(['url' => P2fluxBridge::checkoutOrigin($env) . '/#/refund/' . rawurlencode((string) ($prepared['refund_token'] ?? ''))]);
            }
            if ($do === 'verify') {
                return $this->refundVerify($subject, (string) ($post['tx'] ?? ''));
            }
        } catch (P2FluxException $e) {
            $this->log($this->requestUri(), json_encode(['refund' => $do, 'status' => $e->status, 'reason' => $e->raw['reason'] ?? null]), 'output', false);
            if ($do === 'verify') {
                // Unreachable: ask again. Refused (another transfer, another amount, recorded elsewhere): nothing recorded.
                return $this->json($e->action === 'RETRY_LATER' || $e->action === 'WAIT' ? ['status' => 'confirming'] : ['status' => 'mismatch', 'code' => $e->status]);
            }
            if ($claim !== null) {
                // Nothing was prepared (P2Flux answers a refund token or nothing): the payment is free again.
                $this->release($record, $claim);
            }
            $open = P2FluxClient::refundInProgress($e);
            if ($open !== null) {
                // P2Flux holds another open refund of this payment: shown, never prepared around, never retried.
                return $this->json(['status' => 'open', 'message' => $this->inProgress($open, $tron ? 'USDT' : 'USDC')]);
            }

            if ($e->status === 'INVALID_REQUEST' && isset($original['refund_reference'])) {
                // A P2Flux API from before refund references: retrying never helps; refund by hand, as before.
                return $this->json(['error' => 'by_hand', 'code' => $e->status]);
            }

            return $this->json(['error' => ($e->raw['reason'] ?? '') === 'MERCHANT_TOKEN_REQUIRED' || $e->status === 'EXCHANGE_NOT_SELLER' ? 'signature' : 'api', 'code' => $e->status]);
        }

        return $this->json(['error' => 'unknown']);
    }

    /**
     * What a refund link refunds, or null (expired, another company, not refundable): `record` (its row), `dup`, `tron`
     * (the money is USDT on Tron: the merchant's Tron wallet signs), `wallet` (the merchant's wallet it went to),
     * `units` (the full amount received) and `original` (how P2Flux names the payment).
     */
    private function refundSubject(?array $data): ?array
    {
        if (!$data || (int) ($data['co'] ?? 0) !== (int) Configure::get('Blesta.company_id') || (int) ($data['x'] ?? 0) <= time()) {
            return null;
        }
        $dup = isset($data['dp']);
        $record = $this->record(['k' => (string) ($dup ? $data['dp'] : ($data['rf'] ?? ''))]);
        if (!$record || ($dup ? $record->kind !== 'dup' : !self::refundable($record)) || self::refundStage($record) === '') {
            return null;
        }
        $tron = P2fluxBridge::tronTx($record->tx_hash) === $record->tx_hash;
        $units = P2fluxBridge::units($record->amount);
        if ($units === null) {
            return null;
        }
        $intent = (string) $record->intent;
        // The wallet the money went to (from its intent), even if the settings name another one since.
        $wallet = $tron ? P2fluxBridge::intentRecipient($intent) ?? (string) ($this->meta['tron_recipient'] ?? '')
            : strtolower((string) (P2fluxBridge::payload($intent)['recipient'] ?? $this->meta['recipient'] ?? ''));

        return ['record' => $record, 'dup' => $dup, 'tron' => $tron, 'wallet' => $wallet, 'units' => (string) $units,
            // A Tron payment by its transaction on the Tron API; a both-networks payment's money by its refund reference.
            'original' => P2fluxBridge::tronToken($intent)
                ? ['intent' => $intent, 'tx_id' => (string) $record->tx_hash]
                : ['intent' => $intent, 'refund_reference' => ($tron ? 'tron:' : 'base:') . $record->tx_hash]];
    }

    /** P2Flux's open refund of this payment (REFUND_IN_PROGRESS), in words: its amount, whether a page sends it, until when. */
    private function inProgress(array $open, string $coin): string
    {
        $units = (int) ($open['refund_amount_units'] ?? 0);
        $parts = array_filter([
            $open['reserved'] ? Language::_('P2flux.refund.in_progress_reserved', true) : null,
            isset($open['expires_at']) ? Language::_('P2flux.refund.in_progress_until', true, gmdate('Y-m-d H:i', $open['expires_at']) . ' UTC') : null,
            isset($open['refund_tx_id']) ? Language::_('P2flux.refund.in_progress_tx', true, (string) $open['refund_tx_id']) : null,
        ]);

        return Language::_('P2flux.refund.in_progress', true, $units > 0 ? P2fluxBridge::fromUnits($units) : '?', $coin, implode('; ', $parts));
    }

    /** A refund was prepared at $since and may still be sent: no second one until it is confirmed or the hold ends. */
    private function refundOpen(int $since)
    {
        return $this->json(['status' => 'open', 'message' => Language::_('P2flux.refund.open_already', true,
            gmdate('H:i', $since) . ' UTC', gmdate('H:i', $since + self::REFUND_HOLD) . ' UTC')]);
    }

    /** Undo this request's refund reservation (only its own: a later one is left alone). */
    private function release($record, string $claim): void
    {
        $this->Record->where('id', '=', $record->id)->where('state', '=', $claim)->update(self::TABLE, ['state' => (string) ($record->state ?? 'paid')]);
    }

    /**
     * A refund transaction for this payment: recorded only once the API says REFUNDED, and once. A payment: Blesta marks
     * its transaction refunded. A duplicate: marked on the duplicate and in the gateway log, nothing in Blesta's books.
     */
    private function refundVerify(array $subject, string $tx)
    {
        ['record' => $record, 'units' => $units, 'original' => $original, 'dup' => $dup] = $subject;
        $tx = (string) P2fluxBridge::tronTx($tx);
        if (self::refundStage($record) === 'refunded') {
            if ($dup) {
                return $this->json(['status' => 'refunded']);
            }
            /* Marked here before Blesta edited its transaction: if that edit did not happen, hand it over again (Blesta
             * finds the transaction by its id: an edit, never a second one). No API call either way. */
            Loader::loadModels($this, ['Transactions']);
            $transaction = $this->Transactions->getByTransactionId((string) $record->tx_hash, (int) $record->client_id);

            return $transaction && ($transaction->status ?? '') !== 'refunded' ? self::refundedResult($record) : $this->json(['status' => 'refunded']);
        }
        if ($tx === '') {
            return $this->json(['error' => 'tx']);
        }
        $verdict = $this->client((string) $record->env)->verifyRefund($original, $units, $tx);
        if (($verdict['code'] ?? $verdict['error'] ?? '') === 'REFUND_CONFIRMING') {
            return $this->json(['status' => 'confirming']);
        }
        if (($verdict['status'] ?? '') !== 'REFUNDED') {
            $this->log($this->requestUri(), json_encode(['refund_not_matched' => $tx, 'payment' => $record->tx_hash, 'code' => $verdict['code'] ?? $verdict['error'] ?? $verdict['status'] ?? null]), 'output', false);

            return $this->json(['status' => 'mismatch', 'code' => (string) ($verdict['code'] ?? $verdict['error'] ?? $verdict['status'] ?? '')]);
        }
        // Once: a second verify of the same refund (two tabs, a reload) finds the record refunded and records nothing.
        if ($this->Record->where('id', '=', $record->id)->where('state', '=', (string) $record->state)->update(self::TABLE, ['state' => 'refunded'])->rowCount() === 0) {
            return $this->json(['status' => 'refunded']);
        }
        $this->log($this->requestUri(), json_encode(['refunded' => $record->tx_hash, 'refund_tx' => $tx, 'amount' => $record->amount]
            + ($dup ? ['duplicate_of_payment' => $record->link_id, 'refund_reference' => $original['refund_reference'] ?? null] : [])), 'output', true);

        // A duplicate was never a Blesta payment: nothing for Blesta to record.
        return $dup ? $this->json(['status' => 'refunded']) : self::refundedResult($record);
    }

    /** Blesta finds the payment's transaction by its id and marks it refunded. (The page asks again and hears "refunded".) */
    private static function refundedResult($record): array
    {
        return [
            'client_id' => (int) $record->client_id,
            'amount' => $record->amount,
            'currency' => 'USD',
            'invoices' => null,
            'status' => 'refunded',
            'reference_id' => 'tron:' . $record->reference,
            'transaction_id' => $record->tx_hash,
            'parent_transaction_id' => null,
        ];
    }

    public function void($reference_id, $transaction_id, $notes = null)
    {
        $this->Input->setErrors($this->getCommonError('unsupported'));
    }

    // --- flows ----------------------------------------------------------------------------------

    /**
     * The pay page asks (every few seconds while a Tron checkout is open) whether the payment of its offer is
     * recorded: `{"done": true}` once it is (a subscription: its first charge). Only the signed offer from that page
     * can ask, for a day after the page (L3), and the answer is a yes or no. A payment that can be paid in USDT and is
     * not recorded yet is also asked of the API (at most every 30 s per payment): a lost webhook still records it,
     * through paid(). Then Blesta records it from this request, and the page's next ask hears "done".
     */
    private function state(string $kind, string $token)
    {
        $data = P2fluxBridge::open($this->key(), $token);
        $row = null;
        if ($data && ($kind === 'pay' || $kind === 'subscribe') && (int) ($data['co'] ?? 0) === (int) Configure::get('Blesta.company_id')
            && (int) ($data['x'] ?? 0) > time() - 3600) {
            $row = $this->Record->select()->from(self::TABLE)->where('token_hash', '=', hash('sha256', $kind . '|' . P2fluxBridge::offer($data)))
                ->order(['created' => 'DESC'])->fetch();
        }
        if ($row && $kind === 'pay' && empty($row->tx_hash) && self::recoverable($row)) {
            $recorded = $this->recover($row, 30);
            if ($recorded) {
                return $recorded;
            }
        }
        // Only a page's own, current token runs the pass: never anyone's guess.
        if ($row && empty($row->tx_hash)) {
            $other = $this->recoverPending();
            if ($other) {
                return $other;
            }
        }
        $this->json(['done' => $row && !empty($row->tx_hash)]);
    }

    /** File prefix (system temp dir) of the "recovery pass ran" memo, per company. */
    public const RECOVER_MEMO = 'p2flux-blesta-recover-';

    /** An unpaid payment the API can be asked about: a Tron payment, or a Base payment that also takes USDT. */
    private static function recoverable($row): bool
    {
        return P2fluxBridge::tronToken((string) $row->intent) || P2fluxBridge::dualToken((string) $row->intent);
    }

    /**
     * The recovery pass: unpaid payments that take USDT (Tron, or both networks) of the last two days whose webhook
     * may have been lost (Blesta down longer than the retry window, a payment created without a webhook). Runs on
     * the gateway's own traffic (a webhook, a pay page asking) at most once a minute, asks the API about at most three
     * payments, each less often the older it is, and records the first one found paid (Blesta records one payment
     * per request; the next pass takes the next).
     */
    private function recoverPending()
    {
        $company = (int) Configure::get('Blesta.company_id');
        $memo = sys_get_temp_dir() . '/' . self::RECOVER_MEMO . md5((string) Configure::get('Blesta.system_key') . '|' . $company);
        $at = @filemtime($memo);
        // Without the memo the pass has no once-a-minute limit: then it does not run.
        if (($at !== false && $at > time() - 60) || !@touch($memo)) {
            return null;
        }
        $rows = $this->Record->select()->from(self::TABLE)->where('kind', '=', 'pay')->where('tx_hash', '=', null)
            ->where('company_id', '=', $company)->where('expires', '>', time() - 2 * 86400)->fetchAll();
        $asked = 0;
        foreach ($rows as $row) {
            if (!self::recoverable($row) || $asked >= 3) {
                continue;
            }
            // Every 10 minutes at first, then a quarter of the payment's age: a few asks per abandoned payment.
            $every = max(600, intdiv(time() - (int) $row->created, 4));
            if (self::askedAt($row) > time() - $every) {
                continue;
            }
            $asked++;
            $recorded = $this->recover($row, $every);
            if ($recorded) {
                return $recorded;
            }
        }

        return null;
    }

    /** An unpaid payment's `state`: `ask:<unix>` (last asked), then the initial of the notice already logged, if any. */
    private static function askedAt($row): int
    {
        return preg_match('/^ask:(\d+)/', (string) ($row->state ?? ''), $m) === 1 ? (int) $m[1] : 0;
    }

    private static function noticed($row): string
    {
        return preg_match('/^ask:\d+([lup])$/', (string) ($row->state ?? ''), $m) === 1 ? $m[1] : '';
    }

    /**
     * Ask the API whether this unpaid payment was paid, at most once per $every seconds (claimed in the record, so
     * parallel asks make one call). Found and valid: recorded through paid(), exactly as the webhook would. A Tron
     * payment late, underpaid (only once its window closed) or possible: logged once for the merchant, nothing recorded.
     */
    private function recover($row, int $every)
    {
        if (self::askedAt($row) > time() - $every) {
            return null;
        }
        $claim = 'ask:' . time() . self::noticed($row);
        if ($this->Record->where('id', '=', $row->id)->where('tx_hash', '=', null)->where('state', '=', $row->state ?? null)
            ->update(self::TABLE, ['state' => $claim])->rowCount() === 0) {
            return null;
        }
        try {
            // A Tron intent: the Tron API's search. Both networks: the Base API's, which also looks at the Tron side.
            $verdict = $this->client((string) $row->env)->recoverPayment((string) $row->intent);
        } catch (P2FluxException $e) {
            $this->log($this->requestUri(), json_encode(['recover' => $row->reference, 'status' => $e->status]), 'output', false);

            return null;
        }
        if (($verdict['found'] ?? false) === true && ($verdict['valid'] ?? false) === true
            && strtolower((string) ($verdict['reference'] ?? '')) === strtolower((string) $row->reference)) {
            $this->log($this->requestUri(), json_encode(['recovered' => $row->reference, 'tx' => $verdict['tx_id'] ?? $verdict['tx_hash'] ?? null]), 'output', true);
            $this->noteExtra($row, $verdict);
            $this->duplicates($row, $verdict);

            return $this->paid($row, (string) ($verdict['tx_id'] ?? $verdict['tx_hash'] ?? ''), (string) ($verdict['amount'] ?? ''), self::onTron($verdict));
        }
        $status = (string) ($verdict['order_status'] ?? '');
        // Underpaid inside the payment window (as P2Flux keeps it: a part payment extends it): the rest may still come.
        if (P2fluxBridge::tronToken((string) $row->intent) && in_array($status, ['late', 'underpaid', 'possible'], true)
            && ($status !== 'underpaid' || $this->window($row, $verdict) < time()) && self::noticed($row) !== $status[0]
            && $this->Record->where('id', '=', $row->id)->where('state', '=', $claim)
                ->update(self::TABLE, ['state' => 'ask:' . self::askedAt((object) ['state' => $claim]) . $status[0]])->rowCount() > 0) {
            $this->notice($row, 'payment.' . $status);
        }

        return null;
    }

    /**
     * USDT that reached the merchant's Tron wallet for this payment but did not pay the invoice (late, underpaid, a
     * possible payment), or more than the invoice (overpaid): one failed entry in the gateway log (Blesta: Logs,
     * Gateway), with what to do. Only numbers the API gave: the overpayment, from its paid and amount.
     */
    private function notice($record, string $type, ?int $extraUnits = null): void
    {
        $this->log($this->requestUri(), json_encode(array_filter([
            'notice' => $type,
            'reference' => $record->reference,
            'invoices' => json_decode((string) $record->invoices, true),
            'extra_units' => $extraUnits,
            'action' => $type === 'payment.overpaid'
                ? 'the invoice is paid; the extra USDT was not credited: refund it from your Tron wallet, or add it as credit by hand'
                : 'USDT arrived for this payment but did not pay the invoice: see the payment in P2Flux for the amounts, then accept it there and record it by hand, or refund it from your Tron wallet',
        ], static fn ($v) => $v !== null)), 'output', false);
    }

    /** The Tron payment events that pay no invoice by themselves (late, underpaid, possible, overpaid). */
    private static function isNotice(string $type): bool
    {
        return in_array($type, ['payment.late', 'payment.underpaid', 'payment.possible', 'payment.overpaid'], true);
    }

    /**
     * A Tron payment event that pays no invoice by itself. Only with a valid P2Flux signature (anything else: 401,
     * no API call, nothing logged), then confirmed with the Tron API; the log carries only the API's numbers. An
     * overpayment the API confirms also records the payment if the payment.paid event has not (paid() claims once).
     */
    private function confirmNotice($record, string $type, string $body)
    {
        $signature = (string) ($_SERVER['HTTP_P2FLUX_SIGNATURE'] ?? '');
        if (!P2fluxBridge::tronToken((string) $record->intent)) {
            return null;
        }
        $client = $this->client((string) $record->env);
        try {
            if ($signature === '' || !function_exists('sodium_crypto_sign_verify_detached')) {
                throw new P2FluxException('WEBHOOK_SIGNATURE_INVALID', 'INVALID_REQUEST');
            }
            // An old but genuine event is fine: what is logged comes from the API now, not from the event.
            $client->verifyWebhook($body, $signature, ['tolerance_sec' => 7 * 86400]);
        } catch (P2FluxException $e) {
            if ($e->action !== 'INVALID_REQUEST') {
                throw $e; // the signing keys could not be read: 503, the event comes again
            }
            http_response_code(401);

            return null;
        }
        // Unreachable or still confirming: a P2FluxException, answered 503 so the event comes again.
        $verdict = $client->recoverPayment((string) $record->intent);
        $valid = ($verdict['valid'] ?? false) === true && strtolower((string) ($verdict['reference'] ?? '')) === strtolower((string) $record->reference);
        $extra = self::extraUnits($verdict);
        $status = (string) ($verdict['order_status'] ?? '');
        if (!$valid && $type === 'payment.underpaid' && $status === 'underpaid' && $this->window($record, $verdict) >= time()) {
            return null; // inside the payment window the rest may still come: nothing to tell yet
        }
        $confirmed = $valid ? $type === 'payment.overpaid' && $extra > 0 : 'payment.' . $status === $type;
        if (!$confirmed) {
            $this->log($this->requestUri(), json_encode(['notice' => $type, 'confirmed' => false, 'api' => $valid ? 'paid' : ($status ?: null)]), 'output', false);

            return null;
        }
        $this->notice($record, $type, $valid ? $extra : null);

        return $valid && empty($record->tx_hash)
            ? $this->paid($record, (string) ($verdict['tx_id'] ?? $verdict['tx_hash'] ?? ''), (string) ($verdict['amount'] ?? ''), true)
            : null;
    }

    /** More than was asked, in units, from the API's own verdict (paid, or received, minus amount); 0 when not more. */
    private static function extraUnits(array $verdict): int
    {
        $paid = P2fluxBridge::units((string) ($verdict['paid'] ?? $verdict['received'] ?? ''));
        $amount = P2fluxBridge::units((string) ($verdict['amount'] ?? ''));

        return $paid !== null && $amount !== null && $paid > $amount ? $paid - $amount : 0;
    }

    /** A verdict that paid more than was asked: logged as an overpayment (never credited). */
    private function noteExtra($record, array $verdict): void
    {
        $extra = self::extraUnits($verdict);
        if ($extra > 0) {
            $this->notice($record, 'payment.overpaid', $extra);
        }
    }

    /**
     * The payment's window as the Tron API keeps it (G: `window` open or closed, with its real `expires_at`, extended
     * after a part payment): stored when later than the record's, never shortened; `not_started` changes nothing.
     */
    private function window($row, array $verdict): int
    {
        $expires = (int) $row->expires;
        $real = $verdict['expires_at'] ?? null;
        if (in_array($verdict['window'] ?? null, ['open', 'closed'], true) && is_int($real) && $real > $expires) {
            $this->Record->where('id', '=', $row->id)->update(self::TABLE, ['expires' => $real]);
            $expires = $real;
        }

        return $expires;
    }

    /** One received transaction's refund reference, as P2Flux names it: `base:0x<64 hex>` or `tron:<64 hex>`. */
    private const REFUND_REFERENCE = '/^(base:0x|tron:)[0-9a-f]{64}$/D';

    /** How long the refund link in a duplicate's log entry works. A leaked link moves nothing (the wallet that received
     * the payment signs before anything is prepared, and P2Flux fixes where the refund goes); kept short all the same. */
    private const DUPLICATE_LINK_DAYS = 7;

    /**
     * The other payments of a both-networks payment that P2Flux lists beside its one payment (`duplicates`: the
     * client paid twice, once per network, or twice on one): money to refund, never a sale. Each is kept once, on its
     * own refund reference, as a `dup` record (`link_id` = the paid record, `tx_hash` = its transaction: 0x on Base,
     * bare on Tron, `amount` = what arrived, `state` due / rf:<unix> / refunded, or manual without a refund reference or a known amount)
     * and reported once in the gateway log as "Duplicate payment received - refund due", with its refund page. The
     * invoice, its transaction and Blesta's totals never change. $answer: the API's verify/recover answer (its own
     * payment is never its duplicate), or ['duplicates' => [one]] from a payment.duplicate event.
     */
    private function duplicates($record, array $answer): void
    {
        if (!P2fluxBridge::dualToken((string) $record->intent) || !is_array($answer['duplicates'] ?? null)) {
            return;
        }
        $own = array_filter([P2fluxBridge::tronTx($answer['tx_id'] ?? $answer['tx_hash'] ?? ''), P2fluxBridge::tronTx((string) ($record->tx_hash ?? ''))]);
        foreach ($answer['duplicates'] as $duplicate) {
            $bare = is_array($duplicate) ? P2fluxBridge::tronTx($duplicate['tx_id'] ?? $duplicate['tx_hash'] ?? '') : null;
            $units = $bare === null ? null : (is_string($duplicate['amount_units'] ?? null) && ctype_digit($duplicate['amount_units'])
                ? (int) $duplicate['amount_units'] : P2fluxBridge::units((string) ($duplicate['amount'] ?? '')));
            if ($bare === null || in_array($bare, $own, true)) {
                continue;
            }
            // An amount P2Flux did not say: still a refund due, kept for a person (no refund page without an amount).
            $units = $units ?: 0;
            $reference = strtolower((string) ($duplicate['refund_reference'] ?? ''));
            $reference = preg_match(self::REFUND_REFERENCE, $reference) === 1 && str_ends_with($reference, $bare) ? $reference : '';
            $network = $reference !== '' ? strstr($reference, ':', true) : (($duplicate['network'] ?? '') === 'tron' ? 'tron' : 'base');
            $key = $reference !== '' ? $reference : 'manual:' . $network . ':' . $bare;
            $id = substr(hash('sha256', (int) $record->company_id . '|dup|' . $key), 0, 32);
            if ($this->Record->select()->from(self::TABLE)->where('id', '=', $id)->fetch()) {
                continue; // reported already
            }
            $amount = P2fluxBridge::fromUnits($units);
            try {
                $this->Record->insert(self::TABLE, [
                    'id' => $id, 'company_id' => (int) $record->company_id, 'kind' => 'dup', 'token_hash' => hash('sha256', 'dup|' . $key),
                    'client_id' => (int) $record->client_id, 'invoices' => $record->invoices, 'amount' => $amount, 'env' => $record->env,
                    'intent' => $record->intent, 'link_id' => $record->id, 'tx_hash' => $network === 'tron' ? $bare : '0x' . $bare,
                    'state' => $reference !== '' && $units > 0 ? 'due' : 'manual', 'created' => time(), 'expires' => 0,
                ]);
            } catch (PDOException $e) {
                continue; // a parallel request reported it (the primary key is the reference)
            }
            $page = $reference === '' || $units < 1 ? null : $this->browserUrl(['a' => 'refund', 't' => P2fluxBridge::sign($this->key(), [
                'dp' => $id, 'co' => (int) $record->company_id, 'x' => time() + self::DUPLICATE_LINK_DAYS * 86400,
            ])]);
            $this->log($this->requestUri(), json_encode(array_filter([
                'duplicate_payment' => 'Duplicate payment received - refund due',
                'client_id' => (int) $record->client_id,
                'invoices' => json_decode((string) $record->invoices, true),
                'network' => $network,
                'tx' => $network === 'tron' ? $bare : '0x' . $bare,
                'amount' => $units > 0 ? $amount . ' ' . ($network === 'tron' && empty($duplicate['coin_change']) ? 'USDT' : 'USDC') : 'unknown',
                'refund_reference' => $reference ?: null,
                'refund_page' => $page,
                'action' => $page !== null
                    ? 'the invoice is paid once by its first payment; never deliver for this one. Refund it from the refund page (link valid ' . self::DUPLICATE_LINK_DAYS . ' days) or from your wallet'
                    : ($units < 1
                        ? 'refund due - amount unknown: the invoice is paid once by its first payment; look the transaction up on the explorer and refund it by hand from your wallet'
                        : 'the invoice is paid once by its first payment; P2Flux has no refund reference for this one (a coin change): refund it by hand from your wallet'),
            ], static fn ($v) => $v !== null && $v !== '')), 'output', false);
        }
    }

    /** The buyer clicked: create (or reuse) the P2Flux payment or subscription link and open the checkout. */
    private function start(string $action, string $token)
    {
        $data = P2fluxBridge::open($this->key(), $token);
        $networks = P2fluxBridge::networks($this->meta ?? []);
        $current = (int) ($data['co'] ?? 0) === (int) Configure::get('Blesta.company_id')
            && ($data['e'] ?? '') === $this->env()
            && ($data['r'] ?? '') === (in_array('base', $networks, true) ? strtolower((string) $this->meta['recipient']) : '')
            // A Tron offer: Tron still on, with the same wallet (exact case: base58).
            && (!isset($data['tr']) || (in_array('tron', $networks, true) && $data['tr'] === (string) $this->meta['tron_recipient']))
            && (($data['r'] ?? '') !== '' || isset($data['tr']))
            && (($data['n'] ?? 'base') === 'base' || (in_array($data['n'] ?? '', ['tron', 'both'], true) && isset($data['tr'])))
            // A both-networks subscription offer needs both wallets still on.
            && (($data['n'] ?? '') !== 'both' || ($data['r'] ?? '') !== '')
            && (int) ($data['x'] ?? 0) > time()
            && ($action === 'pay' || !empty($data['p']));
        if (!$data || !$current) {
            // Out of date (an old page, or the settings changed): the client reloads the invoice and pays from there.
            return $this->page('P2flux.!error.start.stale');
        }
        $hash = hash('sha256', $action . '|' . P2fluxBridge::offer($data));
        $existing = $this->Record->select()->from(self::TABLE)->where('token_hash', '=', $hash)
            ->order(['created' => 'DESC'])->fetch();
        if ($action === 'pay' && $existing && ($existing->state ?? '') === 'paid') {
            return $this->page('P2flux.paid_already');
        }
        $client = $this->client($data['e']);

        try {
            if ($action === 'pay') {
                // An unpaid intent lives an hour: reuse it while a minute is left, so a second click is the same payment.
                $record = $existing && empty($existing->tx_hash) && (int) ($existing->expires ?? 0) > time() + 60 ? $existing : null;
                if (!$record) {
                    $id = P2fluxBridge::newId();
                    $created = $this->createPayment($client, $data, $id);
                    if (empty($created['notify_url']) && ($data['r'] ?? '') === '') {
                        /* USDT on Tron only, and P2Flux could not watch it (its watch capacity, or this server's daily
                         * webhook budget): the Tron checkout reports nothing back, so it is not opened. */
                        $this->log($this->requestUri(), json_encode(['warning' => 'no webhook for this Tron payment: checkout not opened, client asked to try later']), 'output', false);

                        return $this->page('P2flux.!error.start.unavailable');
                    }
                    if (empty($created['notify_url'])) {
                        // P2Flux created the payment without a webhook (its watch capacity was full): it is then
                        // recorded only when the client's browser returns. Visible in the gateway log.
                        $this->log($this->requestUri(), json_encode(['warning' => 'no webhook for this payment']), 'output', false);
                    }
                    $record = $this->newRecord($id, 'pay', $hash, $data, [
                        'intent' => $created['intent'], 'reference' => strtolower($created['reference']), 'expires' => (int) $created['expires_at'],
                    ]);
                }
                $this->redirect($client->checkoutLink('pay', $record->intent));
            }

            // One subscription link per offer until someone subscribes through it: a client who signs up again
            // later (after stopping) gets a new link of their own, so the new signup is never taken for a stranger.
            $record = $existing && !empty($existing->link) && empty($existing->subscription_id) && ($existing->state ?? '') !== 'void'
                && (int) ($existing->expires ?? 0) > time() + 60 ? $existing : null;
            // Never two automatic payments for one service (a page opened before the first signup, another tab, the other
            // network): an active one, or another signup still waiting for its wallet, refuses a new one here.
            $services = $this->serviceIds($data['i']);
            if ($this->covering((int) $data['c'], $services) !== []) {
                return $this->page('P2flux.subscribed_already');
            }
            if (array_filter($this->pendingSignups((int) $data['c'], $services, $record->id ?? ''), static fn ($r) => $r->token_hash !== $hash) !== []) {
                return $this->page('P2flux.signup_pending_page');
            }
            if (!$record) {
                $id = P2fluxBridge::newId();
                // A Tron subscription is a Tron link (its own network; renewals collected by P2Flux on Tron).
                $terms = array_filter([
                    'kind' => 'subscription',
                    'recipient' => ($data['n'] ?? '') === 'tron' ? $data['tr'] : $this->meta['recipient'],
                    'amount' => $data['a'],
                    'period' => (int) $data['p'],
                    'label' => P2fluxBridge::label($data['d']),
                    'notify_url' => $this->callbackUrl(['a' => 'hook', 'k' => $id]),
                ], static fn ($v) => $v !== null);
                $link = ($data['n'] ?? '') === 'both' ? $this->dualLink($client, $terms, $data['tr']) : $client->createPaymentLink($terms);
                $linkId = strtolower((string) ($link['id'] ?? ''));
                if (preg_match('/^0x[0-9a-f]{32}$/', $linkId) !== 1 || empty($link['link']) || empty($link['manage'])) {
                    throw new UnexpectedValueException('malformed link answer');
                }
                $record = $this->newRecord($id, 'subscribe', $hash, $data, [
                    'link' => $link['link'], 'manage' => $link['manage'], 'link_id' => $linkId,
                    'service_ids' => json_encode($services), 'expires' => (int) $link['expires_at'],
                ]);
            } elseif ((int) $record->created <= time() - self::SIGNUP_PENDING) {
                // The same offer's link opened again later: a signup waiting for its wallet from now on, as a new one.
                $this->Record->where('id', '=', $record->id)->update(self::TABLE, ['created' => time()]);
                $record->created = time();
            }
            /* Two clicks at the same moment (two tabs, both networks) both got past the check above: a signup that finds
             * another one as recent as itself or older is void (its link is not opened here, and never offered again).
             * At worst both step back and the client clicks again; never two. */
            foreach ($this->pendingSignups((int) $data['c'], $services, (string) $record->id) as $rival) {
                if ((int) $rival->created <= (int) $record->created) {
                    $this->Record->where('id', '=', $record->id)->update(self::TABLE, ['state' => 'void']);

                    return $this->page('P2flux.signup_pending_page');
                }
            }
            // The tag ties the signup of this link to this record.
            $this->redirect($client->checkoutLink('link', $record->link) . '~0x' . $record->id);
        } catch (InvalidArgumentException | UnexpectedValueException | TypeError | PDOException $e) {
            $this->log($this->requestUri(), json_encode(['error' => get_class($e)]), 'output', false);

            return $this->page('P2flux.!error.start.unavailable');
        } catch (P2FluxException $e) {
            $this->log($this->requestUri(), json_encode(['status' => $e->status, 'action' => $e->action, 'detail' => $e->raw['detail'] ?? null]), 'output', false);

            return $this->page($e->status === 'RECIPIENT_SANCTIONED' || $e->action === 'INVALID_REQUEST'
                ? 'P2flux.!error.start.config' : 'P2flux.!error.start.unavailable');
        }
    }

    /**
     * Both networks (P2F-DUAL-SUB-001): one Base link with the Tron wallet, for this record's client alone (`single`: one
     * subscriber in total, the network and the wallet locked before the client signs - never two automatic payments). An
     * API without dual subscriptions refuses it: then a Base link, as before (the client pays with USDC), and the log says so.
     */
    private function dualLink(P2FluxClient $client, array $terms, string $tronWallet): array
    {
        try {
            return $client->createPaymentLink($terms + ['tron_recipient' => $tronWallet, 'single' => true]);
        } catch (P2FluxException $e) {
            if ($e->status !== 'INVALID_REQUEST' || !in_array($e->raw['reason'] ?? null, [null, 'DUAL_SUBSCRIPTIONS_OFF'], true)) {
                throw $e;
            }
            $this->log($this->requestUri(), json_encode(['warning' => 'this P2Flux API has no subscriptions that take both coins: a USDC (Base) subscription link instead']), 'output', false);

            return $client->createPaymentLink($terms);
        }
    }

    private function createPayment(P2FluxClient $client, array $data, string $recordId): array
    {
        // Tron only: a Tron payment (the Tron API has merchant_ref). Both: one Base payment that also takes USDT.
        $tronOnly = ($data['r'] ?? '') === '';
        $terms = [
            'recipient' => $tronOnly ? $data['tr'] : $this->meta['recipient'],
            'amount' => $data['a'],
            'notify_url' => $this->callbackUrl(['a' => 'hook', 'k' => $recordId]),
        ] + array_filter(['merchant_ref' => !$tronOnly && self::noMerchantRef($data['e']) ? null : P2fluxBridge::merchantRef($this->invoiceCodes($data['i'] ?? []))], 'is_string')
            // Both networks: P2Flux also tells this webhook of a second payment (payment.duplicate), to refund it.
            + (!$tronOnly && isset($data['tr']) ? ['tron_recipient' => $data['tr'], 'notify_duplicates' => true] : []);
        if ($tronOnly) {
            return $client->createPayment($terms);
        }
        if (($this->meta['gas_mode'] ?? 'false') === 'true') {
            try {
                return $this->create($client, $terms + ['gas_payment_mode' => 'payment_token']);
            } catch (P2FluxException $e) {
                // Too small for the fixed network fee, or not offered here: an ordinary payment still works.
                if (!str_starts_with($e->status, 'PAYMENT_TOKEN_GAS') && $e->status !== 'AMOUNT_OUT_OF_BOUNDS') {
                    throw $e;
                }
            }
        }

        return $this->create($client, $terms);
    }

    /**
     * An API older than merchant_ref refuses the unknown field as INVALID_REQUEST without naming it, and
     * has no flag that says it is supported: then the same payment is asked for once more without it. A
     * refusal creates nothing, and a request wrong for another reason is refused again. When the resend
     * goes through, that environment is remembered for an hour (noMerchantRef) and merchant_ref left out.
     */
    private function create(P2FluxClient $client, array $terms): array
    {
        try {
            return $client->createPayment($terms);
        } catch (P2FluxException $e) {
            if (isset($terms['notify_duplicates']) && $e->status === 'INVALID_REQUEST') {
                // An API from before duplicate events refuses the opt-in: the payment still goes through, without it.
                unset($terms['notify_duplicates']);

                return $this->create($client, $terms);
            }
            if (!isset($terms['merchant_ref']) || $e->status !== 'INVALID_REQUEST') {
                throw $e;
            }
            unset($terms['merchant_ref']);
            $created = $client->createPayment($terms);
            self::noMerchantRef($this->env(), true);

            return $created;
        }
    }

    /** File prefix (in the system temp dir) of the "this API has no merchant_ref" memo, per environment. */
    public const NO_MERCHANT_REF_MEMO = 'p2flux-blesta-no-merchant-ref-';

    /** @var array<string, int> environment => until (unix seconds), this process's copy of the memo. */
    private static array $noMerchantRefUntil = [];

    /** Whether the environment's API was found without merchant_ref within the hour; $remember records that now. */
    private static function noMerchantRef(string $env, bool $remember = false): bool
    {
        $file = sys_get_temp_dir() . '/' . self::NO_MERCHANT_REF_MEMO . md5(P2fluxBridge::apiUrl($env));
        if ($remember) {
            self::$noMerchantRefUntil[$env] = time() + 3600;
            @touch($file);

            return true;
        }
        if (!isset(self::$noMerchantRefUntil[$env])) {
            $at = @filemtime($file);
            self::$noMerchantRefUntil[$env] = $at === false ? 0 : $at + 3600;
        }

        return self::$noMerchantRefUntil[$env] > time();
    }

    /** The invoices with Blesta's id_code (the number bookkeepers see) as 'code', when it has one. */
    private function invoiceCodes(array $invoices): array
    {
        Loader::loadModels($this, ['Invoices']);
        foreach ($invoices as &$invoice) {
            $code = $this->Invoices->get((int) $invoice['id'])->id_code ?? null;
            if (is_string($code) && $code !== '') {
                $invoice['code'] = $code;
            }
        }

        return $invoices;
    }

    /** The buyer's browser reports a transaction: ask the API whether it pays this record's intent. */
    private function confirmReturn($record, string $tx)
    {
        if (preg_match('/^0x[0-9a-fA-F]{64}$/', $tx) !== 1 || empty($record->intent)) {
            $this->Input->setErrors($this->getCommonError('invalid'));

            return;
        }
        $verdict = $this->client($record->env)->verifyPayment($record->intent, $tx);
        $this->log($this->requestUri(), json_encode($verdict), 'output', ($verdict['valid'] ?? false) === true);
        if (($verdict['valid'] ?? false) !== true) {
            // Not final yet (confirming, RPC trouble): nothing recorded now, the webhook records it.
            $action = P2FluxClient::ACTIONS[(string) ($verdict['code'] ?? '')] ?? 'RETRY_LATER';
            if ($action !== 'WAIT' && $action !== 'RETRY_LATER') {
                $this->Input->setErrors($this->getCommonError('invalid'));
            }

            return;
        }
        if (strtolower((string) ($verdict['reference'] ?? '')) !== strtolower((string) $record->reference)) {
            $this->Input->setErrors($this->getCommonError('invalid'));

            return;
        }

        $this->duplicates($record, $verdict);

        return $this->paid($record, (string) $verdict['tx_hash'], (string) $verdict['amount'], self::onTron($verdict));
    }

    /**
     * Did this verdict's money arrive as USDT on Tron? A Tron payment, or the Tron side of a Base payment that also
     * takes USDT (`network` tron). A coin change also says tron, but its money is Relay's USDC on Base: a Base hash.
     */
    private static function onTron(array $verdict): bool
    {
        return ($verdict['network'] ?? null) === 'tron' && empty($verdict['coin_change']);
    }

    /** P2Flux's webhook: confirmed with the API by the SDK before anything is recorded. */
    private function confirmHook($record, string $body)
    {
        $event = json_decode($body, true);
        $type = (string) ($event['type'] ?? '');
        $isPay = $record->kind === 'pay';
        if ($record->kind === 'dup') {
            return; // a duplicate's own record hears nothing: its events go to the payment's record
        }
        if ($isPay && self::isNotice($type)) {
            return $this->confirmNotice($record, $type, $body);
        }
        // payment.duplicate only for a both-networks payment (the only kind that opts in).
        $payType = $type === 'payment.paid' || ($type === 'payment.duplicate' && P2fluxBridge::dualToken((string) $record->intent));
        if ($isPay !== $payType || empty($isPay ? $record->reference : $record->link_id)) {
            return;
        }
        $client = $this->client($record->env);
        $expect = $record->kind === 'pay'
            ? ['reference' => (string) $record->reference]
            : ['link_id' => (string) $record->link_id, 'manage' => (string) $record->manage];
        /* A signed webhook (p2flux-signature) is checked first: a bad, stale or unknown-key signature is
         * refused before the API is asked. The API is asked either way - the signature only says the
         * message came from P2Flux, the verification says the money arrived. An unsigned webhook (an API
         * from before signing) is confirmed with the API as before. */
        $signature = (string) ($_SERVER['HTTP_P2FLUX_SIGNATURE'] ?? '');
        if ($signature !== '' && function_exists('sodium_crypto_sign_verify_detached')) {
            $expect['signature'] = $signature;
        } elseif ($signature !== '') {
            $this->log($this->requestUri(), json_encode(['warning' => 'signature not checked: PHP has no sodium extension']), 'output', false);
        }
        $result = $client->handleNotification($body, $expect);
        if (isset($expect['signature']) && ($result['reason'] ?? '') === 'WEBHOOK_TOO_OLD') {
            /* A genuine P2Flux signature, just older than five minutes: clock skew must not lose a payment.
             * The API's verdict decides, exactly as for an unsigned webhook. */
            $this->log($this->requestUri(), json_encode(['warning' => 'WEBHOOK_TOO_OLD: check the server clock; confirmed with the API']), 'output', false);
            unset($expect['signature']);
            $result = $client->handleNotification($body, $expect);
        } elseif (isset($expect['signature']) && ($result['reason'] ?? '') === 'WEBHOOK_SIGNATURE_INVALID') {
            // Not from P2Flux (or an unknown key): a 4xx, never a 2xx, so a real event is retried and shows in the delivery history.
            $this->log($this->requestUri(), json_encode(['type' => $result['type'], 'confirmed' => false, 'reason' => $result['reason']]), 'output', false);
            http_response_code(401);

            return;
        }
        // Not confirmed is logged as a failure: NOT_CURRENT means a period was missed while Blesta was unreachable.
        $this->log($this->requestUri(), json_encode(['type' => $result['type'], 'confirmed' => $result['confirmed'], 'reason' => $result['reason'] ?? null]), 'output', $result['confirmed']);
        if (!$result['confirmed']) {
            if (($result['reason'] ?? '') === 'DUPLICATE_PAYMENT' && is_array($result['duplicate'] ?? null)) {
                // Never a payment: the API listed this transaction beside the order's one payment. A refund is due.
                $this->duplicates($record, ['duplicates' => [$result['duplicate']]]);
            }

            return;
        }
        if ($result['type'] === 'payment.paid') {
            $this->duplicates($record, $result['payment'] ?? []);

            return $this->paid($record, (string) ($result['payment']['tx_hash'] ?? ''), (string) ($result['payment']['amount'] ?? ''), self::onTron($result['payment'] ?? []));
        }

        return $this->confirmSubscription($client, $record, $result);
    }

    /** A confirmed subscription event: bind the record to its subscriber, record a charge. */
    private function confirmSubscription(P2FluxClient $client, $record, array $result)
    {
        $subscriber = $result['subscriber'];
        $subscription = strtolower((string) ($subscriber['subscription_id'] ?? ''));
        if (preg_match('/^0x[0-9a-f]{64}$/', $subscription) !== 1) {
            return;
        }
        /* One record, one subscription: the first signup through this client's link is theirs. Anyone else
         * subscribing through the same (public) link is stopped and never credited to this client. */
        $replaced = null;
        if (!empty($record->subscription_id) && $record->subscription_id !== $subscription) {
            $replaced = $this->replaces($client, $record, $subscriber);
            if ($replaced === null && in_array($subscriber['state'] ?? '', ['ended', 'stopped'], true)
                && strtolower((string) ($subscriber['tag'] ?? '')) === '0x' . $record->id) {
                // This record's own earlier subscription (replaced, or stopped) telling it ended: nothing to stop.
                return;
            }
            if ($replaced === null) {
                $this->stop($client, $record, $subscription, false);

                return;
            }
        }
        if (empty($record->subscription_id) && strtolower((string) ($subscriber['tag'] ?? '')) !== '0x' . $record->id) {
            $this->stop($client, $record, $subscription, false);

            return;
        }
        $overlap = [];
        if (empty($record->subscription_id)) {
            /* A second automatic payment for the same services (a link signed despite the checks in start()). Never two
             * (senior round 3): the existing one is never touched; the new one is stopped once P2Flux confirms the
             * existing one still collects. Its first payment is recorded below (the client paid it: credit if the
             * invoice is paid already) and the admin is told. An existing one P2Flux reports ended is updated instead. */
            foreach ($this->covering((int) $record->client_id, json_decode((string) $record->service_ids, true) ?: [], (string) $record->id) as $other) {
                $state = $this->subscriberState($client, $other);
                if ($state === 'active' || $state === null) {
                    $overlap[] = (string) $other->subscription_id;
                } else {
                    $this->Record->where('id', '=', $other->id)->update(self::TABLE, ['state' => substr($state, 0, 16)]);
                }
            }
        }
        $this->Record->where('id', '=', $record->id)->update(self::TABLE, [
            'subscription_id' => $subscription,
            'state' => substr((string) ($subscriber['state'] ?? ''), 0, 16),
        ] + (P2fluxBridge::dualLink((string) $record->link) ? ['reference' => self::networkOf($subscriber)] : []));
        if ($overlap !== []) {
            $this->stop($client, $record, $subscription, true);
            $this->log($this->requestUri(), json_encode(['warning' => 'a second automatic payment for the same service was stopped; the existing one keeps collecting. Its first payment (if any) is recorded: refund it or keep it as credit',
                'client_id' => (int) $record->client_id, 'stopped' => $subscription, 'existing' => $overlap]), 'output', false);
        }
        if ($result['type'] === 'subscription.held') {
            /* Tron: this period's renewal is on hold (the network fee above what the client signed, too little USDT,
             * ...). Nothing was collected, so nothing is recorded: the renewal invoice stays open and Blesta's own
             * rules for unpaid invoices (reminders, suspension) apply. P2Flux keeps trying within the period. */
            $this->log($this->requestUri(), json_encode(['renewal_on_hold' => $subscription, 'reason' => $result['held_reason'] ?? null]), 'output', false);

            return;
        }
        if ($result['type'] !== 'subscription.charged') {
            return;
        }
        // A both-networks link: the network its subscriber chose (P2F-DUAL-SUB-001).
        $tron = P2fluxBridge::tronToken((string) $record->link) || self::networkOf($subscriber) === 'tron';
        // A Tron charge names its transaction without 0x.
        $tx = $tron ? (string) P2fluxBridge::tronTx($subscriber['last_tx'] ?? '') : strtolower((string) ($subscriber['last_tx'] ?? ''));
        $period = (int) ($subscriber['last_period'] ?? -1);
        if ($period < 0) {
            return;
        }
        /* The claim key is the charge's transaction. A period P2Flux learned from the chain (the client paid
         * it another way, or an answer was lost) comes without one: then the period itself is the key, so it
         * is still recorded, and recorded once. (One record holds one subscription, so the period is enough.) */
        $hashed = $tron ? $tx !== '' : preg_match('/^0x[0-9a-f]{64}$/', $tx) === 1;
        $key = $hashed ? $tx : 'period:' . $period;
        if (!$this->claim($record, $key, (string) ($subscriber['state'] ?? ''))) {
            return;
        }
        if (($period > 0 || $replaced) && $this->anyServiceCanceled($record)) {
            // The service was cancelled in Blesta: keep the money as credit and stop further collection.
            $this->stop($client, $record, $subscription, true);
        }

        return [
            'client_id' => (int) $record->client_id,
            // Fixed by the link: P2Flux charges exactly this every period.
            'amount' => $record->amount,
            'currency' => 'USD',
            // The signup charge pays the invoice it was started from; renewals become credit, which Blesta
            // applies to the open renewal invoice (Auto Apply Credits).
            // A replacement's first charge pays the current period, not the signup invoice again: credit.
            'invoices' => $period === 0 && !$replaced ? (json_decode((string) $record->invoices, true) ?: null) : null,
            'status' => 'approved',
            'reference_id' => ($tron ? 'tron:' : '') . $subscription . ':' . $period,
            'transaction_id' => $hashed ? $tx : $subscription . ':' . $period,
            'parent_transaction_id' => null,
        ];
    }

    /**
     * A new subscription on this record's own Tron link that replaces the record's one (M2): the client re-signed
     * the same link (P2Flux allows it when a renewal is held for the network fee, and ends the old one as REPLACED;
     * the new one pays its first period at signing). Recognised by this record's tag and the same payer, or the old
     * one ended as REPLACED. The old one is stopped too if still collecting, so there are never two. Returns the
     * old subscription id, or null for anyone else (a stranger, stopped by the caller).
     */
    private function replaces(P2FluxClient $client, $record, array $subscriber): ?string
    {
        // Only a collecting one: the old one's own later events (ended, stopped) never take the record back.
        if (strtolower((string) ($subscriber['tag'] ?? '')) !== '0x' . $record->id || !(P2fluxBridge::tronToken((string) $record->link) || self::networkOf($subscriber) === 'tron')
            || ($subscriber['state'] ?? '') !== 'active') {
            return null;
        }
        $old = (string) $record->subscription_id;
        $previous = null;
        foreach (($client->paymentLinkStatus(['manage' => (string) $record->manage])['subscribers'] ?? []) as $s) {
            if (strtolower((string) ($s['subscription_id'] ?? '')) === $old) {
                $previous = $s;
            }
        }
        $samePayer = $previous && (string) ($previous['payer'] ?? '') !== '' && ($previous['payer'] ?? '') === ($subscriber['payer'] ?? null);
        $ended = $previous && ($previous['state'] ?? '') === 'ended' && ($previous['last_code'] ?? '') === 'REPLACED';
        if (!$samePayer && !$ended) {
            return null;
        }
        if (($previous['state'] ?? '') === 'active') {
            $this->stop($client, $record, $old, false);
        }
        $this->log($this->requestUri(), json_encode(['replaced' => $old, 'by' => strtolower((string) $subscriber['subscription_id'])]), 'output', true);

        return $old;
    }

    /** The network a subscriber of a both-networks link subscribed on, as the link's status names it ('tron' or 'base'). */
    private static function networkOf(array $subscriber): string
    {
        return ($subscriber['network'] ?? '') === 'tron' ? 'tron' : 'base';
    }

    /** Stop collecting one subscription of this record's link. Never blocks recording money already collected. */
    private function stop(P2FluxClient $client, $record, string $subscription, bool $own): void
    {
        try {
            $stopped = $client->stopPaymentLink((string) $record->manage, $subscription);
            if ($own) {
                $this->Record->where('id', '=', $record->id)->update(self::TABLE, ['state' => substr((string) ($stopped['state'] ?? 'stopped'), 0, 16)]);
            }
            $this->log($this->requestUri(), json_encode(['stopped' => $subscription, 'own' => $own]), 'output', true);
        } catch (P2FluxException $e) {
            // The next charge event tries again.
            $this->log($this->requestUri(), json_encode(['stop_failed' => $subscription, 'status' => $e->status]), 'output', false);
        }
    }

    /**
     * A confirmed one-time payment as a Blesta transaction. A different amount is credit, never applied.
     * $tron: the money arrived as USDT on Tron; its transaction is kept without 0x (as Tronscan shows it).
     */
    private function paid($record, string $tx, string $amount, bool $tron = false)
    {
        // A Tron payment's money is USDT on Tron, whatever the verdict says (a coin change into it included).
        $tron = $tron || P2fluxBridge::tronToken((string) $record->intent);
        $tx = $tron ? (string) P2fluxBridge::tronTx($tx) : strtolower($tx);
        if (($tron ? $tx === '' : preg_match('/^0x[0-9a-f]{64}$/', $tx) !== 1) || P2fluxBridge::units($amount) === null) {
            $this->Input->setErrors($this->getCommonError('invalid'));

            return;
        }
        $exact = P2fluxBridge::units($amount) === P2fluxBridge::units($record->amount);
        /* One payment per record, whatever the network: only a record with no transaction yet is claimed. (The API
         * already answers a second payment of the same order as PAYMENT_ALREADY_PROCESSED; this holds even if not.) */
        if (!$this->claim($record, $tx, $exact ? 'paid' : 'credit', true)) {
            // Already recorded by a parallel request (the browser and the webhook often arrive together).
            return;
        }

        return [
            'client_id' => (int) $record->client_id,
            'amount' => $exact ? $record->amount : P2fluxBridge::decimal($amount),
            'currency' => 'USD',
            'invoices' => $exact ? (json_decode((string) $record->invoices, true) ?: null) : null,
            'status' => 'approved',
            'reference_id' => ($tron ? 'tron:' : '') . $record->reference,
            'transaction_id' => $tx,
            'parent_transaction_id' => null,
        ];
    }

    // --- helpers --------------------------------------------------------------------------------

    /** Insert a record: common columns from the token data, kind-specific ones in $fields. */
    private function newRecord(string $id, string $kind, string $hash, array $data, array $fields)
    {
        /* Unpaid payments whose intent expired a month ago can never be paid or referenced again (the webhook
         * retry window is about 18 hours). Paid rows and subscription rows (they hold the manage token) stay. */
        $this->Record->from(self::TABLE)->where('kind', '=', 'pay')->where('tx_hash', '=', null)
            ->where('expires', '>', 0)->where('expires', '<', time() - 30 * 86400)->delete();

        $row = [
            'id' => $id,
            'company_id' => (int) $data['co'],
            'kind' => $kind,
            'token_hash' => $hash,
            'client_id' => (int) $data['c'],
            'invoices' => json_encode($data['i']),
            'amount' => $data['a'],
            'env' => $data['e'],
            'created' => time(),
        ] + $fields;
        $this->Record->insert(self::TABLE, $row);

        return (object) $row;
    }

    /**
     * Mark a transaction as this record's, atomically. False when a parallel request already did: Blesta's
     * own "same transaction id" check is not atomic, so two answers would be two Blesta payments.
     */
    private function claim($record, string $tx, string $state, bool $once = false): bool
    {
        // $once (a payment): never a second transaction. Otherwise (renewals) any transaction but the last one.
        $statement = $once
            ? $this->Record->where('id', '=', $record->id)->where('tx_hash', '=', null)
                ->update(self::TABLE, ['tx_hash' => $tx, 'state' => substr($state, 0, 16)])
            : $this->Record->where('id', '=', $record->id)
                ->open()->where('tx_hash', '=', null)->orWhere('tx_hash', '!=', $tx)->close()
                ->update(self::TABLE, ['tx_hash' => $tx, 'state' => substr($state, 0, 16)]);

        return $statement->rowCount() > 0;
    }

    /** This company's record named by `k` (record id, from our own URLs) or `r` (payment reference, from the checkout). */
    private function record(array $get)
    {
        $id = (string) ($get['k'] ?? '');
        $reference = strtolower((string) ($get['r'] ?? ''));
        if (preg_match('/^[0-9a-f]{32}$/', $id) === 1) {
            $this->Record->select()->from(self::TABLE)->where('id', '=', $id);
        } elseif (preg_match('/^0x[0-9a-f]{64}$/', $reference) === 1) {
            $this->Record->select()->from(self::TABLE)->where('reference', '=', $reference);
        } else {
            return null;
        }

        return $this->Record->where('company_id', '=', (int) Configure::get('Blesta.company_id'))->fetch() ?: null;
    }

    private function serviceIds(array $invoices): array
    {
        Loader::loadModels($this, ['Invoices']);
        $ids = [];
        foreach ($invoices as $invoice) {
            foreach (($this->Invoices->get((int) $invoice['id'])->line_items ?? []) as $line) {
                if (!empty($line->service_id)) {
                    $ids[] = (int) $line->service_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * This client's subscription records still collecting (or held: P2Flux keeps trying) for any of these services,
     * on either network. $except: a record id left out.
     */
    private function covering(int $clientId, array $serviceIds, string $except = ''): array
    {
        if ($serviceIds === []) {
            return [];
        }
        $rows = $this->Record->select()->from(self::TABLE)->where('kind', '=', 'subscribe')
            ->where('company_id', '=', (int) Configure::get('Blesta.company_id'))->where('client_id', '=', $clientId)->fetchAll();

        return array_values(array_filter($rows, static fn ($r) => $r->id !== $except && !empty($r->subscription_id)
            // Only one that collects: a suspended one (wallet empty, allowance spent) or an ended one does not.
            && ($r->state ?? '') === 'active'
            && array_intersect($serviceIds, json_decode((string) $r->service_ids, true) ?: []) !== []));
    }

    /** How long a started signup (its link opened, no subscription yet) holds the service: the wallet's signing window. */
    private const SIGNUP_PENDING = 1800;

    /** This client's signups for any of these services started in the last SIGNUP_PENDING seconds and not subscribed yet. */
    private function pendingSignups(int $clientId, array $serviceIds, string $except = ''): array
    {
        if ($serviceIds === []) {
            return [];
        }
        $rows = $this->Record->select()->from(self::TABLE)->where('kind', '=', 'subscribe')
            ->where('company_id', '=', (int) Configure::get('Blesta.company_id'))->where('client_id', '=', $clientId)->fetchAll();
        $rows = array_values(array_filter($rows, static fn ($r) => $r->id !== $except && empty($r->subscription_id) && ($r->state ?? '') !== 'void'
            && (int) $r->created > time() - self::SIGNUP_PENDING && (int) ($r->expires ?? 0) > time()
            && array_intersect($serviceIds, json_decode((string) $r->service_ids, true) ?: []) !== []));
        usort($rows, static fn ($a, $b) => [(int) $a->created, (string) $a->id] <=> [(int) $b->created, (string) $b->id]);

        return $rows;
    }

    /** P2Flux's state of a record's subscription ('active', 'ended', ...), or null when P2Flux could not be asked. */
    private function subscriberState(P2FluxClient $client, $record): ?string
    {
        try {
            foreach (($client->paymentLinkStatus(['manage' => (string) $record->manage])['subscribers'] ?? []) as $s) {
                if (strtolower((string) ($s['subscription_id'] ?? '')) === (string) $record->subscription_id) {
                    return (string) ($s['state'] ?? '');
                }
            }
        } catch (P2FluxException $e) {
            return null;
        }

        return null;
    }

    /** What the pay page says about an active automatic payment: network, amount, period, since when. */
    private function subscriptionStatus($record, string $every): array
    {
        // A both-networks link: the network its subscriber chose, kept when the subscription was bound (P2F-DUAL-SUB-001).
        $tron = P2fluxBridge::tronToken((string) $record->link) || (P2fluxBridge::dualLink((string) $record->link) && $record->reference === 'tron');

        return ['coin' => $tron ? 'USDT' : 'USDC', 'network' => $tron ? 'Tron' : 'Base', 'amount' => (string) $record->amount,
            'every' => $every, 'state' => (string) $record->state, 'since' => gmdate('Y-m-d', (int) $record->created)];
    }

    private function anyServiceCanceled($record): bool
    {
        Loader::loadModels($this, ['Services']);
        foreach (json_decode((string) $record->service_ids, true) ?: [] as $id) {
            if ((($this->Services->get((int) $id)->status) ?? '') === 'canceled') {
                return true;
            }
        }

        return false;
    }

    protected function client(string $env, array $options = []): P2FluxClient
    {
        // 25 s per call: a webhook (up to three calls with the signing keys) stays under common proxy timeouts.
        return new P2FluxClient(['apiUrl' => P2fluxBridge::apiUrl($env), 'timeout' => 25] + $options);
    }

    private function env(): string
    {
        return ($this->meta['environment'] ?? 'live') === 'test' ? 'test' : 'live';
    }

    /** Blesta's own secret, so tokens need no setting of their own. */
    private function key(): string
    {
        return 'p2flux|' . (string) Configure::get('Blesta.system_key');
    }

    private function callbackUrl(array $query, ?array $meta = null): string
    {
        $base = (string) (($meta ?? $this->meta)['callback_base'] ?? '');
        $host = (string) (Configure::get('Blesta.company')->hostname ?? '');
        /* Not the request's Host header: a client must not be able to point P2Flux's notifications at a
         * host of their choosing. The company's own hostname, unless the admin set a public base. */
        $base = match (true) {
            $base !== '' => $base . '/',
            $host !== '' && defined('WEBDIR') => 'https://' . $host . WEBDIR . 'callback/gw/',
            default => (string) Configure::get('Blesta.gw_callback_url'),
        };

        return $base . Configure::get('Blesta.company_id') . '/p2flux/' . ($query ? '?' . http_build_query($query) : '');
    }

    /**
     * The callback as the client's browser reaches it: on the address Blesta is being used at, so the
     * client's session carries over and Blesta can show its "payment received" page. Webhooks use
     * callbackUrl() (the public base or the company hostname, never the request's Host).
     */
    private function browserUrl(array $query): string
    {
        return (string) Configure::get('Blesta.gw_callback_url') . Configure::get('Blesta.company_id') . '/p2flux/?' . http_build_query($query);
    }

    private function every(int $term, string $period): string
    {
        return Language::_('P2flux.every.' . $period . ($term === 1 ? '' : 's'), true, $term);
    }

    /** A one-line page in the popup (our own window): start errors and "already paid" reach the client. */
    protected function page(string $key)
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>P2Flux</title>'
            . '<p style="font:16px/1.5 system-ui,sans-serif;max-width:28em;margin:3em auto;padding:0 1em">'
            . htmlspecialchars(Language::_($key, true), ENT_QUOTES, 'UTF-8') . '</p>';
        exit;
    }

    /** A page of the gateway's own (the admin's Tron refund page). */
    protected function output($html)
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        echo $html;
        exit;
    }

    protected function json(array $answer): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($answer);
        exit;
    }

    protected function redirect(string $url): void
    {
        header('Location: ' . $url, true, 303);
        exit;
    }

    private function requestUri(): ?string
    {
        // Logged without the query: it carries the signed token and record ids.
        return isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : null;
    }
}
