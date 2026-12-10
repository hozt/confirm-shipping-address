# Confirm Shipping Address

A WooCommerce plugin that asks customers to confirm their shipping address after checkout, for orders paid with express payment (Google Pay, Apple Pay, PayPal), and optionally for every shipped order.

Express-payment buttons fill in the shipping address from the customer's wallet, which is often an old or wrong address. This plugin flags those orders, emails the customer a secure link to confirm or fix the address, and shows staff which orders are still unverified before they ship.

## Features

- **Wallet detection:** flags orders whose payment method matches configurable markers (Google Pay, Apple Pay, GPay, Express Checkout, Payment Request, PayPal by default), with Stripe meta as a fallback signal.
- **Confirm All Orders (optional):** ask for confirmation on every order that ships, not just wallet payments.
- **Customer confirmation:** thank-you page notice and a standalone email with a single-use link (no login needed; expires after 30 days). The customer can confirm the address, edit it, or flag it as wrong.
- **Staff view:** Unverified / Flagged / Verified status in the order list, a warning on the order screen, "Mark as Verified" and manual "flag this order" buttons, and an order note recording every address change.
- **Address protection:** stops a wallet checkout from overwriting the customer's saved shipping address.
- **Emails and invoices:** adds a notice to WooCommerce order emails and to WooCommerce PDF Invoices & Packing Slips.
- **Compatibility:** HPOS (High-Performance Order Storage) and Cart/Checkout Blocks.

## Requirements

- WordPress 6.0+
- WooCommerce 8.0+
- PHP 8.0+
- Optional: WooCommerce Subscriptions (renewal orders are recognized and skipped)

## Installation

1. Download the latest release zip (or build one, see below).
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload the zip, or copy the `confirm-shipping-address` folder into `wp-content/plugins/`.
3. Activate **Confirm Shipping Address**.
4. Configure it under **WooCommerce → Settings → Confirm Shipping Address**.

On activation the plugin creates a "Confirm Shipping Address" page containing the `[csa_confirm_address]` shortcode, which is where the email link points.

## Settings

| Setting | What it does |
|---|---|
| Enable Plugin | Turns the whole plugin on or off. |
| Confirm All Orders | Flags every order that ships, not only wallet payments. Off by default. |
| Send Confirmation Email | Sends the customer an email with the confirmation link when an order is flagged. |
| Contact Us URL | Where customers are sent when they say the address is wrong (default `/help/contact/`). |
| Address Change Notification Email | Who is emailed when a customer edits their address (default: the site admin email). |
| Delete Data on Uninstall | Removes all plugin options, order meta and the confirmation page when the plugin is deleted. Off by default. |
| Payment Method Markers | One marker per line, matched case-insensitively against the payment method ID and title. Leave blank for the defaults. |

### Which orders get flagged

| Order | Flagged? |
|---|---|
| Wallet / express payment | Yes, at checkout |
| Any other order that ships, with **Confirm All Orders** on | Yes, once it reaches Processing or On hold, if it was placed after the setting was turned on |
| Declined or abandoned payment | No |
| Local pickup or virtual (no shipping) | No |
| Created in wp-admin | No (staff can flag it manually) |
| WooCommerce Subscriptions renewal | No (it reuses the subscription's address) |

## Developer hooks

| Hook | Type | Purpose |
|---|---|---|
| `csa_should_flag_order` | filter | `( bool $flag, WC_Order $order )`: override whether an order is flagged. |
| `csa_wallet_payment_method_markers` | filter | `( string[] $markers )`: change the wallet detection markers. |
| `csa_reason_text` | filter | `( string $text, WC_Order $order, string $context, bool $is_wallet )`: change the customer-facing explanation. |
| `csa_send_confirmation_email` | action | `( WC_Order $order )`: fired when the confirmation email should be sent. |

Example, never flag orders from one shipping country:

```php
add_filter( 'csa_should_flag_order', function ( $flag, $order ) {
	return 'CA' === $order->get_shipping_country() ? false : $flag;
}, 10, 2 );
```

## Tests

`tests/` contains WP-CLI scenario scripts that run against a real WooCommerce install. They create throwaway orders, capture mail instead of sending it, then clean up after themselves. They refuse to run unless the site's environment type is `local`, `development` or `staging`.

```sh
wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-flagging.php
wp eval-file wp-content/plugins/confirm-shipping-address/tests/test-renewals.php   # needs WooCommerce Subscriptions
```

See [tests/README.md](tests/README.md) for details.

## Building a release zip

`.distignore` lists what stays out of the release (tests, repository files). With [`wp dist-archive`](https://github.com/wp-cli/dist-archive-command):

```sh
wp dist-archive wp-content/plugins/confirm-shipping-address
```

Or with rsync and zip:

```sh
rsync -a --exclude-from=.distignore ./ /tmp/build/confirm-shipping-address/
(cd /tmp/build && zip -rq confirm-shipping-address.zip confirm-shipping-address)
```

## Changelog

See the changelog section of [readme.txt](readme.txt).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
