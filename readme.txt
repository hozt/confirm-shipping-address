=== Confirm Shipping Address ===
Contributors: jeffreyhaug
Tags: woocommerce, shipping, address, google pay, apple pay, paypal, express checkout, confirmation
Requires at least: 6.0
Tested up to: 6.5
Requires PHP: 8.0
Stable tag: 1.3.2
WC requires at least: 8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Flags WooCommerce orders placed with express payment (Google Pay, Apple Pay, PayPal) for shipping-address confirmation.

== Description ==

When a customer pays with express payment (Google Pay, Apple Pay, PayPal, or another wallet), the shipping address is pulled from the wallet's saved data and may not reflect where the customer actually wants the order delivered.

**Confirm Shipping Address** automatically detects these orders and:

* Adds a prominent notice to the thank-you page with a link to confirm the address.
* Sends the customer a confirmation email with a secure, single-use link.
* Optionally asks for confirmation on every shipped order, not just wallet payments ("Confirm All Orders").
* Lets the customer confirm the address as-is, edit it, or flag it as incorrect.
* Shows an "Unverified" / "Flagged" / "Verified" pill in the WooCommerce order list.
* Shows a warning in the order edit screen when the address is unverified.
* Lets staff manually mark an order as verified.
* Adds a note to the order recording all address changes (before / after).
* Integrates with WooCommerce PDF Invoices & Packing Slips (WPO WCPDF).
* Fully HPOS-compatible (High-Performance Order Storage).

= Features =

* Secure token-based confirmation link (no login required for the customer).
* Editable list of payment-method markers — add your own gateway names.
* Contact-us URL setting for "flag as incorrect" flow.
* No data written to Stripe/gateway meta or payment tokens.
* Full uninstall cleanup (opt-in).

== Installation ==

1. Upload the `confirm-shipping-address` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **WooCommerce → Settings → Confirm Shipping Address** to configure.

== Configuration ==

All settings are under **WooCommerce → Settings → Confirm Shipping Address**.

* **Enable Plugin** — toggle the entire plugin on/off.
* **Confirm All Orders** — ask for confirmation on every order that ships, not only wallet payments. Applies to orders placed after it is turned on, once they reach Processing or On hold. Local pickup, virtual, admin-created and subscription renewal orders are skipped.
* **Send Confirmation Email** — send a standalone email when an order is flagged.
* **Contact Us URL** — where to redirect customers who flag their address.
* **Address Change Notification Email** — who is notified when a customer edits their address (defaults to the site admin email).
* **Delete Data on Uninstall** — remove all plugin data when the plugin is deleted (off by default).
* **Payment Method Markers** — one marker per line; case-insensitive substring match.

== Frequently Asked Questions ==

= Which payment methods are detected? =

By default: Google Pay, Apple Pay, GPay, Express Checkout, Payment Request, PayPal.
You can add or replace markers in the settings.

= Is it HPOS-compatible? =

Yes. All order data is read/written via WooCommerce CRUD methods. The plugin works with both classic post-meta storage and HPOS.

= What happens if a customer uses the confirmation link twice? =

The token is invalidated once the address is confirmed, so a second visit shows a friendly "already confirmed" message. Unused links expire after 30 days.

= Does this store customer payment data? =

No. The plugin only writes its own meta keys to orders. It never writes gateway, Stripe, or subscription data; it only reads the payment method to detect wallets and, when WooCommerce Subscriptions is active, checks whether an order is a renewal.

== Screenshots ==

1. Order list — status pills showing Unverified, Flagged, and Verified states.
2. Order edit screen — warning notice with "Mark as Verified" button.
3. Customer confirmation page — form with three action buttons.
4. Settings page under WooCommerce → Settings.

== Changelog ==

= 1.3.2 =
* The order page now reloads after the customer confirms or updates their address in the pop-up, so it shows the current address and the notice disappears.

= 1.3.1 =
* Fixed: with "Confirm All Orders" already on, the first order after updating could be skipped. The enable time is now recorded when the plugin loads.
* Scenario tests (WP-CLI) added under tests/; excluded from the distributable build via .distignore.

= 1.3.0 =
* New "Confirm All Orders" setting: ask for shipping-address confirmation on every shipped order, not just wallet payments. Applies only to orders placed after it is enabled, once they reach Processing or On hold; local pickup and virtual orders are skipped.
* Customer-facing text mentions express payment only on wallet orders.
* Subscription renewal orders and orders created in wp-admin are never flagged or emailed (staff can still flag one manually).
* Wallet-paid subscription renewals no longer restore an older saved shipping address over a recent change.
* Uninstall now also removes the address-change notification email option.

= 1.2.0 =
* Customer-facing messages now say "express payment" instead of naming Google Pay or Apple Pay.
* Block checkout (Store API) orders are now flagged and the saved shipping address is protected.
* Declared HPOS and Cart/Checkout Blocks compatibility.
* Fixed the HPOS order-list column hook and the admin notification email's order link.
* Flagging an address no longer invalidates the confirmation link; confirming clears the flag.
* Contact link now defaults to /help/contact/.
* Standalone confirmation page now hides the form after a successful confirm or save.

= 1.1.0 =
* Added "paypal" to the default payment-method markers, so PayPal Express Checkout orders (e.g. Payment Plugins' PayPal gateway) are flagged for address confirmation out of the box.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
If the Contact Us URL setting has a saved value it still takes precedence; clear it to use /help/contact/.

= 1.1.0 =
PayPal is now detected by default. If you previously customized Payment Method Markers, add "paypal" to your list manually if you want it included.

= 1.0.0 =
Initial release — no upgrade steps required.
