# Changelog

## 1.3.0 - 2026-12-20

- **One automatic-payment button for both coins.** With both networks on, recurring invoices show ONE
  **Pay automatically every …** button instead of one per network. The client's wallet in P2Flux's checkout
  decides: USDC on Base or USDT on Tron, at the same price, and renewals stay on that network. Each signup is
  one P2Flux link for that client's service alone (`single`): the network is locked when the client signs, so a
  service never gets two automatic payments. The network is read from P2Flux (the link's subscriber), never
  assumed.
- A P2Flux service with this feature switched off answers `DUAL_SUBSCRIPTIONS_OFF`: the button then makes a
  USDC (Base) subscription, as in 1.2.0, and the gateway log says so.
- With both networks on, the pay buttons name no coin before the client's wallet decides (**Pay with your crypto
  wallet**, **Pay automatically … with your crypto wallet**); the USDT on Tron note shows only on Tron-only gateways.
- Gateways with one network see no change. Vendored sdk-php 0.18.0.

## 1.2.0 - 2026-12-18

- **USDT on Tron.** Settings: *Accept* USDC on Base (default; every earlier install), USDT on Tron, or both,
  and a Tron wallet (base58check-validated, case kept). Tron only needs no Base wallet.
- One-time: Tron only = a Tron payment (from 1 USDT). Both = one Base payment that also takes USDT
  (`tron_recipient`); the client picks in P2Flux's checkout and the invoice is paid once - a payment record
  is now claimed only while it has no transaction, so a second payment on the other network is never
  credited (a browser reporting it is logged for refund).
- Tron transactions are recorded as Tronscan shows them (64 hex, no `0x`) with reference id `tron:<…>`;
  USDC transactions exactly as before (a coin change, USDC delivered on Base, is a Base transaction).
- Automatic payment: one button per accepted network; a Tron subscription is a Tron P2Flux link collected
  by P2Flux on Tron, recorded like a Base one. `subscription.held` (a Tron renewal on hold) is logged as a
  failure with its reason and records nothing, so the renewal invoice stays open under Blesta's own
  suspension rules.
- The pay page asks a new `?a=state` callback (signed offer, valid a day after the page, yes/no answer) while
  a Tron checkout is open, because Tron checkout windows do not message the page. For an unpaid Tron payment
  it also asks the Tron API (at most every 30 s per payment) and records a payment whose webhook was lost.
- Recovery pass for unpaid Tron payments (lost webhooks, closed pages): runs on the gateway's own traffic,
  at most once a minute, up to three payments, each asked less often as it ages, for two days after expiry.
- A Tron-only payment that P2Flux creates without a webhook is not opened (the client is asked to try later).
- Tron `payment.late` / `underpaid` / `possible` / `overpaid`: confirmed with the Tron API and logged as
  failed with what to do; never credited automatically (an overpayment pays the invoice once, the extra is
  only logged).
- Refunds: a Tron payment's **Refund** gives a link (an hour) to the gateway's refund page: TronLink signs the
  merchant-token message, the token is used for that one prepare call and never stored, P2Flux's refund page
  sends the USDT, and the transaction is marked refunded only after the Tron API says `REFUNDED`, once.
  Full amount only. Base refunds unchanged.
- Subscribe buttons are not offered while an active (or held) automatic payment of the client covers the
  invoice's services, on either network (Base too); the page shows that payment's status and how to manage it.
  A signup waiting for its wallet holds the service for 30 minutes (only its own "continue" button; others and
  stale pages refused); two simultaneous signups cannot both win (the later is void). A second one signed anyway
  is stopped (never the existing one) once P2Flux confirms the existing one still collects; its first payment is
  recorded and logged for a refund or credit. No replacement from the pay page (senior round 3, item 6).
- A held Tron subscription re-signed through the same link (same payer, or the old one ended `REPLACED`)
  replaces the old one on its record; its first charge is credit.
- Review 2: notice events only with a valid signature, logged once with the API's numbers only (overpaid =
  paid - amount; underpaid only after the window); one open Tron refund per payment (reserved before the merchant
  token, 20 minutes, freed on failure); the refund page signs with the wallet the payment went to and keeps
  checking; a refunded mark is handed to Blesta again if its transaction is not refunded yet; only `active`
  subscriptions hide the subscribe button; no recovery pass for a made-up state token or without its memo;
  both-networks payments are recovered through the Base API; a replaced subscription's own end is not stopped.
- Backend items A-H (P2F-TRON-COMPLETE-001):
  - Duplicate payments of a both-networks payment (B, E): the invoice is paid once by P2Flux's one payment;
    every other payment it lists (`duplicates`, verify/recover answers and the opt-in `payment.duplicate`
    webhook, checked with the API) is kept once per refund reference as a `dup` record and reported in the
    gateway log ("Duplicate payment received - refund due", network, transaction, amount, refund reference,
    a refund page link for 7 days). Never a Blesta transaction, never credited. An API that refuses the
    opt-in still gets the payment.
  - Refunds (A, F): the Tron side of a both-networks payment is refunded through the Base API by its refund
    reference (TronLink signs as for Tron payments). Each duplicate has its own refund page (USDC: the Base
    wallet signs the merchant-token message, personal_sign; USDT: TronLink), recorded on the duplicate only.
    `REFUND_IN_PROGRESS` shows P2Flux's open refund and prepares nothing. An API without refund references
    answers "refund it by hand". A duplicate with an amount P2Flux did not say is logged "refund due - amount
    unknown" and kept for a refund by hand (review 45 L6-L8).
  - The Tron payment window (G): a window P2Flux extended after a part payment moves the payment's wait;
    `not_started` invents none; never shortened.
  - Not here: H/D (one subscription per direct setup, by-setup, redeliver) are for direct setups; this
    gateway uses subscription links, which already take one subscription per wallet and stop strangers.
    Payment links for one-time payments (C) are not used.
- Periods over 366 days offer no automatic payment (both APIs refuse them).
- Gateway name `P2Flux` (1.1.0: `P2Flux (USDC)`); settings and pay-page texts name both coins; "not
  available" names no coin.
- Upgrade: no database change; a Base-only install sends and records exactly what 1.1.0 did
  (`tests/upgrade.php`).
- Vendored SDK: sdk-php v0.17.0 (commit 17281be; the v0.17.0 tag must point at that commit).

## 1.1.0 - 2026-11-04

- A payment sends its invoice number(s) as bookkeepers see them (Blesta's id code, e.g. `INV-101`; the id
  when there is none) as `merchant_ref` (several invoices joined with `/`, e.g. `INV-101/INV-102`; left out
  when longer than 64 characters). Against an API that does not know `merchant_ref` yet (it answers
  `400 INVALID_REQUEST` without naming the field), the payment is asked for once more without it, and that
  environment is remembered for an hour (a file in the system temp dir) so later payments go once.
- Signed webhooks: a `p2flux-signature` header is checked with the SDK (keys from the API's
  capabilities, five-minute window) before the API is asked; a bad or unknown-key signature is answered
  `401` (retried, visible in the delivery history); a stale one (clock skew) is confirmed with the API. Webhooks without the header are confirmed with the API as before. Without PHP's sodium
  extension the signature is not checked (logged) and the API check still applies.
- Vendored SDK: sdk-php 0.15.0 (adds `Keccak.php`).

## 1.0.1 - 2026-10-22

- A renewal P2Flux learned from the chain (no transaction in the event) is credited, once.

## 1.0.0 - 2026-10-19

First release.
