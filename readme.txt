=== Performant Incoming Stock ===
Contributors: performantweb
Tags: incoming stock, expected date, backorder, inventory, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Record a shipment on its way. Sold-out products show "expected on" its date, and receiving the shipment adds the stock.

== Description ==

Performant Incoming Stock keeps a record of stock that is on its way from a supplier. While a sold-out product has an open shipment with a date today or later, shoppers see "Expected on <date>" on its product page. When the shipment arrives, you receive it and the stock goes up.

* Record a shipment: supplier name, expected date, products and quantities.
* Shoppers see "Expected on <date>" on a sold-out product (out of stock or on backorder) while an open shipment has a date today or later.
* Receiving a shipment adds what arrived to stock, using WooCommerce's own stock increase. A product that does not manage stock is marked received, and its stock is not changed.
* A reorder report lists products at or below their reorder point (or the low stock threshold) with incoming stock and a suggested quantity to order.
* Cancel a shipment, or delete it if nothing has been received.
* Apply a received shipment's landed cost (unit cost plus a share of freight, duty and fees) to WooCommerce's Cost of Goods Sold field, after a preview of the old and new cost per product. Needs Cost of Goods Sold turned on in WooCommerce.

== Privacy ==

Performant Incoming Stock stores no personal data. It keeps a list of incoming shipments (a supplier's business name, an expected date, products and quantities) and shows shoppers the date a sold-out product is expected. It sets no cookies, sends no email and makes no request to any other site.

== External services ==

This plugin connects to no external services.

== Changelog ==

= Unreleased =
* Reorder point, lead time (days) and target stock level on each stock-managed product and variation, in the Inventory tab. They are removed when the plugin is deleted, unless "Keep data" is ticked.
* Reorder report under WooCommerce → Incoming Stock: products at or below their reorder point (or low stock threshold), paged, with stock, incoming and a suggested quantity.
* "Download CSV" on the reorder report: every listed product, not only the current page. Text cells that spreadsheets could read as formulas are neutralised. The file goes to your browser only.
* Apply landed cost: preview old and new cost per product, confirm, and WooCommerce's cost field is written once per line.
* Fix: the landed cost preview no longer says "None" for a product's current cost while Cost of Goods Sold is off; it shows a dash. The same goes for the weighted average: while Cost of Goods Sold is off it is listed with the dash and cannot be chosen.

= 0.1.0 =
* First release. Requires WooCommerce 11.2 or later. If WooCommerce is missing or too old, the plugin does nothing and says so on the Plugins screen.
* Record a shipment under WooCommerce → Incoming Stock: supplier, expected date, products and quantities. Edit an open shipment's date or quantities, cancel it, or delete it if nothing has been received.
* Receive a whole shipment or part of it. The confirm page says how much will be added to each product's stock, and a double submit adds it once.
* Shoppers see "Expected on <date>" on a sold-out product while an open shipment has a date today or later. The product's page is refreshed when a shipment changes and when a date passes.
* Beside each line, the shipment screen says what receiving will do for that product, including products that do not manage stock and variations.
* Enter a unit cost per line, and freight, duty and fees for the shipment, with how to split them (by value, quantity or weight). Costs can still be changed after a shipment is received. Nothing is written to your products yet.
* WP-CLI: `wp performant-incoming list` prints the shipments (read-only; `--status`, `--fields`, `--format`).
* A status header (green, amber or red, with the cause and the fix) at the top of WooCommerce → Incoming Stock, a Site Health test for the daily job, and a Copy diagnostics box to paste into a support request.
* Deactivating stops the daily job and clears the cached product pages that showed an expected date. Your shipments are kept.
* Deleting the plugin removes its tables, options, transients and scheduled jobs, unless "Keep shipments and the event log when the plugin is deleted" is ticked at the foot of WooCommerce → Incoming Stock (shown to users who can delete plugins). Stock already added to products stays.
* A privacy-policy suggestion under Settings → Privacy. The plugin stores no personal data and connects to no external services.
