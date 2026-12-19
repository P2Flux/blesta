# P2Flux for Blesta

Accept USDC on Base and USDT on Tron in [Blesta](https://www.blesta.com): one-time invoice payments and
automatic payments for recurring services. Non-custodial: every payment goes straight from the client's wallet
to yours, inside the payment transaction. P2Flux never holds the money, and there is no account or
API key to set up.

## Install

1. Download `p2flux-blesta-<version>.zip` from the [Blesta Marketplace](https://marketplace.blesta.com/extension/392) or the [releases](https://github.com/P2Flux/blesta/releases)
   and unpack it into `components/gateways/nonmerchant/` (you get `components/gateways/nonmerchant/p2flux/`).
2. In Blesta: **Settings > Company > Payment Gateways > Available**, install **P2Flux**.
3. Choose what you accept (USDC on Base, USDT on Tron, or both), enter the wallet for each, choose
   Mainnet or the test networks, save.

Requirements: Blesta 6 (PHP 8.1+ with curl), invoices in **USD** (USDC and USDT are US-dollar
stablecoins), and a Blesta address that P2Flux can reach over **https** for confirmations (USDT on Tron
is recorded only through them).

## Upgrade

Unpack the new zip over `components/gateways/nonmerchant/p2flux/` and confirm the upgrade Blesta offers
under **Settings > Company > Payment Gateways**. Nothing else changes: there is no database change, saved
settings without a network choice are **USDC on Base** exactly as before, and payments, subscriptions
and records started before the upgrade finish as they would have (`tests/upgrade.php` runs the 1.1.0
release next to this one to check it). To add Tron, open the gateway settings after the upgrade.

## Settings

| Setting | What it does |
|---|---|
| Accept | USDC on Base (the default, and every install before 1.2.0), USDT on Tron, or both (the client's wallet decides). |
| Your wallet address | The Base wallet that receives every USDC payment. Not needed for USDT on Tron only. |
| Your Tron wallet address | The Tron wallet (`T…`) that receives every USDT payment. Checked against the Tron checksum, so a typo is refused. Not needed for USDC on Base only. |
| Network | Mainnet (real money) or the test networks (Base Sepolia, Tron Nile; no real money). Each payment keeps the network it was started on. |
| Buyers can pay without ETH | USDC only: clients pay the network cost in USDC; a fixed 0.10 USDC per payment comes out of your amount. |
| Offer automatic payment for recurring services | Shows "Pay automatically every …" on invoices of recurring services (one button, also when you accept both networks). |
| Public callback base URL | Behind a proxy or tunnel, or when the server answers more than one hostname: the public `https://…/callback/gw` address P2Flux sends its confirmations to. Otherwise the company's hostname is used. The client's own browser always uses the address Blesta is opened at. |

## How it works

**One-time payment.** The client clicks **Pay with USDC**; P2Flux's checkout opens in a small window
and the client pays from their own wallet (MetaMask, Rabby, or a phone wallet via QR). Blesta records
the payment as soon as the P2Flux API confirms it on chain, either through the client's browser or
through P2Flux's notification to the gateway callback (retried for about 21 hours), whichever comes
first. The transaction id is the chain transaction hash, so a repeated notification never creates a
second payment. A payment of a different amount than the invoice is recorded as credit, not applied.
A payment carries the invoice number bookkeepers see (Blesta's invoice id code, e.g. `INV-101`) to
P2Flux as `merchant_ref`, so the payment can be matched to the invoice in P2Flux statements (several
invoices paid at once are joined with `/`; left out when longer than 64 characters). P2Flux's
notifications are signed (`p2flux-signature`): the gateway checks the signature when it is there
(needs PHP's sodium extension, standard since PHP 7.2) and still confirms every payment with the API. A
bad or unknown-key signature is answered `401`, so P2Flux retries it and it shows in the delivery history;
a genuine but stale one (server clock off by more than five minutes) is confirmed with the API, so clock
skew never loses a payment.

**Automatic payment.** For a recurring service, the client can choose **Pay automatically every …**.
They approve once in their wallet; P2Flux charges the first period immediately (applied to the
invoice) and then collects every period by itself. Each later charge is recorded in Blesta as a
payment to the client's account and applied to the open renewal invoice by Blesta's
**Auto Apply Credits** (on by default). P2Flux bills on fixed intervals: a month is 30 days, a year
365 days. The client can stop at any time from the P2Flux payment page; if you cancel the service in
Blesta, the next charge that still arrives is kept as credit and collection is stopped.

**USDT on Tron.** With **USDT on Tron** only, the button is **Pay with USDT (Tron)** and the payment
goes straight to your Tron wallet (from 1 USDT; a smaller invoice shows that USDT is not available). With
**both**, the client clicks **Pay with your crypto wallet** and the wallet decides the network in P2Flux's checkout (below
1 USD the payment is USDC only). It is one payment either way: whichever network pays first counts, and a
second payment on the other network is never applied to the invoice again (the gateway log shows it when
the client's browser reports it; refund it from the wallet that received it). The Tron checkout window
does not report back to the page, so the page asks the gateway every few seconds and moves on as soon as
the payment is recorded. While it asks, the gateway also asks the Tron API about that payment (at most every
30 seconds), so a payment whose notification never arrived is still recorded. Payments whose notification
was lost after the client closed the page are picked up by a recovery pass that runs on the gateway's own
traffic (notifications, open pay pages; at most once a minute, a few payments each time, for two days after a
payment expired). Both apply to a both-networks payment too (through the Base API, which also looks at its
Tron side). If P2Flux cannot watch a Tron payment (its capacity is full), the checkout is not opened
and the client is asked to try again in a minute. USDT that reached your wallet but did not pay the invoice
(paid after the payment window, too little, a transfer P2Flux could not tie to it) or more than the invoice
is never credited automatically: the gateway log shows it once as failed, with what to do (accept it in P2Flux
and record it by hand, or refund it). Only P2Flux's signed notifications and the Tron API's own answers count
for this, and the log carries only the API's numbers (an overpayment: paid minus the price); an underpaid payment
is reported only once its payment window has closed. A Tron payment's transaction id in Blesta is the Tron
transaction as Tronscan shows it (64 characters, no `0x`), and its reference id starts with `tron:`; a USDC
payment looks exactly as before. Clients pay from TronLink or another Tron wallet; the checkout shows the
network fee before they pay (they may need a little TRX).

**Automatic payment on Tron.** With USDT on Tron only, recurring invoices offer **Pay automatically every …
with USDT (Tron)**. With both networks there is ONE **Pay automatically every …** button: the client's wallet in
P2Flux's checkout decides (an EVM wallet: USDC on Base; TronLink: USDT on Tron; both: Base by default, with
TronLink in the wallet list). It is one P2Flux link for that client's service alone (`single`), so the service
can never get two automatic payments. If the P2Flux service has this switched off, the button makes a USDC
(Base) subscription as before, and the gateway log says so. A subscription stays on the network the client approved it on: a Tron one is a Tron
P2Flux link, collected by P2Flux on Tron, and recorded exactly like a Base one (the first period pays the
invoice, later ones become credit for the renewal invoice). Each Tron renewal also covers its own network
fee in USDT, never more than the maximum the client approved. A renewal P2Flux cannot collect (the network
fee above that maximum, not enough USDT, permissions changed) is **on hold**: nothing is recorded, the
gateway log shows it as failed with the reason, P2Flux keeps trying, and the renewal invoice stays open,
so Blesta's own reminders and suspension settings apply as for any unpaid invoice; a later payment
reactivates the service as Blesta is set to. If the client signs the same subscription again to approve a
higher network fee, the new subscription replaces the old one on the same record (its first charge becomes
credit for the open renewal invoice; the old one is ended by P2Flux, or stopped by the gateway). Moving a
subscription to the other network is a new subscription from a new invoice.

**One automatic payment per service.** While a client's automatic payment (either network) is active for a
service (a Tron renewal on hold counts; a suspended or ended one does not), that service's invoices offer only
the one-time payment, and show the automatic payment instead: amount, coin, network, period, since when, and how
to manage it (cancel the service or ask you to stop it; the wallet can also revoke it). A signup that was
started (its link opened) and waits for the wallet holds the service for 30 minutes: only its own button stays,
as "Continue setting up the automatic payment" (a double click or a second tab is the same signup); the other
network's button is gone and a page opened earlier is refused ("already being set up"). Two clicks at the very
same moment (two tabs, both networks) cannot both win: a signup that finds another as recent is void and never
opened (at worst both step back and the client clicks again). A subscribe link from a page opened while nothing
was active is refused once one is. Never two automatic payments for one service, and an existing one is never
stopped because a new one started: if a second one is signed anyway (an old link), the gateway asks P2Flux
whether the existing one still collects; if so it stops the NEW one, records its first payment (the client paid
it: credit if the invoice is paid already) and logs it as failed with both subscriptions - refund it or keep it as
credit. If P2Flux reports the existing one ended, it is updated and the new one kept.
There is no replacement from the pay page. To move an automatic payment to another wallet or network, stop the
current one first (its P2Flux overview, or the client cancels it); the invoices then offer a new one. The only
replacement the gateway takes is P2Flux's own: a Tron renewal on hold re-signed through the same link by the same
payer (an explicit wallet signature). The old one is stopped only after the new one is active, and the new one
pays the held period the old one never collected, so a period is never billed twice. Billing periods over 366 days
offer no automatic payment (P2Flux does not take them).

**Switching the network or the wallet** in the settings invalidates every payment page started
before; pay pages are valid for a day. A test payment is never recorded once the gateway is on
Mainnet. (Real payments made while the gateway was temporarily switched to test mode are still
recorded: each payment is checked on the network it was made on.)

**One subscription per link.** Each automatic payment uses its own P2Flux link. The first wallet that
subscribes through it is the client's; anyone else who subscribes through the same link is stopped and
never credited. A client who stops and later subscribes again gets a new link of their own.
If P2Flux cannot reach Blesta for longer than its retry window (about 21 hours) and a newer period is
collected meanwhile, the older period is not recorded automatically: the gateway log shows it as
`NOT_CURRENT`, and the P2Flux overview lists every charge. A cancelled service is recognised from the
invoice's service lines; an invoice without a service line keeps collecting until the client stops it.
Uninstalling the gateway stops all active subscriptions first. Its records (which wallet payment
belongs to which invoice) are kept unless it is the last P2Flux gateway installed; unpaid payment
records are removed a month after they expired.

**Troubleshooting.** Every confirmation is in Blesta's gateway log (Tools > Logs > Gateway). If a
payment shows there as confirmed but no transaction appears in Blesta (Blesta refused it, for example
because the client was deleted), add the transaction by hand with the transaction hash from the log.
A warning "no webhook for this payment" means P2Flux could not watch that payment: it is then recorded
when the client's browser returns (USDC; a Tron-only payment is not opened then, see above).

**Refunds.** Blesta cannot send a P2Flux refund: a refund is a transfer from your own wallet. USDC: use the
P2Flux refund page, or for automatic payments send it to an address the client gives you; Blesta records no
refund. USDT on Tron (a Tron-only payment, full amount): **Refund** on its transaction gives a link to the
gateway's refund page (valid for an hour). Open it in a browser with TronLink on the wallet that received
the payment: TronLink signs a P2Flux message (it moves nothing), the gateway exchanges it for a P2Flux
merchant token used for that one request and never stored, P2Flux prepares the refund, and P2Flux's refund
page sends the USDT from your wallet. The page uses the wallet the payment went to, even if the setting changed
since. One refund is open at a time: while a prepared refund may still be sent (20 minutes) no second one is
prepared, so it is never sent twice. Keep the gateway page open: once the Tron API confirms the refund,
the transaction is marked refunded in Blesta, once. A refund already sent from that wallet can be pasted
there by its transaction id; it is recorded only if P2Flux matches it to this payment. The Tron side of a
both-networks payment (paid in USDT) works the same way, through the Base API by its refund reference. If
P2Flux already holds another open refund of the payment, the page shows it (amount, whether a page is sending
it, until when) and prepares nothing. Part of a payment and Tron subscription charges are refunded by hand
(the Tron API has no refund for subscription charges; Base has).

**Duplicate payments.** A both-networks payment paid twice (once per network, or twice on one) pays the
invoice once, with the first payment P2Flux confirms. Every other one is money to refund, never a sale: it
is kept apart from Blesta's transactions and reported once in the gateway log as a failed entry "Duplicate
payment received - refund due", with its network, transaction, amount and refund reference, and a link to
its own refund page (valid 7 days). P2Flux tells the gateway by webhook (`payment.duplicate`, opted in on
every both-networks payment); recoveries and verifications report them too. On its page the wallet that
received the duplicate signs P2Flux's merchant-token message first (a Base wallet such as MetaMask for USDC,
TronLink for USDT; it moves nothing), so the link alone prepares nothing; P2Flux's refund page then sends it
from that wallet. Once P2Flux confirms the refund it is marked on the duplicate and in the log, and nothing
changes in Blesta. A merchant whose Base receiving wallet is a Safe or another smart-contract wallet cannot sign on this
page (it asks a 65-byte wallet signature): refund the duplicate by hand from that wallet to the wallet that paid,
and paste the transaction on the page to have it checked and recorded. A duplicate P2Flux has no refund reference or amount for (a coin change, an amount it did
not say) is logged "refund due" and refunded by hand. An older P2Flux API without refund references answers
"refund it by hand".

## Development

```
dev/vendor-sdk.sh ../p2flux_sdk_php v0.17.0   # vendor the PHP SDK (namespace rewritten)
php tests/bridge.php                           # pure rules
php tests/gateway.php                          # the gateway on a stand-in for Blesta, offline
php tests/flows.php                            # whole flows against a scripted P2Flux API
php tests/tron.php                             # USDT on Tron, scripted Base + Tron API
php tests/upgrade.php                          # 1.1.0 (git tag) vs this tree, Base-only install
dev/docker-compose.yml                         # local Blesta 6 (needs the Blesta zip and a licence)
tests/harness/                                 # a stand-in for Blesta's classes, to run the gateway
                                               # against the P2Flux test API without Blesta
dev/package.sh 1.0.1                           # release zip
```

Docs: https://p2flux.com/docs/blesta.html · Licence: MIT
