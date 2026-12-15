<?php
// Gateway
$lang['P2flux.name'] = 'P2Flux (USDC, USDT)';
$lang['P2flux.description'] = 'USDC on Base and USDT on Tron: payments and subscriptions, paid straight to your wallet. P2Flux never holds the money.';

// Settings
$lang['P2flux.networks'] = 'Accept';
$lang['P2flux.networks.base'] = 'USDC on Base';
$lang['P2flux.networks.tron'] = 'USDT on Tron';
$lang['P2flux.networks.both'] = 'USDC on Base and USDT on Tron (the client chooses)';
$lang['P2flux.recipient'] = 'Your wallet address';
$lang['P2flux.recipient_note'] = 'The Base wallet that receives every USDC payment (0x followed by 40 characters). Payments go straight to it. Not needed for USDT on Tron only.';
$lang['P2flux.tron_recipient'] = 'Your Tron wallet address';
$lang['P2flux.tron_recipient_note'] = 'The Tron wallet that receives every USDT payment (T followed by 33 characters). Payments go straight to it. Not needed for USDC on Base only.';
$lang['P2flux.environment'] = 'Network';
$lang['P2flux.environment.live'] = 'Mainnet (real money: Base, Tron)';
$lang['P2flux.environment.test'] = 'Test networks (Base Sepolia, Tron Nile: no real money)';
$lang['P2flux.gas_mode'] = 'Buyers can pay without ETH';
$lang['P2flux.gas_mode_note'] = 'Buyers pay the network cost in USDC; a fixed 0.10 USDC per payment comes out of your amount. One-time USDC payments only.';
$lang['P2flux.subscriptions'] = 'Offer automatic payment for recurring services';
$lang['P2flux.subscriptions_note'] = 'The client approves once in their wallet; P2Flux then collects each period, on the network the client chose, and Blesta records it as a payment, applied to the renewal invoice.';
$lang['P2flux.callback_base'] = 'Public callback base URL (optional)';
$lang['P2flux.callback_base_note'] = 'Only if Blesta is behind a proxy or tunnel: the public https address that ends in /callback/gw. Leave empty otherwise.';
$lang['P2flux.callback_url'] = 'Callback address (P2Flux sends confirmations here; it must be reachable over https)';
$lang['P2flux.test_mode'] = 'Test mode: payments use Base Sepolia and Tron Nile and move no real money.';
$lang['P2flux.refunds'] = 'Refunds are sent from your own wallet on the P2Flux refund page; Blesta cannot send them for you. For a USDT payment on Tron, Refund in Blesta prepares that page for you (Blesta still records no refund). Charges collected by a subscription are refunded by hand to an address the client gives you.';

$lang['P2flux.!error.recipient.valid'] = 'Enter the Base wallet address that receives USDC (0x followed by 40 characters).';
$lang['P2flux.!error.tron_recipient.valid'] = 'Enter the Tron wallet address that receives USDT (T followed by 33 characters). Check it: this address fails the Tron checksum.';
$lang['P2flux.!error.networks.valid'] = 'Choose USDC on Base, USDT on Tron, or both.';
$lang['P2flux.!error.environment.valid'] = 'Choose Mainnet or the test networks.';
$lang['P2flux.!error.callback_base.valid'] = 'The callback base must be an https address ending in /callback/gw, or empty.';
$lang['P2flux.!error.start.stale'] = 'This payment page is out of date. Close this window, reload the invoice and pay from there.';
$lang['P2flux.paid_already'] = 'This invoice has already been paid with P2Flux. You can close this window.';
$lang['P2flux.unavailable'] = 'USDC payment is not available for this invoice. Please choose another payment method or contact us.';
$lang['P2flux.unavailable_tron_min'] = 'USDT on Tron takes payments from 1 USDT. Please choose another payment method for this invoice.';
$lang['P2flux.!error.refund.tron_page'] = 'Blesta cannot send this refund: it is a USDT transfer from your own Tron wallet. Open %1$s now (it works for a short time), connect the Tron wallet that received the payment and send it there. Blesta has recorded no refund: mark it once the transfer is confirmed.';
$lang['P2flux.!error.refund.tron_manual'] = 'Blesta cannot send this refund: it is a USDT transfer from your own Tron wallet. Send it by hand to an address the client gives you. Blesta has recorded no refund.';
$lang['P2flux.!error.refund.failed'] = 'P2Flux could not prepare this refund (%1$s). Nothing was sent or recorded.';
$lang['P2flux.!error.start.config'] = 'This payment cannot be created. Please contact us.';
$lang['P2flux.!error.start.unavailable'] = 'The payment service is unreachable right now. Please try again in a minute.';

// Pay page
$lang['P2flux.pay'] = 'Pay with USDC';
$lang['P2flux.pay_tron'] = 'Pay with USDT (Tron)';
$lang['P2flux.pay_both'] = 'Pay with USDC or USDT';
$lang['P2flux.subscribe'] = 'Pay automatically %1$s with USDC';
$lang['P2flux.subscribe_base'] = 'Pay automatically %1$s with USDC (Base)';
$lang['P2flux.subscribe_tron'] = 'Pay automatically %1$s with USDT (Tron)';
$lang['P2flux.tron_note'] = 'USDT on Tron: pay from TronLink or another Tron wallet. The payment window shows the network fee before you pay; it may need a little TRX. An automatic payment also covers each renewal\'s network fee in USDT, never more than the maximum you approve.';
$lang['P2flux.tron_closed'] = 'If you paid, this page updates as soon as the payment is confirmed.';
$lang['P2flux.subscribe_note'] = 'You approve once in your wallet; each payment then goes to us automatically. You can stop it at any time from the payment page.';
$lang['P2flux.waiting'] = 'Complete the payment in the P2Flux window…';
$lang['P2flux.confirming'] = 'Your payment has been sent and is being confirmed. Do not pay again.';
$lang['P2flux.popup_blocked'] = 'Allow pop-ups for this page, or use the button again.';
$lang['P2flux.test_notice'] = 'Test mode: no real money moves.';

$lang['P2flux.every.day'] = 'every day';
$lang['P2flux.every.days'] = 'every %1$s days';
$lang['P2flux.every.week'] = 'every week';
$lang['P2flux.every.weeks'] = 'every %1$s weeks';
$lang['P2flux.every.month'] = 'every month';
$lang['P2flux.every.months'] = 'every %1$s months';
$lang['P2flux.every.year'] = 'every year';
$lang['P2flux.every.years'] = 'every %1$s years';
