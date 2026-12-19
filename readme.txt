=== VEXPay Gateway for WooCommerce ===
Contributors: tinhochu
Tags: woocommerce, payments, venezuela, c2p, pago movil
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Venezuela C2P, Pago Móvil and card (VPOS) payments in WooCommerce via the VEXPay payment gateway.

== Description ==

VEXPay Gateway for WooCommerce lets Venezuelan shoppers pay with **C2P** (bank OTP / token) or a **Visa/Mastercard/Maestro card** through [VEXPay](https://vexpay.app/?utm_source=wp-repo&utm_medium=link&utm_campaign=readme).

= Features =

* C2P checkout: cédula/RIF, phone, bank, then OTP confirmation
* Card checkout (VPOS): a second, independent payment method that shares the same API key
* Pago Móvil checkout: redirects to VEXPay's hosted Pago Móvil page; the buyer can pay in several transfers and the order stays On hold until the rest arrives
* USDT checkout: redirects to VEXPay's hosted USDT page (shown only when USDT is enabled on your VEXPay account)
* **Test connection** button — verify API key and reachability from the shop
* Live and Test API keys (VEXPay twin environments)
* Signed webhooks for payment status reconciliation
* Full C2P reverse mapped to WooCommerce refunds
* Classic checkout and Cart & Checkout Blocks support
* Optional BCV VES amount display (settlement uses VEXPay BCV rate)

= Requirements =

* WordPress 6.0+
* WooCommerce 8.0+
* PHP 8.1+
* A VEXPay merchant account and API key

You configure your own API keys from the VEXPay dashboard. This plugin does not include paid locks or trial restrictions; VEXPay is a paid payment service (serviceware).

= Getting started =

1. Install and activate WooCommerce.
2. Install and activate this plugin.
3. Go to **WooCommerce → Settings → Payments → VEXPay**.
4. Turn on **Test mode** and paste your **Test** API key from the VEXPay dashboard.
5. Click **Test connection** (banks + BCV rate), enable the gateway, then save.
6. Place a test order. In Test mode, use the sandbox OTP from the VEXPay Portal — not a real bank app.
7. For webhooks, your store must be reachable by VEXPay (`…/wc-api/vexpay_webhook`). Local sites need a public URL or tunnel.

Developer docs and E2E checklist: https://github.com/chuventures/woo-vexpay-gateway

= Marketplace =

For marketplaces whose products belong to different comercios (sellers). Turn on **Marketplace splits** under **WooCommerce → Settings → Payments → VEXPay** (off by default; while off, nothing changes). One customer payment (one OTP, one card charge) is then split between the comercios in the cart and you.

* Map each product (or variation) to a VEX Pay comercio with the **Comercio (VEX Pay)** field, which lists your active comercios (cached 10 minutes, with a refresh link).
* A comercio's share is its lines' totals after coupons plus tax. Shipping, fees and unmapped items stay with the marketplace. Débito shares are converted to VES with the order's quote and rounded down to 0.01; card shares are sent in USD. At most 10 comercios per order.
* The **VEX Pay split** box on the order screen shows each comercio's share and, once VEX Pay reports the payment, its commission, VEX Pay fee and net.
* USDT is hidden for carts with comercio items (USDT payments cannot be split).
* If VEX Pay refuses the split (e.g. an inactive comercio), the customer is sent back to checkout with "Este pedido no se puede pagar en este momento. Intenta de nuevo o contacta a la tienda." (filter: `vexpay_split_refusal_message`), no money is taken, and the order gets a note. The payment is never retried without splits.

Custom comercio systems can create comercios with `vexpay_upsert_merchant()` and map items with filters instead of the product field:

    add_action( 'my_comercio_saved', function ( $comercio ) {
        $merchant_id = vexpay_upsert_merchant( array(
            'external_ref'            => (string) $comercio->id, // your comercio id
            'name'                    => $comercio->name,
            'identification'          => $comercio->rif,         // V/E+8 or J/G+9 digits
            'contact_email'           => $comercio->email,
            'contact_phone'           => $comercio->phone,
            'bank_code'               => $comercio->bank_code,   // Pago Móvil payout account
            'phone'                   => $comercio->pago_movil_phone,
            'application_fee_percent' => 20,                     // your commission
            'auto_payout'             => true,
        ) );
        if ( ! is_wp_error( $merchant_id ) ) {
            update_post_meta( $comercio->id, '_vexpay_merchant_id', $merchant_id );
        }
    } );

    function my_vexpay_merchant_for_product( $product_id ) {
        $comercio_id = get_post_meta( $product_id, '_my_comercio_id', true );
        return $comercio_id ? (string) get_post_meta( $comercio_id, '_vexpay_merchant_id', true ) : '';
    }
    add_filter( 'vexpay_line_item_merchant_id', function ( $merchant_id, $item, $order ) {
        return my_vexpay_merchant_for_product( $item->get_product_id() ) ?: $merchant_id;
    }, 10, 3 );
    add_filter( 'vexpay_cart_item_merchant_id', function ( $merchant_id, $cart_item, $product ) {
        return my_vexpay_merchant_for_product( $cart_item['product_id'] ) ?: $merchant_id;
    }, 10, 3 );

The `vexpay_order_splits( $splits, $order, $method )` filter can change the final shares, for example to set `applicationFeePercent` per comercio. The `vexpay_split_refusal_message( $message, $order )` filter changes the message buyers see when a split is refused:

    add_filter( 'vexpay_split_refusal_message', function ( $message, $order ) {
        return 'Este plan no está disponible para pago en este momento';
    }, 10, 2 );

 A new or changed Pago Móvil payout account must be verified with the two micro-deposit amounts before the comercio is paid out.

== Installation ==

1. Upload the `vexpay-gateway-for-woocommerce` folder to `/wp-content/plugins/`, or install the zip via **Plugins → Add New**.
2. Activate the plugin.
3. Configure under **WooCommerce → Settings → Payments → VEXPay**.

== Frequently Asked Questions ==

= Where do I get an API key? =

From your VEXPay dashboard (Live and Test twins). Never put API keys in theme code or the browser.

= Does the plugin send SMS OTP? =

No. The customer obtains the OTP/token from their banking app (or sandbox OTP in Test mode). Your store collects the token and VEXPay executes the charge.

= Are partial refunds supported? =

v1 maps a WooCommerce refund to a full VEXPay C2P reverse of the original payment. Partial refunds are not supported.

= Which currencies are supported? =

Orders should be in USD (or your store currency converted to the USD amount sent to VEXPay). VEXPay settles in VES using the official BCV rate.

== External services ==

This plugin connects to the VEXPay API (https://api.vexpay.app), a paid Venezuelan payment-processing service, to authorize, confirm (OTP), and refund C2P/Débito Inmediato payments. It is required for the plugin's core function: without it, no payments can be processed.

The following data is sent to VEXPay:

* When a customer checks out: order amount and currency, and the debtor's payer details entered at checkout (cédula/RIF, phone number, and issuing bank) — needed to initiate the C2P charge.
* When a customer confirms payment: the OTP/token they received from their own banking app.
* When a merchant clicks "Test connection" in the gateway settings: the store's configured VEXPay API key, to verify it is valid and reachable.
* When an order is refunded: the original payment reference, to request a reverse.
* Marketplace splits only (off by default): the comercio (VEX Pay merchant) id and share amount of each comercio in the order, sent with the payment; the list of your comercios is read when staff edit a product; and `vexpay_upsert_merchant()` sends the comercio details your store passes to it (name, cédula/RIF, contact email and phone, Pago Móvil bank and phone, commission).
* VEXPay also calls back to this site's webhook endpoint with signed payment-status updates.

No data is sent unless a customer actively submits the checkout/OTP form, a merchant explicitly tests the connection, or a refund is triggered by store staff.

VEXPay Terms of Service: https://docs.vexpay.app/es/terms?utm_source=wp-repo&utm_medium=link&utm_campaign=readme-legal
VEXPay Privacy Policy: https://docs.vexpay.app/es/privacy?utm_source=wp-repo&utm_medium=link&utm_campaign=readme-legal

This plugin also loads the "IBM Plex Sans" and "Outfit" web fonts from Google Fonts (fonts.googleapis.com / fonts.gstatic.com) on the checkout and OTP confirmation pages, for consistent typography. Loading these fonts causes the visitor's browser to make a direct request to Google, which transmits their IP address to Google.
Google Fonts: [Google Fonts Terms of Service](https://developers.google.com/fonts/faq), [Google Privacy Policy](https://policies.google.com/privacy)

== Screenshots ==

1. Gateway settings (API keys and test mode)
2. Checkout C2P fields
3. OTP confirmation step

== Changelog ==

= 1.6.2 =
* Fix: two WooCommerce stores connected to the same VEX Pay account could act on each other's orders. Both called their order 42 `wc_order_42`, so a payment for one store's order 42 could mark the other store's order 42 paid, failed or refunded. Each store now adds its own short id to new order references (`wc_order_42_<id>`), and every webhook and status check is applied only when its payment or checkout matches the one the plugin saved on the order. An event for another store's order is answered with 200 and `"ignored":"not_this_store"` (so VEX Pay doesn't retry it) and logged when debug logging is on.
* Orders created before 1.6.2 keep working: they are matched by the payment and checkout ids saved on them.
* Fix: after a failed débito inmediato, a new try no longer checks the status of the earlier payment while the buyer enters the new code.

= 1.6.1 =
* Fix: débito inmediato orders failed with "Select your bank" even after the buyer picked one. The bank picker sat inside a paragraph, which browsers split apart, so the chosen bank never reached the order.
* Fix: on themes that style every button (Hello Elementor and other Elementor kits), the bank picker lost its layout: uppercase text and a stray bar under the bank name.
* Tweak: cédula, phone and bank take one row each when the payment box is wide enough, without the large gaps themes added between them.
* New: "Checkout language" setting (Same as the site, Spanish or English). The plugin now loads its own Spanish and English translations; any Spanish site language uses Spanish. Before, most Spanish stores saw English.
* Tweak: when an order is below your VEX Pay minimum, Pago Móvil and USDT say so (with the minimum) instead of "not available right now".

= 1.6.0 =
* Change: Webhooks follow the VEX Pay store-plugin rules every VEX Pay store plugin shares. The plugin checks the timestamped VexPay-Signature header (an event older than 5 minutes is refused, so a copied event can't be replayed) instead of the older sha256= header, and answers 200 to a payment that belongs to another integration or store, so VEX Pay doesn't retry it. Answers are JSON.
* Fix: An underpaid Débito inmediato or Pago Móvil payment puts the order On hold with a note instead of marking it paid (USDT already did).
* Fix: A payment that arrives after you cancelled the order no longer reopens it as paid; the order stays cancelled with a note to fulfil it or refund the buyer.
* Fix: A reversal of a payment that never completed no longer marks the order Refunded.
* Fix: A failed USDT try while the buyer's checkout is still open no longer fails the order: the buyer can still pay. The order fails when the checkout expires.
* Dev: `composer test` runs every case of the VEX Pay store-plugin contract 1.1.0.
* Tweak: The plugin URI points to the WooCommerce page on vexpay.app.

= 1.5.1 =
* Tweak: The translation template and the author and plugin URIs point to vexpay.app.
* Tweak: The VEX Pay logo on the checkout and settings pages uses the current VEX Purple wordmark.

= 1.5.0 =
* New: VEX Pay Pago Móvil refund requests. A buyer who paid part of an order and won't finish can ask for the money back on the VEX Pay checkout page. The order is cancelled with a note telling you to approve or decline the refund in your VEX Pay portal (Devoluciones), and each step (requested, approved, sent with its bank reference, declined) adds an order note. The plugin subscribes to the new payment.refund_requested and payment.refund_updated webhooks; save the settings once to update the webhook.

= 1.4.2 =
* Fix: VEX Pay Débito inmediato never moves a paid order back. A late or retried webhook (a pending event after the payment, or the buyer's earlier failed attempt) used to put a paid order On hold or mark it Failed; a refunded order is no longer paid again either. Pago Móvil and USDT orders already worked this way.

= 1.4.1 =
* Tweak: Requests to VEX Pay carry a `VexPay-Client` header with the plugin and PHP versions, so VEX Pay can see which plugin versions are in use. It holds no store or customer data.

= 1.4.0 =
* New: VEX Pay — Pago Móvil, a payment gateway (off by default) that redirects the buyer to VEX Pay's hosted Pago Móvil page. It shares the API key, Sandbox toggle and webhook secret of VEX Pay Débito inmediato; Pago Móvil must be enabled on your VEX Pay account. Classic checkout and Cart & Checkout Blocks support.
* New: A buyer can pay one order in several Pago Móviles. When part of the money arrives, the order goes On hold with a note of what was received and what is missing. It is paid when the rest arrives, with each bank reference noted. If the rest never arrives, the order is cancelled and VEX Pay support refunds the buyer.
* Tweak: WooCommerce's "Hold stock" no longer cancels a Pago Móvil order while the buyer can still pay; the settlement poller also checks Pago Móvil orders in case a webhook is missed.

= 1.3.0 =
* New: Marketplace mode (off by default). A store that sells for several VEX Pay comercios can split one débito or card payment between them: each product is linked to a comercio, and VEX Pay credits each comercio its share minus your commission. Developers can use the `vexpay_line_item_merchant_id`, `vexpay_cart_item_merchant_id`, `vexpay_order_splits` and `vexpay_split_refusal_message` filters and the `vexpay_upsert_merchant()` helper.
* Tweak: When marketplace mode is on and the cart has a comercio's product, USDT is not offered for that order.
* Tweak: The order screen shows each comercio's share, commission, fee and net.

= 1.2.2 =
* Tweak: The plugin talks to VEX Pay at its new address, https://api.vexpay.app. Links to VEX Pay, its terms and its privacy policy point at vexpay.app.

= 1.2.1 =
* Tweak: Tested up to WordPress 7.1 and WooCommerce 11.2.

= 1.2.0 =
* New: VEXPay — USDT, a third payment gateway that redirects the buyer to VEXPay's hosted USDT checkout (deposit address on the network they choose). Shown only when USDT is enabled on your VEXPay account; sales settle to your VEXPay USDT balance. Orders complete from the `payment.completed` webhook; an underpaid transfer puts the order on hold instead. Shares the API key and Sandbox toggle of VEXPay Débito inmediato. Classic checkout and Cart & Checkout Blocks support.

= 1.1.0 =
* New: VEXPay — Tarjeta, a second payment gateway for Visa/Mastercard/Maestro charges via VEXPay VPOS. Shares the API key and Sandbox toggle already configured for VEXPay Débito inmediato. Classic checkout and Cart & Checkout Blocks support.

= 1.0.0 =
* Initial release: C2P intent + OTP, webhooks, refunds, Blocks support.

== Upgrade Notice ==

= 1.6.2 =
Important if two stores share one VEX Pay account: a store now only acts on payments it created. No settings change.

= 1.6.1 =
Fixes débito inmediato orders failing with "Select your bank", the bank picker layout on Elementor themes, and adds a Checkout language setting.

= 1.6.0 =
Webhooks use the timestamped VexPay-Signature header and the shared VEX Pay store-plugin rules: underpaid and paid-after-cancel orders are flagged instead of paid. No settings change.

= 1.5.1 =
Small update: translation template and links point to vexpay.app; current VEX Pay logo. No settings change.

= 1.5.0 =
Pago Móvil refund requests: order notes for each step. Save the VEX Pay settings once after updating so the webhook gets the new events.

= 1.4.2 =
Recommended: a late VEX Pay webhook can no longer put a paid card order back On hold or Failed.

= 1.4.1 =
Small update: identifies the plugin version to VEX Pay. No settings change.

= 1.4.0 =
Adds an optional Pago Móvil payment method, including orders paid in several transfers. It is off by default: nothing changes for your store unless you turn it on.

= 1.3.0 =
Adds an optional marketplace mode to split payments between VEX Pay comercios. It is off by default: nothing changes for your store unless you turn it on.

= 1.2.2 =
VEX Pay moved to vexpay.app. Nothing to configure: your API keys and webhooks keep working.

= 1.2.1 =
Compatibility update for WordPress 7.1 and WooCommerce 11.2.

= 1.2.0 =
Adds a USDT payment option (VEXPay hosted checkout), shown when USDT is enabled on your VEXPay account.

= 1.1.0 =
Adds a card (VPOS) payment option alongside Débito inmediato.

= 1.0.0 =
Initial public release.
