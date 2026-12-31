# SPEC: Performant Incoming Stock

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-incoming-stock` (free on WordPress.org when the research checked it, 2026-12-25; recheck before submission) |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce: the current release and the one before it (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-incoming-stock.md` (figures of 2026-12-25); the next versions in §7 come from `research/performant-landed-cost.md` and `research/performant-reorder-report.md` |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfinc_` (options, hooks, tables, meta, form fields); namespace `Performant\IncomingStock`; CLI `wp performant-incoming`; no REST routes in v0.1 (the screens post to `admin-post.php`) |

## 1. One-liner

Record a shipment on its way. Sold-out products show "expected on" its date, and receiving the shipment adds the stock.

(116 characters.)

## 2. The problem and who has it

A store whose goods arrive by container or pallet knows a shipment is coming, but WooCommerce has nowhere to say so. Shoppers ask "when is it back?", the owner answers by email, and when the goods land the owner types new stock numbers by hand, which overwrites any sale made in between.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Shop owner who imports | Write down what is on the way and when, and have shoppers see it | The date on the product page is right, and goes away when it is no longer true |
| Shop owner or stock clerk | Add the arrived goods to stock without a spreadsheet | One click adds exactly the quantity that arrived, never more, never an overwrite |
| Shopper | Know whether to wait | A date, or nothing. Never a date that has already gone by |

## 3. Evidence: the pains we fix

Direct forum counts were not obtained (research file, Open questions). The need rests on installs of the suites that hold inbound stock, and on the one complaint pattern the research found: a big stock screen failing on a real catalogue.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Shows only half my products" (a stock suite's screen) | [topic](https://wordpress.org/support/topic/shows-only-half-my-products/) | One small screen of shipments, paged, not a table of the whole catalogue (§10 budget; large fixture test) |
| P2 | "sorting broken" (the same suite) | [topic](https://wordpress.org/support/topic/sorting-broken-3/) | Sort only by date and status, tested on 2,000 shipments (T-P2) |
| P3 | Stock typed by hand on arrival overwrites a sale made in between (the reason WooCommerce has an increase function) | [WooCommerce `wc_update_product_stock`](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/wc-stock-functions.php) | Receive only ever increases, once per click (F3, Must never 1) |
| P4 | A stale "expected" date on a page: shoppers wait for a date that has passed | Delivery-date plugins show a date the owner typed once; none found tie it to a shipment (research file) | The date is shown only while an open shipment has it in the future, and a daily job and every change purge the page (F2, F4) |

## 4. Competitors and our angle

Public facts, checked 2026-12-25 on the WordPress.org API and plugin pages.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [ATUM Inventory Management](https://wordpress.org/plugins/atum-stock-manager-for-woocommerce/) | 10,000+ | 2026-10-19 | 94% (128); 6 one-star, 1 two-star | Its description lists "Inbound Stock", "Suppliers", "Purchase Orders" together | The 1★ reviews are about a large screen failing on a real catalogue; the page does not say which of those features are paid |
| [Notifima](https://wordpress.org/plugins/woocommerce-product-stock-alert/) | 2,000+ | 2026-12-18 | 88% (46) | Stock alert emails | Not about shipments |
| [WP Inventory Manager](https://wordpress.org/plugins/wp-inventory-manager/) | 1,000+ | 2026-12-24 | 92% (32) | General inventory | Not about shipments |
| [Shelf Planner](https://wordpress.org/plugins/shelf-planner/) | 90+ | 2026-11-06 | 94% (16) | Planning and forecasting | Uses AI, which we do not |
| [PurchaseDesk](https://wordpress.org/plugins/purchasedesk-for-woocommerce/) | 10+ | 2026-12-24 | no ratings | Purchase orders, landed cost and cost of goods in one plugin | Newcomer, no ratings yet |

**Our angle in one sentence:** the one small plugin that ties a shipment to the date shoppers see and to the stock it adds, and nothing else.

**Parity with the closest competitor's free version.** The closest is ATUM. Its free inbound-stock features were not separable from its paid ones on its page (§15 question 1), so this table lists what its description names and our decision.

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Inbound stock (record what is coming) | v0.1 | F1 |
| Suppliers | v0.1 as a name on the shipment; no supplier records | F1 |
| Purchase orders to suppliers | not doing: it is a different product and the research says no | §7 |
| Receiving stock | v0.1, whole or part | F3 |
| Showing shoppers an expected date | v0.1 | F2 |
| Cost per unit including freight and duty | later (next version) | §7 |
| Low-stock and reorder lists | later (next version) | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | incoming stock |
| Tags (up to 5) | incoming stock, expected date, backorder, inventory, woocommerce |
| Other phrases for the readme | expected back in stock, restock date, shipment tracking for stock, receive stock, inbound inventory |

How these were chosen: the words in the research file's one-liner and the way the suites describe the feature ("Inbound Stock"). No search volumes were obtained (business file).

## 6. Must never

On top of STANDARDS §1. Checked against §4: every inventory plugin lets the owner record stock coming and receive it; rules 1 to 3 are what an owner expects; rules 4 and 5 are stricter than a suite and cost the owner nothing they need.

1. **Set stock to an absolute number on receive.** Receive calls WooCommerce's increase function only (F3).
2. **Show a date that has passed.** A date earlier than today in the store's time zone is never printed (F2).
3. **Add stock twice for one click.** A double click, a reload of the confirm page or two clerks receiving the same line add it once (F3).
4. **Send an email or any request off the site.** No connection, no feed, no tracking (§13).
5. **Store personal data.** The supplier field is a business name; there is no notes field and no contact field (§13).
6. **Guess for products that do not manage stock, and for variations.** The screen says what will and will not happen (F5).
7. **Receive more than is left on a line,** or receive on a cancelled shipment.
8. **Load anything on a page that is not a sold-out product with an open shipment**: no script, no query (§10).

## 7. Scope

What v0.1 does, all of it free.

| Capability | In v0.1 |
| --- | --- |
| Record a shipment: supplier name, expected date, products and quantities | yes (F1) |
| Edit, cancel and delete a shipment that has no receipts | yes (F4) |
| "Expected on <date>" on out-of-stock and backorder products, while an open shipment has a future date | yes (F2) |
| Receive a whole shipment or part of it, with a confirm; stock goes up with WooCommerce's increase function | yes (F3) |
| Page-cache purge on every shipment change and at the end of each expected date | yes (F4) |
| Products that do not manage stock, and variations, said on screen | yes (F5) |
| Status header, Copy diagnostics, WP-CLI `wp performant-incoming list` | yes (F6) |
| A filter to change the wording and a function `perfinc_expected_date( $product_id )` for other plugins (Back in Stock reads it) | yes (§9) |

**Next versions, planned here, not in v0.1.** Each is built inside this plugin as a new section of the shipment screen, and gets its own flows in §8 when its milestone starts.

- **Landed cost.** Freight, duty and fees are entered on a shipment and allocated to its lines by value, by quantity or by weight, in the smallest currency unit with the remainder on the last line so the total is exact. The owner sees old and new cost per product in a preview and confirms before anything is written to WooCommerce 10.3's cost field; nothing is applied silently; on older WooCommerce it shows the cost and writes nothing. Freight in another currency is a number the owner types in the store's currency; no exchange-rate lookup. The shipment form has a Costs section (unit cost per line; freight, duty, fees; split by value, quantity or weight), editable on open and received shipments and refused on cancelled ones. The choice "use this cost" or "weighted average with units in stock" is the owner's per product. Dropshipping Guard reads the same cost field, so it needs no change.
- **Reorder report.** Per product (and variation): a reorder point, a lead time in days and a target level. The report lists products at or below the reorder point (falling back to WooCommerce's low-stock amount) with suggested quantity = target − stock − incoming, and downloads as CSV with spreadsheet formulas neutralised. No email, no sales forecasting. The three numbers are entered on the product's Inventory tab, under "Manage stock" (and in each variation's inventory options when the variation manages its own stock): "Reorder point", "Lead time (days)", "Target stock level", whole numbers of 0 or more; empty removes the value; anything else is not saved and WooCommerce's error notice says "Reorder point must be a whole number of 0 or more." (built; the report is next).

**Not doing (v1), and why:**
- Purchase orders to suppliers, supplier records or contacts, supplier emails: a different product (research file `performant-supplier-orders.md`).
- Email to shoppers when a shipment lands: Back in Stock does that and shares the date.
- Per-location stock, serial numbers, barcodes.
- Setting stock on receive, importing a packing list.
- Estimating a date the owner did not enter.

## 8. User flows and acceptance criteria

Roles: `manage_woocommerce` (administrator, shop_manager) records and receives. Everyone else gets 403.

1. **F1 Record a shipment.** Screen → Add shipment → supplier name (up to 100 characters), expected date, one or more rows of product (search by name or SKU; variations offered by their attributes) and quantity → Save.
   - [ ] Given a signed-in shop manager, when they save a shipment with a supplier, a date and two lines, then the shipment is stored as `open` with both lines `received = 0`.
   - [ ] Given a quantity of 0, a negative or a decimal, when saving, then nothing is stored and the field shows the reason.
   - [ ] Given a date that has already passed, when saving, then it is accepted (goods can be late) and the screen notes "This date has passed; shoppers will see nothing until it is changed".
   - [ ] Given a product that appears twice on one shipment, when saving, then the quantities are added into one line.
   - [ ] Given an editor or a customer, when posting the form, then the response is 403 and nothing is stored.
   - [ ] Given a missing or wrong nonce, when posting, then nothing is stored.

2. **F2 Expected date on the product page.** Shopper opens a product → if the product is out of stock or on backorder and an open shipment line for it has remaining quantity and a date of today or later (store time zone) → one line "Expected on <date>" (date in the site's date format) under the stock status.
   - [ ] Given an out-of-stock product with one open future shipment, when a shopper opens it, then the line shows that date.
   - [ ] Given two open future shipments, then the earliest date shows.
   - [ ] Given a product in stock, then no line shows, and the product page runs 0 added queries.
   - [ ] Given a shipment dated yesterday, then no line shows.
   - [ ] Given a shipment dated today, then the line shows until midnight in the store's time zone, and not after.
   - [ ] Given a shipment that is cancelled or fully received, then no line shows.
   - [ ] Given a variable product, when the shopper picks a variation that is out of stock, then that variation's date shows (it is in the variation data, no extra request); a variation with no shipment shows nothing.
   - [ ] Given a block theme and a classic theme, then the line shows in both.

3. **F3 Receive.** Shipment screen → Receive → quantity per line (default: all that remains) → a confirm page that says "This adds N to stock for each product. It cannot be undone here." → Confirm.
   - [ ] Given a product with stock 5 and a line of 10, when received in full, then stock is 15 and the line is `received = 10`; the shipment becomes `received`.
   - [ ] Given a sale of 2 between opening the confirm page and confirming, then stock is 5 − 2 + 10 = 13, not 15.
   - [ ] Given a partial receive of 4, then stock rises by 4, the line shows 4 of 10, the shipment stays `open`, and F2 still shows the date.
   - [ ] Given a double click, or the confirm page submitted twice, then stock rises once (the second request finds the line changed and adds nothing, and says so).
   - [ ] Given two clerks confirming the same line at once, then stock rises once.
   - [ ] Given a quantity above what remains, then nothing changes.
   - [ ] Given a product that is out of stock, when received, then WooCommerce moves it to in stock by its own rules, and the page cache for it is purged.
   - [ ] Given the receive of a product that no longer exists, then that line is marked "product missing", others proceed.

4. **F4 Change, cancel, delete.** Edit date or quantities; cancel; delete.
   - [ ] Given an open shipment, when its date changes, then the product pages of all its lines are purged and show the new date.
   - [ ] Given a line quantity lowered below what was received, then the change is refused.
   - [ ] Given a cancelled shipment, then F2 shows nothing for it and receive is refused.
   - [ ] Given a shipment with receipts, then delete is refused (cancel only), so the record of what was added to stock stays.
   - [ ] Given a page cache in front of the product page (the test lab's cache), when any of the above happens, then the next request shows the new state, not the cached one (Hard part below).
   - [ ] Given the daily rollover job and a date that ended last night, then the product page is purged and shows nothing.

5. **F5 Products that do not manage stock, and variations.** The line editor shows beside each product what receive will do.
   - [ ] Given a product that does not manage stock, then the line says "This product does not manage stock. Receiving will mark the line received and will not change stock." and receive does not call the increase function.
   - [ ] Given a variation whose stock is managed by its parent, then the line says so and receive increases the parent's stock through WooCommerce's own "managed by" rule.
   - [ ] Given a product bundle or any product type the plugin cannot reason about (`grouped`, `external`), then it cannot be added to a shipment.

6. **F6 Status and diagnostics.** One submenu (WooCommerce → Incoming Stock) shows a status header: open shipments, lines past their date, last rollover run; Copy diagnostics (CORE C8); Site Health entry.
   - [ ] Given a rollover job that has not run for more than 2 days, then the header is amber with the cause and the fix.
   - [ ] Given WooCommerce missing or too old, then the plugin disables itself with a Plugins-screen notice (C1).

**The hard part: page caches.** Every change that can alter what a product page shows (save, edit, cancel, delete, receive, rollover) calls one `CachePurge` method with the product IDs. It clears WooCommerce's product transients and fires `clean_post_cache` for the product and its parent, which page-cache plugins hook, and fires `perfinc_product_changed` for any others. The test (T-C1) puts a full-page cache in front of the lab site, requests a product, changes a shipment, and requests again; the second response must carry the new line or none.

## 9. Design

- **Components** (15, one job each; CORE excluded): `Lifecycle` (activation, tables, migrations, uninstall), `Shipments` (the shipment table: insert, update, status), `Lines` (the line table, including the guarded receive update), `ShipmentRules` (pure: validates a shipment's fields, merges repeated products, plans what an edit may change), `DateRules` (pure: which date, if any, a product shows today, given lines, status and the store's date), `Receiver` (validates a receive, calls WooCommerce's increase function once), `Display\ExpectedLine` (the front-end line and the variation data), `CachePurge` (the one purge method), `Jobs\RolloverJob` (CORE C5; purges products whose date ended), `Admin\Screen` (list, status header), `Admin\ShipmentForm` (add, edit and cancel/delete handlers on `admin-post.php`), `Admin\ShipmentFormView` (prints the form, the read-only shipment and the delete confirm page), `ProductKinds` (which products a line may hold, and the F5 note beside each), `Status` (header, Site Health, diagnostics content), `Cli`.
- **Supporting classes** in `src/` (each one job, not counted above): `CostApplier` (works out each line's landed cost and writes it to WooCommerce's cost field once per line, F7), `Admin\CostForm` (the landed cost preview and its handler, F7), `Admin\ReceiveForm` (the receive screen and its handler, F3), `Admin\ReorderTable` (the reorder report's list, part of `Admin\Screen`, F8), `Admin\ReorderCsv` (the reorder report's CSV download: every listed row in batches, text cells neutralised against formulas, §7 Reorder report), `ReorderReport` (the reorder report's queries: one page of listed products with incoming, lead time and target, F8), `Admin\ReorderFields` (the reorder point, lead time and target level on a product's Inventory tab and each variation's inventory options, saved as product meta through WooCommerce's product save, §7 Reorder report), `Admin\ShipmentRows` (checks the rows and the costs of the shipment form, F1, F4, §7 Landed cost), `Admin\ShipmentsTable` (the list, part of `Admin\Screen`, F1, F6), `Admin\StatusHeader` (the status header and the Copy diagnostics box, F6), `Core\Events` (the event log, CORE C6), `Core\Jobs` (scheduling through Action Scheduler or WP-Cron, CORE C5), `LandedCostRules` (pure: splits a shipment's freight, duty and fees over its lines by value, quantity or weight, exact to the smallest unit, and the weighted average, §7 Landed cost), `ReorderRules` (pure: the threshold a product is judged against, whether it is listed, and its suggested quantity, §7 Reorder report), `Privacy` (the suggested privacy-policy text, §13), `Requirements` (the PHP, WordPress and WooCommerce minimums, C1), `Plugin` (boot: what loads, and nothing when a requirement fails), `Autoloader`, and `functions.php` (the public functions in the table below).
- **CORE:** C1 (WooCommerce requirement, HPOS declaration), C2, C3, C5, C6, C8, C12, C13. C4 and C7 are not used.
- **Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Schema version | option `perfinc_db_version` (autoload on; CORE C12) | set on activation | yes |
| Keep-data choice | option `perfinc_keep_data` (autoload off) | off | yes |
| Run state: last rollover, last error | option `perfinc_state` (autoload off) | empty | yes |
| Shipments | table `{prefix}perfinc_shipments` | empty | yes unless "Keep data" |
| Shipment lines | table `{prefix}perfinc_lines` | empty | yes unless "Keep data" |
| Reorder settings | product meta `_perfinc_reorder_point`, `_perfinc_lead_days`, `_perfinc_target` (whole numbers ≥ 0; on a stock-managed product or variation that manages its own stock) | empty | yes unless "Keep data" (one `DELETE` per site; provisional, DECISIONS row 111) |
| Event log | CORE C6, 90 days, cap 1,000; shipment IDs and counts only | empty | yes unless "Keep data" |
| Scheduled actions | Action Scheduler group `performant-incoming-stock` (WP-Cron when Action Scheduler is missing): `perfinc_rollover` daily at 00:05 store time; queued `perfinc_purge` batches of 20 products, when a change touches more than 20 | `perfinc_rollover` scheduled | yes |
| Shipment form state | transient `perfinc_form_<user ID>`, 5 minutes, holding the entries and errors of a form that failed to save, for the screen after the redirect | expires | yes (the uninstall deletes `perfinc_` transients) |

Table `{prefix}perfinc_shipments`: `id` BIGINT UNSIGNED auto-increment primary key; `supplier` VARCHAR(100); `expected` DATE (the store's calendar date, no time); `status` VARCHAR(10) (`open`, `received`, `cancelled`); `created` DATETIME (UTC); `freight`, `duty`, `fees` DECIMAL(19,4) default 0 (store currency, Landed cost §7); `allocation` VARCHAR(10) default `value` (`value`, `quantity`, `weight`); index `(status, expected)`.
Table `{prefix}perfinc_lines`: `id` BIGINT UNSIGNED auto-increment primary key; `shipment_id` BIGINT UNSIGNED; `product_id` BIGINT UNSIGNED (the variation's ID for a variation); `qty` INT UNSIGNED; `received` INT UNSIGNED; `unit_cost` DECIMAL(19,4) NULL (the supplier's price per unit, store currency; NULL = not entered); `cost_applied` DATETIME NULL (UTC, when the line's cost was written to the product; NULL = never); unique `(shipment_id, product_id)`; index `(product_id, shipment_id)`. Cap: 5,000 shipments; adding more refuses with a message to delete or cancel old ones.

7. **F7 Landed cost.** Shipment view → Apply landed cost → a preview of old and new cost per product → Confirm. Writes WooCommerce's Cost of Goods Sold value on each product or variation through its own setter and `save()` (`WC_Product::set_cogs_value()`, when the feature `cost_of_goods_sold` is on; §15 question 4).
   - While the feature is off the preview shows a dash (with screen-reader text) for the current cost and the weighted average, never "None"; "None" means the feature is on and the product has no cost. A line received in part (`0 < received < qty`) is applied like a full one and marked; a later receive does not offer it again (each cost is written once).
   - [ ] Given two received lines (unit 2.00 × 10, unit 8.00 × 5) and freight 30.00 split by value, when confirmed, then the products' costs read back 3.00 and 12.00, and stock and prices are unchanged.
   - [ ] Given "Weighted average with units in stock" for a product with cost 10.00, stock 15 after receiving 10 and landed cost 13.00, then the new cost is 12.00; a variation whose stock is managed by its parent, or a product that does not manage stock, offers only "Use this cost".
   - [ ] Given a double submit or two clerks, then each cost is written once and the second request reports the lines as already applied; a line with `received = 0` and a product that no longer exists are skipped and the others are applied.
   - [ ] Given Cost of Goods Sold turned off, then the preview shows every figure with "Turn on Cost of Goods Sold in WooCommerce → Settings → Advanced → Features to save these costs to your products." and no Confirm button, and nothing is written.
   - [ ] Given an editor, then 403; a bad nonce writes nothing; a posted cost figure is ignored (only the chosen mode is read, the stored data decides); the request makes no HTTP request and sends no email.

8. **F8 Reorder report.** Screen → Reorder report: the published or private simple products and variations that manage their own stock and are at or below their threshold (reorder point, else WooCommerce's low stock amount, else the store's low stock threshold), with stock, incoming and the suggested quantity. Stock ascending, then ID; 20 per page; changes nothing.
   - [ ] Given products at stock 2 (point 5), 5 (point 5), 6 (point 5), 1 (no point, store threshold 2), an unmanaged product and a parent-managed variation, then the report lists exactly the first, second and fourth, in stock then ID order, and the fourth shows "(low stock threshold)".
   - [ ] Given target 40, stock 2, an open line of 10 with 3 received and a cancelled shipment of 50, then Incoming is 7 and Suggested 31; without a target the column links to the product's Inventory tab ("Set a target").
   - [ ] Given 10,000 managed products of which 2,500 are listed, then page 1 and page 125 return 20 rows each in order, the total is 2,500 and the view runs 6 queries of ours or fewer.
   - [ ] Given an editor, then 403; given nothing listed, then the screen says "No products are at or below their reorder point. Set a reorder point on a product's Inventory tab, or the store's low stock threshold applies."; given WooCommerce's lookup table missing, then it says so and shows no table.

*Receive, exactly.* In one request: check nonce and capability; read the line; compute `n` (1 to `qty − received`); run `UPDATE … SET received = received + n WHERE id = %d AND received = %d AND received + n <= qty` with the `received` the confirm page showed; if no row changed, stop and say "Already received"; otherwise call `wc_update_product_stock( $product, n, 'increase' )`; then set the shipment `received` if every line is full; then `CachePurge`. If the stock call fails, the line update is rolled back to its earlier value and the error is shown and logged to C6.

- **Hooks and REST:** no REST route. `admin-post.php` actions `perfinc_save`, `perfinc_receive`, `perfinc_cancel`, `perfinc_delete`, `perfinc_apply_cost`, all `manage_woocommerce` with a nonce per action, and `perfinc_keep_data` (the "Keep data" tick: `delete_plugins`, nonce `perfinc_keep_data`). Filters: `perfinc_expected_text` (the line's wording), `perfinc_expected_date` (final date or empty). Action `perfinc_product_changed( $product_id )` fires for each product or variation whose caches were cleared (§8, the hard part), for page-cache plugins. Function `perfinc_expected_date( int $product_id ): ?string` (Y-m-d, or null) is the supported way for another plugin to read the date. Action `perfinc_received( $shipment_id, $product_id, $qty )` fires after a receive, so Stock Log and others can log it.
- **Admin UI:** one submenu, WooCommerce → Incoming Stock; a list of shipments (filters: open, received, cancelled; sort by date or status; 20 per page), the add/edit form, the confirm page. Empty state: "No shipments recorded. Add one to show shoppers when a product is coming back." Native WordPress components; no settings page (only the "Keep data" tick in the uninstall section of the screen).
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Lifecycle.php` | install, uninstall (§14) | administrator |
| `src/Shipments.php`, `src/Lines.php` | F1, F3, F4 | shop_manager |
| `src/DateRules.php` | F2, F4 | guest, customer |
| `src/Receiver.php` | F3, F5 | shop_manager |
| `src/Display/ExpectedLine.php` | F2 | guest, customer |
| `src/CachePurge.php` | F3, F4 | shop_manager |
| `src/Jobs/RolloverJob.php` | F4, F6 | administrator |
| `src/Admin/Screen.php` | F1, F6 | shop_manager, editor (403) |
| `src/Admin/ShipmentForm.php`, `src/Admin/ShipmentFormView.php` | F1, F3, F4, F5 | shop_manager, editor (403) |
| `src/ProductKinds.php` | F1, F5 | shop_manager |
| `src/LandedCostRules.php`, `src/CostApplier.php`, `src/Admin/CostForm.php` | F7 | shop_manager, editor (403) |
| `src/ReorderRules.php`, `src/ReorderReport.php`, `src/Admin/ReorderFields.php`, `src/Admin/ReorderTable.php`, `src/Admin/ReorderCsv.php` | F8 | shop_manager, editor (403) |
| `src/Status.php` | F6 | administrator |
| `src/Cli.php` | F6 | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page that is not an out-of-stock or backorder product (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time judged nightly | QUALITY.md §5 |
| An out-of-stock or backorder product page | 1 query of ours or fewer (one indexed read of open lines for the product); 200 bytes of markup; no script, no stylesheet of ours | a test on the page, per-caller query count |
| A receive (the request where the product does its job) | 8 queries of ours or fewer per line, no HTTP request, no email | a test on the POST |
| A shipment change | 1 purge call per product; 20 products or fewer per request in time order | a test on the POST |
| Reorder report | 6 queries of ours or fewer with 10,000 managed products | PHPUnit `ReorderReportTest`: every query made while the table is prepared and printed, including the product loads it triggers |
| Our admin screen | 6 queries of ours or fewer with 2,000 shipments; under 300 ms (nightly) | large fixture |
| `RolloverJob` | 200 products per batch or 20 seconds, whichever first; idle (nothing ended), 1 query and no write | job runner test |
| Autoloaded options | `perfinc_db_version` under 100 bytes | autoload test (STANDARDS §4.3) |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: Back in Stock and Stock Log (same factory), full-page caches (the lab cache and the page-cache plugins in the conflict set), block and classic themes.
- Multisite: supported per site; each site has its own tables; network activation creates them per site.
- Block editor, classic editor, shortcodes, widgets: the line is added by a WooCommerce hook, so it shows in classic and block product templates; no shortcode or widget in v0.1.
- WooCommerce: HPOS declared (no order data is read or written); block checkout unaffected.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| Must never 1, 3, 7; F3 | PHPUnit `ReceiverTest` | The cases in F3 hold, including the sale in between and a double submit |
| F3 concurrency | PHPUnit `ReceiveRaceTest` | Two requests on one line add once |
| F2, Must never 2 | PHPUnit `DateRulesTest` | Yesterday, today, tomorrow, two shipments, cancelled, received, time zone with a date line (UTC+13 and UTC−11) |
| F1, F4 | PHPUnit `ShipmentFormTest` | Validation, nonce, capability, 403 for editor and customer |
| F5 | PHPUnit `ProductKindsTest` | Unmanaged, parent-managed variation, grouped, external |
| P4, T-C1, F4 | Playwright `cache.spec` with the lab full-page cache | New state after every change, none after the rollover |
| F2 | Playwright `expected-line.spec` | Simple, variable, block theme and classic theme |
| P1, P2 | Playwright `large.spec` on the fixture of 2,000 shipments | Page loads, sort by date and status are correct, budget holds |
| F8, P1, P2 | PHPUnit `ReorderReportTest`; Playwright `reorder.spec` | The cases in F8, 10,000 products paged in SQL; a manager sets a point and target and sees the suggestion |
| §10 | PHPUnit `BudgetTest` | Query counts as in §10 |
| §13 | Playwright outbound-request logger | Zero requests off the site in every flow |
| §14 | PHPUnit `UninstallTest` | Nothing left unless keep-data; deactivate loses nothing |
| Must never 5 | PHPUnit `NoPersonalDataTest` | No column or field takes an address or a person's name by design; the exporter finds nothing |

Edge cases to test: a product deleted after being added; a variation whose parent is deleted; 1,000 lines on one shipment; a date at 23:59 and 00:01 store time; daylight-saving change on the expected date; a product on two shipments with the earlier one cancelled; Action Scheduler missing (own WP-Cron runner); HPOS on and off; multisite.

## 13. Privacy, security and outside connections

- **External requests:** none, in any feature. The readme's "External services" section says so.
- **Personal data:** none by design. The supplier is a business name typed by the owner; there is no notes or contact field. The privacy-policy text (C13) says the plugin stores no personal data. No exporter or eraser is needed (tested in `NoPersonalDataTest`). Owners who type a person's name as supplier are told in the field's help text to use the business name.
- **Security:** every action needs `manage_woocommerce` and a per-action nonce; all input is validated (dates as real calendar dates, quantities as positive integers, product IDs checked against real products); output is escaped; every query is prepared. The front-end line escapes the date and the wording.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates two tables, schedules the rollover. A lost rollover is scheduled again when the plugin's own screen opens, never on other admin screens (§10: they add no query). Nothing is shown outside the plugin's own screen.
- **Upgrade:** versioned, idempotent migrations on `perfinc_db_version` (CORE C12); v0.1 is the first version.
- **Deactivate:** stops the rollover, purges the product pages that showed a date (they should not keep it), keeps all data. The purge runs in the deactivating request, not queued, since queued actions cannot run once the plugin is off; on a network, on every site. While deactivated, no date shows.
- **Uninstall:** removes both tables, the options and the scheduled action unless "Keep data" is ticked. Stock already added stays: that is the store's data. The options, the scheduled actions and our transients always go; "Keep data" keeps the two tables, the reorder settings (product meta) and the event log; unticked, the reorder settings are deleted from every product of the site. On a network, every site, each by its own "Keep data". Deleting a network site drops its two tables whatever its "Keep data" says, as WordPress drops the site's other tables. The tick ("When the plugin is deleted", at the foot of the screen) shows only to users who can delete plugins.

## 15. Open questions

1. Which of the leading suite's inbound-stock features are free (its page does not say). Resolved by: whoever submits the plugin, from its page; no component waits on it.
2. Which page-cache plugins ignore `clean_post_cache`, and whether a second hook is needed for them. Resolved by: the developer, in the milestone that builds `CachePurge`, from the lab's conflict set.
3. Whether `wc_update_product_stock` on a variation that inherits stock from its parent updates the parent as F5 states. Resolved by: the developer, reading the WooCommerce version in the matrix; F5's criteria change to match if it does not.
4. Whether WooCommerce 10.3's cost field has a stable setter for the landed-cost version. Resolved (#106): `WC_Product::set_cogs_value()` then `save()`, read back with `get_cogs_value()`; both do nothing and raise a notice while the `cost_of_goods_sold` feature is off, so the plugin checks `FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' )` first.

## 16. Sources

- Research: factory `research/performant-incoming-stock.md`, `performant-landed-cost.md`, `performant-reorder-report.md`, `performant-supplier-orders.md` (WordPress.org API and plugin pages, checked 2026-12-25).
- [ATUM](https://wordpress.org/plugins/atum-stock-manager-for-woocommerce/), [Notifima](https://wordpress.org/plugins/woocommerce-product-stock-alert/), [WP Inventory Manager](https://wordpress.org/plugins/wp-inventory-manager/), [Shelf Planner](https://wordpress.org/plugins/shelf-planner/), [PurchaseDesk](https://wordpress.org/plugins/purchasedesk-for-woocommerce/): checked 2026-12-25.
- [WooCommerce stock functions](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/wc-stock-functions.php).
- [WooCommerce Cost of Goods Sold](https://woocommerce.com/document/woocommerce-cost-of-goods-sold-cogs/) (for the next versions).
