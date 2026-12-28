# Rolling back Performant Incoming Stock

This is the plugin's rollback note (QUALITY §9). Each claim names the code that makes it true, so a change to that code should change this page too.

## Going back to the previous zip

Version 0.1.0 is the first release, so there is no earlier zip to go back to. To undo it, deactivate the plugin and then delete it (see "Removing it" below).

For a later release:

1. Deactivate the plugin on the Plugins screen. This stops the daily job and clears the cached product pages that showed an expected date. Your shipments are kept (see "Deactivating").
2. Replace the plugin folder with the previous version's zip: download it from the plugin's page on WordPress.org (its Advanced View lists earlier versions), or restore it from your backup, and upload it in place of the current one.
3. Activate the plugin again.

Your data is in the database, not in the plugin folder, so a rollback keeps shipments as they are. Each release that changes the database says so in its changelog, with the schema version it moves to (`perfinc_db_version`, `src/Lifecycle.php`). Read that note before rolling back past such a release.

## Deactivating

`Lifecycle::deactivate()` (`src/Lifecycle.php`), on every site of a network:

- Unschedules the daily job (`perfinc_rollover`) and any queued cache purge (`perfinc_purge`), `Jobs\RolloverJob::unschedule()`.
- Clears the cached product pages that showed an expected date, in the same request, `CachePurge::products( Lines::showing_products() )`. A queued purge could not run once the plugin is off.
- Keeps every table and option.
- Stops showing dates: the front-end line is registered only when the plugin boots (`src/Plugin.php`), so nothing shows while it is deactivated.

Stock is not changed by deactivation.

## Removing it

Deleting the plugin runs `uninstall.php`, which calls `Lifecycle::uninstall()`. On a network it runs on every site, each by its own "Keep data" choice. The tick is at the foot of WooCommerce → Incoming Stock, and only users who can delete plugins see it (`Admin\Screen::render_keep_data()`).

Always removed (`Lifecycle::uninstall_site()`):

| What | Name | Note |
| --- | --- | --- |
| Options | `perfinc_db_version`, `perfinc_keep_data`, `perfinc_state` | |
| Transients | every `_transient_perfinc_…` and its timeout | The shipment form's state, kept for 5 minutes (`Admin\ShipmentForm`) |
| Scheduled jobs | `perfinc_rollover` and `perfinc_purge` in the group `performant-incoming-stock` | Action Scheduler, or WP-Cron when Action Scheduler is missing (`Core\Jobs::unschedule()`) |

Removed unless "Keep data" is ticked:

| What | Name |
| --- | --- |
| Table | `{prefix}perfinc_shipments` |
| Table | `{prefix}perfinc_lines` |
| Option (the event log) | `perfinc_log` (`Core\Events::OPTION`), at most 90 days and 1,000 entries; each keeps only shipment, line and product IDs and quantities (`Core\Events::DATA_KEYS`) |

Not removed, by design:

- **Stock already added to products.** That is the store's data. Uninstall never sets or reverts a product's stock (`Receiver`, SPEC §14).
- **WooCommerce's own records** of those stock changes.
- **The privacy-policy text** if the owner copied it into their policy page. The plugin only suggests it (`Privacy::add_policy_text()`).

### Keep data

With "Keep data" ticked, the two tables and the event log stay, and the options and scheduled jobs go. If the plugin is installed again, `Lifecycle::install()` finds the tables, recreates the options with `dbDelta`, and carries on with the shipments it finds.

### Network sites

Deleting a site from a network drops its two tables whatever "Keep data" says, as WordPress drops the site's other tables (`Lifecycle::drop_site_tables()`).

### After uninstall without Keep data

The tables and the event log are gone. There is no undo inside the plugin. Restore the database from a backup if the shipments are needed.

## Checking a rollback

- `wp option get perfinc_db_version` returns the stored schema version (empty after uninstall).
- `wp db query "SHOW TABLES LIKE '%perfinc%'"` lists the tables that remain.
- `wp cron event list` and WooCommerce → Status → Scheduled Actions show whether `perfinc_rollover` is still scheduled.
