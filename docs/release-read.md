# Release read: v0.1.0 against SPEC

One full read of `src/`, `uninstall.php` and the main file at the commit that adds this file, against SPEC §5 (Must never), §6 (flows), §4 (parity table) and §10. Proof is a PHPUnit test (`tests/phpunit/<File>`) or a Playwright spec (`tests/e2e`), or what was seen.

## Must never (SPEC §5)

| # | Rule | What proves it |
| --- | --- | --- |
| 1 | Never load all orders into memory | Read: `Query` returns pages of ids, `ExportJob` writes a batch and appends. `ExportJobTest::test_peak_memory_of_a_batch_of_200_is_within_10_percent_of_a_batch_of_20`, `test_batches_write_every_order_once_in_id_order`, `CliTest::test_pages_of_the_batch_size_write_each_order_once` |
| 2 | No personal data unless chosen | `ProfilesTest` (starter has no personal column), `CustomerColumnsTest::test_every_customer_column_is_personal_except_the_id`, `ProfileEditorTest::test_render_lists_every_group_with_its_columns_and_marks_personal_ones_only`, `DiagnosticsTest::test_nothing_personal_appears` |
| 3 | No posts table or own SQL for orders | `QueryTest::test_never_reads_posts_table`, `QueryPostsStoreTest::test_no_posts_where_filter`, `ColumnsTest::test_no_column_reads_the_posts_table_with_hpos_on`. The only `$wpdb` uses are `Lifecycle::delete_options` (our own options, prepared) and the server version in `Diagnostics` |
| 4 | Export not publicly fetchable | `FilesTest::test_the_folder_is_created_with_its_deny_rules`, `test_a_file_starts_with_the_exit_stub_and_schedules_the_clean_up`, `test_path_for_refuses_names_that_are_not_ours`, `test_prune_deletes_only_our_expired_files`; `DownloadTest` (wrong nonce, other file's nonce, other user, subscriber, logged out, guessed and malformed name, expired file); `tests/e2e/export-files.spec.ts` (direct request refused) |
| 5 | CSV not misread or executed | `CsvWriterTest` (round trip per delimiter, quoting, formula guard and its signed-decimal exception, BOM, line endings); `RowsTest::test_a_refund_row_written_as_csv_keeps_its_plain_negative_amount`, `test_a_second_currency_order_keeps_its_own_amounts` |
| 6 | Never change an order | Read: no `save()`, `set_*`, `update_meta`, `add_order_note` or `wp_update_post` call on an order anywhere in `src/`. No test asserts it directly (see "Not checked") |

## Parity table (v0.1 rows)

| Row | What proves it |
| --- | --- |
| Choose and reorder columns | `ProfileEditorTest::test_save_stores_exactly_the_posted_profile`; `tests/e2e/profile-editor.spec.ts` |
| Rename column labels | `profile-editor.spec.ts` (renamed and reordered, previewed in that order) |
| Order, totals, tax, shipping, billing, coupons, item data | `ColumnsTest`, `TaxColumnsTest`, `RefundColumnsTest`, `CustomerColumnsTest`, `ItemColumnsTest` |
| Order custom fields | `ColumnsTest::test_order_meta_by_key` |
| Product attributes and product custom fields | `ItemColumnsTest` (variation and simple-product attribute, global attribute, meta) |
| Filter by date and status | `QueryTest::test_each_filter_alone`, `test_date_range_includes_whole_last_day_in_site_time`, `CliTest::test_from_and_to_bound_by_the_profiles_date_type` |
| Filter by product and payment method | `QueryTest::test_each_filter_alone`, `test_matches_product_for_simple_and_variation_parent` |
| Bulk action from the Orders list | `BulkExportTest` (both list screens, capability, an export of exactly the ticked orders) |
| Preview, first 5 rows | `ExportRestTest::test_preview_gives_the_header_and_five_rows_in_id_order_without_a_job`; `export-now.spec.ts` |
| Order columns on every item row or the first only | `RowsTest::test_one_row_per_item_repeats_the_order_columns`, `test_order_columns_on_the_first_item_row_only` |
| CSV | `CsvWriterTest`, `export-now.spec.ts` (downloaded rows match the orders) |
| Saved profiles | `ProfilesTest` |

Other flows: F5 file options (`CsvWriterTest`, `RowsTest` decimal and date tests), F6 past exports (`HistoryTest`, `ExportScreenTest::test_past_exports_list_newest_first_with_expiry_and_who`, `test_delete_refuses_a_wrong_nonce_and_a_subscriber`), F7 WP-CLI (`CliTest`; also run once on the dev site: `wp performant-orders export --profile=bookkeeping` wrote the header-only file and reported `Wrote 0 orders`), F8 (`RowsTest` row filter, `ColumnsTest` column filter, `DiagnosticsTest`, `SiteHealthTest`). Cancel: `ExportJobTest::test_cancel_unschedules_and_deletes_the_file_and_a_second_start_is_busy`. §8: `ExportScreenTest::test_render_runs_six_queries_or_fewer_*`, `tests/e2e/org/frontend-zero.spec.ts` (+0 queries). §10: `LifecycleTest` (deactivation, uninstall, Keep data, multisite), `tests/e2e/org/lifecycle.spec.ts`, `tests/e2e/org/no-outbound.spec.ts`.

## Security look

| Entry point | Capability | Nonce | Input | Output / SQL |
| --- | --- | --- | --- | --- |
| REST `perfexport/v1` (start, current, status, cancel, preview) | `permission_callback` `can_export` on every route | REST cookie nonce (core) | Args typed (`ExportRest` field map); job id matched by `[0-9a-f]{32}` | JSON; no SQL |
| `admin-post` download | checked before the nonce | per-file nonce | file name must match `Files::NAME_PATTERN`, so no path traversal | streamed, `nosniff`, `no-store`; `esc_html` on errors |
| `admin-post` delete past export | checked | per-file nonce | file id looked up in history | escaped |
| `admin-post` profile save and delete | checked | yes | sanitised in `Profile`/`ProfileActions` | escaped; stored in an option |
| `admin-post` Keep data | checked | yes | boolean | n/a |
| Orders bulk action | re-checked in the handler | core bulk nonce | ids to `absint` | n/a |
| Export screen views (`view`, `profile`, `selection`, notices) | page dies without the capability | the "choose filters instead" link carries a nonce; other params only select what to show | `sanitize_key` or `sanitize_title` | escaped |
| WP-CLI `export` | the shell user | n/a | profile, status and dates validated; file created with `xb`, never overwritten | n/a |
| Uninstall | n/a | n/a | n/a | `$wpdb->prepare` with `esc_like` |

Multisite: deactivation and uninstall loop over every site with `switch_to_blog` and honour each site's "Keep data" (`LifecycleTest::test_uninstall_on_multisite_follows_each_sites_choice`). Each site's profiles, history and exports folder are its own. Route and form refusals: `tests/e2e/org/security.spec.ts`, `ExportRestTest::test_a_subscriber_is_refused_on_every_route`, `ProfileEditorTest::test_a_wrong_nonce_and_a_subscriber_get_403`, `LifecycleTest::test_the_keep_data_handler_refuses_a_bad_nonce_and_a_user_without_the_capability`.

## Used by hand

2026-12-24, on the dev stack (WordPress 7.2, WooCommerce 11.4.1, HPOS), in Chrome driven through devtools, logged in as admin. I created 12 completed or processing orders (two payment methods, one to four units each, billing names starting with `=` to try the formula guard) and used the plugin as a store owner would. Screens were looked at at 1280 px and at 390 px. No Playwright script was kept.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | Active at the start; the "Order Export" item sits under WooCommerce. Page loads in about 0.1 s with 85 to 92 queries (Query Monitor, includes WooCommerce admin). | Same screen. |
| Export screen, filters | Clean, labels aligned, nothing cut off. | Fields stack in one column and are readable. The page scrolls sideways (see below). |
| Preview (first 5 rows) | Table of 5 rows in id order appears under the buttons, no layout jump. | Not looked at separately; the table is 11 columns wide, so it will overflow the same way. |
| Export (12 orders) | Buttons and filters grey out, a progress bar reads "0 of 12 orders written" with a Cancel button, then "Done: 12 orders, 12 rows." and the file appears in Past exports with Download and Delete. The CSV on disk has the `.csv.php` exit stub, the BOM, the chosen columns and 12 rows. A second export of 3 orders finished within 15 s. | Past exports table is wider than the screen (see below). |
| Orders list bulk action | "Export with Order Export" on 3 ticked orders opened the screen with "Exporting the 3 orders you ticked" and exported exactly 3. | Not repeated. |
| Profile editor | Edited Bookkeeping (added Item name), saved, got "Profile saved." | Columns wrap into a readable checkbox grid; 21 px sideways scroll. |
| Deactivate | Deactivated with WP-CLI; the plugin's options stay, as designed. | n/a |
| Uninstall | See "Not checked". | n/a |

Seen and not fixed:

- **Narrow screens scroll sideways.** At 390 px the page is 587 px wide because of the Past exports table (and the Preview table would do the same); the filter and profile tables are 20 px too wide. Nothing is lost, but the user has to pan. Filed as its own issue, since the fix is a wrapper and CSS the plugin does not have yet.
- **First export on a fresh site sat at "0 of 12 orders written" for about a minute** until Action Scheduler's first async run (the dev site had just installed WooCommerce, whose own queue was busy and held the runner lock). Later exports finished in seconds. A store with a working queue will not see this; a store with a broken queue gets a progress bar that never moves, with no message saying why. Worth a look when the job-lost handling is next touched; not filed.
- Reloading the page during a running export shows the filters reset to their defaults (dates of the previous month) while the job runs with the dates chosen. Harmless, slightly confusing.
- The Product filter stays enabled while the others grey out during an export.
- One console error on every admin page, `ERR_NAME_NOT_RESOLVED`: a WordPress or WooCommerce asset that needs the internet, which the sandbox lacks. Not from this plugin.

## Found

- **Nothing that needed a fix in this PR.**
- Two files are over the repo's ~300-line guide: `src/ExportJob.php` (396) and `src/Admin/ExportScreen.php` (420). Not a defect; filed as #74.
- Any user with the export capability can read the progress of, or cancel, another user's running export, and see the download link. They already have the capability to export every order, so no access is gained; noted as design.

## Not checked

- Uninstall was not completed by hand: after deactivating, `wp plugin uninstall` did not return in the sandbox and the tool call was cut off after 30 minutes, so the result (options and the exports folder removed) was not seen. Uninstall is covered by `LifecycleTest` and `tests/e2e/org/lifecycle.spec.ts`. Deactivation was done by hand.
- Not looked at by hand: the Preview table, the bulk action and the Past exports Delete and Download buttons at 390 px; Download in the browser (the file on disk was read instead); Cancel; the Copy diagnostics screen; any export bigger than 12 orders; a store with refunds, taxes or several currencies.
- Never change an order (§5.6) is shown by reading, not by a test.
- WordPress and WooCommerce version matrix, HPOS on and off in CI beyond what `bin/check --gate` runs, and the large fixture at store scale.
- Translation files, accessibility and visual design.
