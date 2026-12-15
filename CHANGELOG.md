# Changelog

## Unreleased (1.2.0 planned)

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
- The pay page asks a new `?a=state` callback (signed offer, yes/no answer) while a Tron checkout is open,
  because Tron checkout windows do not message the page.
- Refunds: a Tron payment's **Refund** prepares the Tron refund and names the page to send it from;
  nothing is recorded as refunded. Base refunds unchanged.
- Gateway name `P2Flux (USDC, USDT)`; settings and pay-page texts name both coins.
- Upgrade: no database change; a Base-only install sends and records exactly what 1.1.0 did
  (`tests/upgrade.php`).
- Vendored SDK: sdk-php feat/tron (UNRELEASED, dd6eacd); `dev/vendor-sdk.sh --unreleased`,
  `dev/package.sh` refuses an unreleased copy. Re-vendor v0.17.0 before the release.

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
