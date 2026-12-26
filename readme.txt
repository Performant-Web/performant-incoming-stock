=== Performant Incoming Stock ===
Tags: incoming stock, expected date, backorder, inventory, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Record a shipment on its way. Sold-out products show "expected on" its date, and receiving the shipment adds the stock.

== Description ==

Performant Incoming Stock is in development and not yet released.

* Record a shipment: supplier name, expected date, products and quantities.
* Shoppers see "Expected on <date>" on a sold-out product while an open shipment has a future date.
* Receiving a shipment adds what arrived to stock, with WooCommerce's own stock increase.
* Cancel a shipment, or delete it if nothing has been received.

== Privacy ==

Performant Incoming Stock stores no personal data. It keeps a list of incoming shipments (a supplier's business name, an expected date, products and quantities) and shows shoppers the date a sold-out product is expected. It sets no cookies, sends no email and makes no request to any other site.

== External services ==

This plugin connects to no external services.

== Changelog ==

= 0.1.0 =
* In development.
* Requires WooCommerce 11.2 or later. If WooCommerce is missing or too old, the plugin does nothing and says so on the Plugins screen.
* WP-CLI: `wp performant-incoming list` prints the shipments (read-only; `--status`, `--fields`, `--format`).
* Deactivating clears the pages that showed an expected date; deleting the plugin removes its tables, options and scheduled actions, unless "Keep shipments and the event log when the plugin is deleted" is ticked on WooCommerce → Incoming Stock.
* A status header (green, amber or red, with the cause and the fix) at the top of WooCommerce → Incoming Stock, a Site Health test for the daily job, and a Copy diagnostics box to paste into a support request.
* A privacy-policy suggestion under Settings → Privacy. The plugin stores no personal data and connects to no external services.
