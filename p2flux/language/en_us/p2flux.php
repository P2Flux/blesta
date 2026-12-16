<?php
// Gateway
$lang['P2flux.name'] = 'P2Flux';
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
$lang['P2flux.refunds'] = 'Refunds are sent from your own wallet on the P2Flux refund page; Blesta cannot send them for you. USDT paid on Tron: Refund in Blesta gives a link to a refund page where your Tron wallet (TronLink) signs, then sends the full amount back; Blesta marks the payment refunded once P2Flux confirms the refund on chain. A duplicate payment (paid twice) is reported in the gateway log with its own refund page; it is never a Blesta payment. Charges collected by a subscription are refunded by hand to an address the client gives you.';

$lang['P2flux.!error.recipient.valid'] = 'Enter the Base wallet address that receives USDC (0x followed by 40 characters).';
$lang['P2flux.!error.tron_recipient.valid'] = 'Enter the Tron wallet address that receives USDT (T followed by 33 characters). Check it: this address fails the Tron checksum.';
$lang['P2flux.!error.networks.valid'] = 'Choose USDC on Base, USDT on Tron, or both.';
$lang['P2flux.!error.environment.valid'] = 'Choose Mainnet or the test networks.';
$lang['P2flux.!error.callback_base.valid'] = 'The callback base must be an https address ending in /callback/gw, or empty.';
$lang['P2flux.!error.start.stale'] = 'This payment page is out of date. Close this window, reload the invoice and pay from there.';
$lang['P2flux.paid_already'] = 'This invoice has already been paid with P2Flux. You can close this window.';
$lang['P2flux.unavailable'] = 'P2Flux payment is not available for this invoice. Please choose another payment method or contact us.';
$lang['P2flux.unavailable_tron_min'] = 'USDT on Tron takes payments from 1 USDT. Please choose another payment method for this invoice.';
$lang['P2flux.!error.refund.tron_page'] = 'Nothing has been refunded yet. A USDT refund on Tron is sent from your own Tron wallet: open %1$s within an hour, in a browser with TronLink and the Tron wallet that received the payment. Blesta marks this payment refunded by itself once P2Flux confirms the refund.';
$lang['P2flux.!error.refund.done'] = 'This payment has already been refunded with P2Flux.';
$lang['P2flux.!error.refund.full_only'] = 'Only the full amount of this payment can be refunded here. For part of it, send the USDT from your Tron wallet and record the refund by hand. Nothing was sent or recorded.';
$lang['P2flux.!error.refund.tron_manual'] = 'Blesta cannot send this refund: it is a USDT transfer from your own Tron wallet. Send it by hand to an address the client gives you. Blesta has recorded no refund.';
$lang['P2flux.!error.start.config'] = 'This payment cannot be created. Please contact us.';
$lang['P2flux.!error.start.unavailable'] = 'The payment service is unreachable right now. Please try again in a minute.';

// Tron refund page (admin)
$lang['P2flux.refund.title'] = 'Refund a USDT payment on Tron';
$lang['P2flux.refund.amount'] = 'Refund: %1$s USDT, the full payment, back to the wallet that paid.';
$lang['P2flux.refund.payment'] = 'Payment:';
$lang['P2flux.refund.wallet'] = 'Sent from your Tron wallet:';
$lang['P2flux.refund.steps'] = 'Use a browser with TronLink and this wallet. First sign a message (it moves nothing and approves nothing); P2Flux then prepares the refund, and its refund page sends the USDT from your wallet. TronLink pays the network fee in TRX.';
$lang['P2flux.refund.sign'] = 'Sign with TronLink and prepare the refund';
$lang['P2flux.refund.open'] = 'Open the refund page and send';
$lang['P2flux.refund.paste'] = 'Already sent the refund from this wallet? Its transaction id:';
$lang['P2flux.refund.check'] = 'Check and record';
$lang['P2flux.refund.tronlink'] = 'TronLink was not found or is locked. Unlock it in this browser and try again.';
$lang['P2flux.refund.wrong_wallet'] = 'TronLink is on another wallet. Switch it to the wallet shown above and try again.';
$lang['P2flux.refund.not_signed'] = 'The message was not signed. Nothing was sent.';
$lang['P2flux.refund.preparing'] = 'Preparing the refund with P2Flux…';
$lang['P2flux.refund.ready'] = 'Ready. Open the refund page and send the refund from TronLink. Keep this page open: it records the refund once it is confirmed.';
$lang['P2flux.refund.checking'] = 'Checking the refund with P2Flux…';
$lang['P2flux.refund.confirming'] = 'The refund is being confirmed on Tron. Keep this page open; do not send it again.';
$lang['P2flux.refund.recorded'] = 'Refund confirmed. The payment is marked refunded in Blesta.';
$lang['P2flux.refund.mismatch'] = 'P2Flux could not match this transaction to a refund of this payment, so nothing was recorded. Check the transaction id; if the refund was only just sent, check again in a minute.';
$lang['P2flux.refund.signature'] = 'P2Flux did not accept the signature. Nothing was sent. Sign again with the wallet that received the payment.';
$lang['P2flux.refund.expired'] = 'This refund link has expired or is not valid. Use Refund on the transaction in Blesta again.';
$lang['P2flux.refund.open_already'] = 'A refund of this payment was prepared at %1$s and may still be sent. Finish it in its window, or paste its transaction id below. A new refund can be prepared after %2$s.';
$lang['P2flux.refund.in_progress'] = 'P2Flux already has an open refund of %1$s %2$s for this payment (%3$s). Nothing new was prepared and nothing was sent: never send another. Once that refund is sent, paste its transaction id below.';
$lang['P2flux.refund.in_progress_reserved'] = 'a refund page is sending it';
$lang['P2flux.refund.in_progress_until'] = 'open until %1$s';
$lang['P2flux.refund.in_progress_tx'] = 'its transfer %1$s was already seen';
$lang['P2flux.refund.dup_title'] = 'Refund a duplicate payment';
$lang['P2flux.refund.dup_amount'] = 'Refund: %1$s %2$s, the duplicate payment in full, back to the wallet that paid. The invoice stays paid by its first payment.';
$lang['P2flux.refund.wallet_base'] = 'Sent from your Base wallet:';
$lang['P2flux.refund.steps_base'] = 'Use a browser with the Base wallet shown above (MetaMask or similar). First sign a message (it moves nothing and approves nothing); P2Flux then prepares the refund, and its refund page sends the USDC from that wallet.';
$lang['P2flux.refund.sign_base'] = 'Sign with your Base wallet and prepare the refund';
$lang['P2flux.refund.no_base_wallet'] = 'No Base wallet was found in this browser, or it is locked. Unlock it and try again.';
$lang['P2flux.refund.wrong_wallet_base'] = 'Your wallet is on another account. Switch it to the wallet shown above and try again.';
$lang['P2flux.refund.by_hand'] = 'P2Flux cannot refund this payment automatically yet. Nothing was sent. Refund it from your own wallet to the wallet that paid.';
$lang['P2flux.refund.dup_recorded'] = 'Refund confirmed and recorded on this duplicate (Logs, Gateway). Nothing changes in Blesta: the duplicate was never a Blesta payment.';
$lang['P2flux.refund.still_pending'] = 'The refund is still not confirmed. Check again later with the same transaction id; do not send it again.';
$lang['P2flux.refund.failed'] = 'P2Flux could not do this right now. Nothing was sent; try again in a minute.';

// Pay page
$lang['P2flux.pay'] = 'Pay with USDC';
$lang['P2flux.pay_tron'] = 'Pay with USDT (Tron)';
$lang['P2flux.pay_both'] = 'Pay with USDC or USDT';
$lang['P2flux.subscribe'] = 'Pay automatically %1$s with USDC';
$lang['P2flux.subscribe_base'] = 'Pay automatically %1$s with USDC (Base)';
$lang['P2flux.subscribe_tron'] = 'Pay automatically %1$s with USDT (Tron)';
$lang['P2flux.tron_note'] = 'USDT on Tron: pay from TronLink or another Tron wallet. The payment window shows the network fee before you pay; it may need a little TRX. An automatic payment also covers each renewal\'s network fee in USDT, never more than the maximum you approve.';
$lang['P2flux.tron_closed'] = 'If you paid, this page updates as soon as the payment is confirmed.';
$lang['P2flux.subscribed'] = 'Automatic payment is already active for this service. You can still pay this invoice once now; if the automatic payment also collects it, that payment becomes credit on your account.';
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
