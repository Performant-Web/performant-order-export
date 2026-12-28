# Rollback: Performant Order Export for WooCommerce

What going back to an earlier version means, what the plugin leaves in the database and on disk, and what deactivating and deleting do. Checked against `uninstall.php`, `src/Lifecycle.php`, `src/Files.php`, `src/ExportJob.php`, `src/Profiles.php`, `src/History.php`, `src/Plugin.php` and `src/Admin/BulkExport.php` / `src/Admin/ProfileActions.php` (the transients).

## Going back to the previous zip

- **0.1.0 is the first release**, so there is no earlier zip to go back to. To remove it, see "Deleting the plugin" below.
- **For a later release:** deactivate the plugin, replace its folder with the previous zip's folder, then activate it. Deactivating first stops any running export and the daily clean-up (see below), so nothing is half-way when the files change.
- **Database:** 0.1.0 has no upgrade step, no table and no stored schema version, so nothing needs migrating. Before rolling back over a later release, check that release's changelog for an upgrade step.

## What the plugin stores

| Where | What | Removed by uninstall (unless "Keep" is ticked) |
| --- | --- | --- |
| Option `perfexport_profiles` | Saved profiles | Yes |
| Option `perfexport_history` | The last 10 finished exports | Yes |
| Option `perfexport_keep_data` | The "Keep profiles and past exports" choice | Kept when ticked; removed otherwise |
| Option `perfexport_job_running`, `perfexport_job_<id>` | The running export's id and each export's state | Yes |
| Transient `perfexport_selection_<user id>` | Orders ticked in the Orders list (one hour) | Yes |
| Transient `perfexport_profile_draft_<user id>` | An unsaved profile draft (five minutes) | Yes |
| Scheduled event `perfexport_prune_files` | The daily clean-up of expired files | Yes (unscheduled at deactivation already) |
| Action Scheduler actions, hook `perfexport_export_batch`, group `performant-order-export` | Pending export batches | Yes, when Action Scheduler is loaded |
| Folder `uploads/performant-order-export/` | Export files (`export-<date>-<id>.csv.php`), `.htaccess` and `index.php` | Yes |

Not stored: no custom database table, no user meta, nothing in the posts or order tables, no order changed, nothing sent off the site.

Uninstall deletes the options and transients by their `perfexport_` prefix, on every site of a multisite network, each site on its own choice.

## What deactivating does

- Unschedules the daily clean-up.
- Cancels the pending batches of this plugin's exports.
- Marks a running export as cancelled, with the message "Stopped because the plugin was deactivated."
- Leaves profiles, past exports, options and export files as they are.

Activating again schedules the clean-up. The clean-up is also scheduled whenever an export starts.

## What uninstalling does

- On each site that did not tick "Keep profiles and past exports when the plugin is deleted": removes every option and transient with the `perfexport_` prefix, the clean-up event, any pending batches, and the exports folder.
- On a site that ticked it: keeps its options (profiles, past exports, the Keep choice itself) and its exports folder. Nothing else is removed there.

**Warning:** files kept this way are not removed by the 24-hour clean-up. The clean-up was unscheduled at deactivation and does not run after the plugin is deleted. If the folder holds personal data, delete `uploads/performant-order-export/` by hand.

## Checking what is left

- `wp option list --search='perfexport_*'` lists the options still in the database. After a full uninstall the list is empty; after an uninstall that kept the data it holds the profiles, the history and `perfexport_keep_data`.
- `wp cron event list` should show no `perfexport_prune_files` event after deactivation.
