# SPEC: Performant Order Export for WooCommerce

| Field | Value |
| --- | --- |
| Slug | `performant-order-export-for-woocommerce` (Decision 1; free on WordPress.org "when checked" per the research, 2026-12-06; recheck before the repo is created) |
| Status | approved (Mike, 2026-12-16, planning chat: 17:58 "all approved"; 18:36 the parity decisions in §11) |
| Category | store-operations |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce current and one version back (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-order-export.md` |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfexport_` (options, hooks); namespace `Performant\OrderExport` |

## 1. One-liner
Export WooCommerce orders to CSV with exactly the columns your bookkeeper wants. Big stores export without timeouts.

## 2. Who has the problem
Store owners and their bookkeepers who need last month's orders in a spreadsheet: the right columns, in the right order, with tax, shipping, fees and refunds separated, in a file their spreadsheet opens correctly. On a store with tens of thousands of orders the export must finish, not time out or exhaust memory.

## 3. The pains we fix (80 low-star reviews across the top plugins; shares overlap)
- **P1 It fails or is wrong (48%):** "Does not work correct"; exports that stop part-way.
- **P2 Money handled wrongly (33%):** "Cannot handle multiple currencies"; totals that do not match the store.
- **P3 The free version is a teaser (31%):** "Free Version (at least) is CRAP! Beware."

## 4. Competitors and our angle
Advanced Order Export For WooCommerce (100,000+, 5.0★, 1% of ratings are 1–2★) is the leader and is very well liked; Order Export & Order Import for WooCommerce (50,000+, 4.7★) and Store Exporter (6,000+, 4.1★, 22% low) follow. 188,000+ installs across 13 plugins. This is the smallest gap of our next four: the leader is good, so we match what its free version does where people expect it and do not claim to beat it on features. **Our angle:** it always finishes (streamed in batches, memory flat however many orders), it is right about money (currency never mixed, refunds explicit), it protects customers by default (personal columns only when chosen, files never public and deleted after a day), and saved profiles are free.

### Parity with the closest competitor's free version

Read from its wordpress.org page on 2026-12-16 (the description only; the plugin was not installed). **v0.1** rows must each be covered by an issue; **later** rows are not built before the first release; **decide** rows are Mike's (design-guidance 1 and 2: parity where people expect it, and a free version more generous than theirs).

Against **Advanced Order Export For WooCommerce** (100,000+, 5.0★), free. Its free version is rich; this is where we are furthest behind:

| Their free version | Ours | Where |
| --- | --- | --- |
| Choose and reorder columns | v0.1 | F2 |
| Rename column labels | **v0.1 (added 12-16)** | F2 |
| Order, totals, tax, shipping, billing, coupons, item data | v0.1 | F2 |
| Order custom fields as columns | v0.1 | F2 (order meta by key) |
| Product attributes and product custom fields as columns | **v0.1 (added 12-16)** | F2, line-item group |
| Filter by date and status | v0.1 | F1 |
| Filter by product, payment method and more | **v0.1 (added 12-16)** for product and payment method; others later | F1 |
| Export the orders ticked in the Orders list (bulk action) | **v0.1 (added 12-16)** | F1 |
| Preview before exporting | **v0.1 (added 12-16)**: the first 5 rows | F1 |
| Order columns on every item row, or the first only | v0.1 | F3 |
| CSV | v0.1 | F5 |
| Excel (XLSX), XML, JSON, PDF, HTML | Excel: **v0.3**, free (Decisions 8 and 10); the others: not doing | Decisions 8, 10 |
| Summary reports grouped by product or customer | later | a report, not an export; ask users first |
| Saved profiles | v0.1 (their page describes none for free) | F4 |
| Schedules, destinations | Pro candidate (theirs too) | §6 |
| More filters: coupon and shipping method | **v0.2** (the "and more" of the filter row above) | F9 |
| Summary report grouped by product | **v0.2** (the product half of the summary-reports row) | F10 |
| Summary report grouped by customer | not in v0.2: Decision 11 | §11 |
| Excel (XLSX) | **v0.3**: our own small writer, no library: Decision 10 | §11 |

## 5. Must never
1. **Load all orders into memory.** The export runs in the job runner, in batches, appending to a file. Peak memory does not grow with the number of orders (§8).
2. **Include personal data unless chosen.** The default profile has no customer name, email, phone or address. Personal columns are marked as such in the column picker.
3. **Read orders from the posts table or with our own SQL.** Only WooCommerce's order API (`wc_get_orders()`, order objects), so it is correct with HPOS on or off.
4. **Leave an export where the public can fetch it.** Files have random names in a folder that refuses direct requests, are served only through an authenticated, nonce-checked download, and are deleted after 24 hours.
5. **Write a CSV that a spreadsheet misreads or executes.** RFC 4180 quoting; cells that begin with `=`, `+`, `-` or `@` are neutralised (formula injection); money as plain decimals with a chosen separator; one currency per amount, never a sum across currencies.
6. **Change an order.** The plugin only reads.

## 6. Scope
**Free (v0.1):**
- **F1 Export now.** WooCommerce → Order Export: pick a profile, a date range (by date created, paid or completed), statuses, currency, payment method and product; Preview shows the first 5 rows; Export. The Orders list has a bulk action, "Export with Order Export", for the ticked orders. Progress (orders written of total), Cancel, and a Download button when done.
- **F2 Columns.** Pick, order and rename columns from groups: order (number, dates, status, payment method, currency, customer note), totals (subtotal, discount, shipping, fees, tax, total, refunded, net), tax by rate (one column per tax rate in the range), shipping (method, cost), coupons, refunds, line items (name, SKU, quantity, price, line totals, line tax, and any product attribute or product meta key typed by name), customer and addresses (marked personal), and any order meta key typed by name.
- **F3 Layout.** One row per order (line items joined in one cell) or one row per line item (order columns repeated), chosen per profile. Refunds appear as their own rows with negative amounts, or as columns on the order: chosen per profile. In one row per order, an item column's values are joined with ` | ` (never a delimiter option). A refund row carries the order number, currency, the refund's date in the date columns, status `refund`, and the refund's own stored amounts, negative; other order columns are empty. Amounts are never converted between currencies.
- **F4 Profiles.** Saved, named and unlimited: columns and their order, layout, filters and file options. One starter profile, "Bookkeeping": order number, date paid, status, currency, subtotal, discount, shipping, tax, total, refunded, payment method.
- **F5 File options.** Delimiter (comma, semicolon, tab), UTF-8 with or without BOM, decimal separator, date format (ISO 8601 or the site's), line endings.
- **F6 Past exports.** The last 10: when, profile, rows, size, who; Download and Delete; each expires after 24 hours and says so.
- **F7 WP-CLI.** `wp performant-orders export --profile=<name> --from=<date> --to=<date> [--status=] --output=<path>`, streaming straight to the path: `--profile` matches a profile id, then a name in any case; `--from` and `--to` (Y-m-d, by the profile's date type) are each optional; `--status` is a comma-separated list, with or without `wc-` (default: the profile's statuses); the profile's other filters apply. The rows are the export screen's, written in batches of `perfexport_batch_size`, with a progress bar on a terminal and `Success: Wrote N orders (M rows) to <path>.` at the end. The file is created, never overwritten; an unknown profile or status, a bad date, an existing or unwritable file, or a failure mid-way exits 1 and leaves no file. An Excel profile (v0.3, Decision 10) writes an `.xlsx` workbook to the path whatever its extension; without PHP's zip extension the command exits 1 before the file is created. No history entry, no exports folder.
- **F8 Developers and support.** Filters `perfexport_columns` (add a column) and `perfexport_row` (change a row); the Copy diagnostics block (CORE C8).

**Pro (later, candidates):** scheduled exports to email, SFTP or Google Sheets; accounting formats (QuickBooks, Xero and others); "only orders since the last export".

**Not in v0.1, and why:** importing orders (another product); products, customers or coupons as their own exports (ask first whether people want them); Excel (free, v0.3: Decisions 8 and 10).

**Free (v0.2, from the later list; marked v0.2 throughout; v0.1 text above is unchanged):**
- **F9 More filters (v0.2).** Two more filters, in the export screen, the profile editor and `wp performant-orders export` (the profile's filters apply there already): **coupon code** (orders that used any of the codes typed, comma-separated, case-insensitive) and **shipping method** (orders with a shipping line of any ticked method; the choices are the methods WooCommerce has registered). Both are saved in profiles, combine with every v0.1 filter by AND, and read orders only through WooCommerce's order API (Must never 3). The Preview and the total use them.
- **F10 Summary by product (v0.2).** A third layout in the profile, "Summary by product": one row per product (a variation counts under its own product row, named as in the order) and currency, with quantity sold, line total, line tax, and refunded quantity and amount. Never a sum across currencies (Must never 5). No personal column exists in this layout, so none is offered. The orders are read in the same batches; the running totals are kept in a private working file in the exports folder (not the database), one entry per product and currency, and deleted when the export ends or is cancelled. It uses the same file options, past exports, Cancel, CLI and expiry as any export.

**Free (v0.3, from the parity list; marked v0.3 throughout; v0.1 and v0.2 text is unchanged):**
- **F11 Excel (v0.3).** The profile's file is CSV or Excel (.xlsx), chosen under "Format" in the profile editor (default CSV). Money is written as numbers and dates as dates; the header row is written at the end, so tax-rate columns found late are in it. The same Cancel, expiry, past exports and summary layout apply, and `wp performant-orders export` uses the profile's format. See "F11 Excel" in §12.

## 7. Design
- **Components** (one class each): `Columns` (the registry: key, label, group, personal or not, how to read it from an order; the tax-by-rate, refund, line-item and customer groups live in `Columns\TaxColumns`, `Columns\RefundColumns`, `Columns\ItemColumns` and `Columns\CustomerColumns` to keep it short) and `Column` (one entry of it, the value object `Rows` and the picker read; its scope is `order`, read from the order, or `item`, read from one line item: `attr:<name>` takes a variation's stored attribute, else the product's, and `pmeta:<key>` the variation's meta, then the parent's), `Profile` and `Profiles` (stored as one option, `perfexport_profiles`, not autoloaded), `Query` (filters to pages of order ids through `wc_get_orders()`), `Rows` (an order to one or many rows), `CsvWriter` (quoting, separators, BOM, the formula guard), `XlsxWriter` (v0.3, Decision 10: rows streamed into the sheet's XML and zipped with `ZipArchive`; text, numbers and dates; the same formula guard), `ExportJob` (start, progress, cancel, the lock; its per-batch and per-order writing is `BatchWriter`), `ExportColumns` (the job's columns: the profile's keys with tax by rate expanded, rates found later added at the end, and the final header; when rates were found later, rows written before them get empty cells so every row is as wide as the header), `Files` (folder, names, expiry, deny rules for Apache and a fallback PHP-served path for nginx), `Download` (the authenticated handler), `Admin\ExportRest` (the REST routes under `perfexport/v1` the export screen calls: start, progress, cancel, and the five-row preview; every route needs the `perfexport_capability` capability, `manage_woocommerce` by default), `History` (the last 10 finished exports in `perfexport_history`; the oldest's file is deleted as it falls off), `Admin\ExportScreen` (its filter rows, shared with the profile editor, are `Admin\FilterRows`), `Admin\PastExports` (the export screen's "Past exports" section and its admin-post Delete, `perfexport_delete_export`), `Admin\BulkExport` (the Orders list's bulk action, "Export with Order Export", on both order stores: the ticked ids go in the user's transient `perfexport_selection_<user_id>` for an hour, and the export screen's `selection=1` mode exports exactly those, whatever their status, forgetting them once the export starts), `Admin\ProfileEditor` (a view of the export screen, `view=profile`; its layout, file and column-row controls live in `Admin\ProfileOptions`, and its admin-post save and delete in `Admin\ProfileActions`), `Cli` (`wp performant-orders export`, F7: writes to the owner's path with `BatchWriter`'s per-order writer, without the job runner), `Diagnostics` (F8, CORE C8: the Copy diagnostics facts by section and the plain-text block, in English, nothing personal, each detected problem with its cause, fix and guide), `SiteHealth` (the same facts in Site Health → Info, section `performant-order-export`, admin only), `Admin\SupportView` (the export screen's `view=support`, linked as "Copy diagnostics": the block in a read-only textarea and a Copy button; the facts are built only there and in Site Health), `Lifecycle` (deactivation, uninstall on every site, and the "Keep data" checkbox with its admin-post save, `perfexport_keep_data`); CORE C1 (with the HPOS declaration), C5, C8.
- **Data.** Options, none autoloaded: `perfexport_profiles` (saved profiles), `perfexport_history` (the last 10 finished exports), `perfexport_keep_data` (the "Keep data" choice), `perfexport_job_running` (the id of the running export, the lock) and `perfexport_job_<id>` (one export's state). Transients: `perfexport_selection_<user id>` (orders ticked in the Orders list, one hour) and `perfexport_profile_draft_<user id>` (an unsaved profile, five minutes). Scheduled: the daily clean-up `perfexport_prune_files`, and one Action Scheduler action per pending batch (hook `perfexport_export_batch`, group `performant-order-export`). Files in `uploads/performant-order-export/`. No table, no user meta, no order or post written.
- **Amounts** come from the order's own stored totals, never recomputed; tax columns from the order's tax lines.
- **Capability** `manage_woocommerce` for everything (filterable).
- **v0.2 components.** F9 adds no class: `Query` reads the two new filters (coupon codes, shipping methods), and `Admin\FilterRows` shows them. F10 adds `Summary` (one class: takes the order batch's item lines and refunds, keeps the running totals per product and currency in its working file, and yields the final rows in product-name order); `Admin\ProfileOptions` offers the layout; `ExportJob` calls `Summary` instead of `Rows` when the layout is "Summary by product", and `BatchWriter` writes its rows with the same `CsvWriter`.

## 8. Performance budget
- Front-end page loads, checkout, and admin screens other than ours: +0 queries, 0 bytes of our code (PR gate).
- An export batch: 200 orders or 20 seconds, whichever comes first.
- Memory: peak memory for an export of the large fixture is within 10% of the peak for the small fixture (a test compares them), so it cannot grow with the store.
- Our screen: 6 queries or fewer; it never counts all orders on load (the total is counted when Export is pressed).
- **v0.2:** the new filters add 0 queries to our screen (the shipping-method choices come from WooCommerce's registered methods, the coupon codes are typed, not listed) and nothing to any other page. Summary by product: peak memory depends on the number of distinct products and currencies, not orders; a test compares a large and a small fixture with the same products, within 10%.

## 9. Compatibility and tests
- WordPress oldest-supported, most-common and newest; WooCommerce current and one back; HPOS on with sync off, and HPOS off; multisite (each store exports its own); alongside the factory's WooCommerce conflict set.
- PHPUnit: every column against a fixture order (taxes with two rates, a fee, a coupon, a partial refund, a full refund, a guest order, an order in a second currency); both layouts; refund rows; the formula guard; quoting of commas, quotes and newlines; BOM and separators; date ranges by each date type and across a timezone boundary; profiles saved and loaded; file expiry; the download handler refuses a wrong nonce, a wrong user and a guessed name.
- Playwright: Export now with the starter profile → the downloaded file's rows match the fixture orders; add personal columns → they appear and are marked; cancel mid-export; a direct request to the file's address is refused; the org pain suite (+0 on the front end and checkout, one menu, no nags).
- Large fixture: the export completes in batches, the row count equals the order count, and memory holds (§8). A test with HPOS on and the posts table emptied of orders proves Must never 3.
- **v0.2 tests.** PHPUnit: coupon filter (one code, several, different case, none matching); shipping-method filter (one, several, an order with no shipping line); both combined with product, payment method and dates; saved in a profile and loaded; the CLI honours them. `Summary`: totals per product and currency against the fixture orders, a variation under its product, a partial and a full refund (negative quantity and amount), an order in a second currency (separate rows, never summed), the resumed second batch gives the same rows as one batch, the working file is gone after finish and cancel, the formula guard on product names, no personal column offered. Playwright: set a coupon filter and a shipping-method filter → Preview and the file hold only matching orders; choose Summary by product → the file's rows equal the fixture's totals; a user without the capability gets no filter or layout controls and the routes refuse.
- **v0.3 tests.** PHPUnit `ProfileEditorTest`: Format row with CSV checked for the starter; saving `xlsx` keeps delimiter, BOM and line ending; an Excel profile renders the CSV-only rows hidden; an unknown format is CSV; with the zip class missing no Excel radio is printed and the explanation appears, and a saved Excel profile keeps its format. Playwright `export-excel.spec.ts`: choose Excel (Delimiter disappears), save, export, Download → the name ends `.xlsx` and the file starts `PK`.

## 10. Privacy, security, install
- **Outside connections: none.**
- An export may hold personal data when the owner chooses those columns: files are private, expire after 24 hours, and are removed on uninstall. Nothing is copied into the database.
- Deactivate: nothing changes in the store; files and profiles kept. Our scheduled work stops: the daily clean-up and any pending batch, and an export left running is marked cancelled ("Stopped because the plugin was deactivated.").
- Uninstall removes, on every site, every `perfexport_` option and transient, our cron events, pending batches (when Action Scheduler is still loaded) and the exports folder, unless that site ticked "Keep data": a checkbox at the bottom of the export screen, "Keep profiles and past exports when the plugin is deleted", stored as `perfexport_keep_data` (unticked by default, provisional: Mike reviews it at the release gate). Uninstall deletes the export files on every site, even one that keeps its data: they are temporary and may hold personal data (provisional, planner 2026-12-31; Mike reviews at the release gate).

## 11. Decisions for Mike (the lead's recommendations; approving the PR accepts them)
1. **Name and slug: "Performant Order Export for WooCommerce", `performant-order-export-for-woocommerce`.** NAMING.md says to add "for WooCommerce" where that is how people search, and every competitor's name does. The slug can never be changed, so this one matters; the repo can still be `performant-order-export`.
2. **Saved profiles are free and unlimited.** Schedules, destinations and accounting formats are Pro.
3. **Personal columns are off in the starter profile** and marked in the picker.
4. **Export files expire after 24 hours.**
5. **Batches of 200 orders.**
6. **CSV only in v0.1**; Excel follows, free (Decision 8).
7. **Menu:** WooCommerce → Order Export.
8. **Excel (XLSX) is free, in the first release after v0.1** (Mike, 12-16 18:36: "Yes I accept those recommendations as they more closely align with our brand and strategy"). The leader exports Excel for free, and a bookkeeper asking for "an Excel file" is the commonest case. It waits for v0.1 only because it needs a writer: ours (Decision 10), so it adds no dependency. XML, JSON, PDF and HTML are not planned. Pro stays schedules, destinations and accounting formats.
9. **Parity additions to v0.1 (12-16):** rename column labels, product attribute and product custom-field columns, filters by product and payment method, exporting the orders ticked in the Orders list, and a five-row preview. All are in the leader's free version and none needs a decision beyond this line.
10. **Excel (XLSX) is v0.3, written by our own small writer: no library** (Mike, 12-25 22:56 Toronto: "Reccommend Answer C"). This replaces the 12-25 19:19 answer to approve one Strauss-prefixed library. No library is added, so the plugin keeps PHP 8.0 and bundles nothing; there is no PHP-version question.
    - **`XlsxWriter`** (one class) streams each batch's rows into the sheet's XML and zips the parts with PHP's `ZipArchive`, as `BatchWriter` does for CSV. A batch never sits in memory as a sheet (§5.1).
    - **`XlsxPackage`** (one class) packages the finished sheet and the fixed parts into the .xlsx with `ZipArchive`, in constant memory; `XlsxWriter::package()` delegates to it.
    - **Scope:** text, numbers and dates only; no styles, formulas, charts or merged cells.
    - **Formula guard (§5.5):** a cell that starts with `=`, `+`, `-` or `@` is written as text, as the CSV export already guards.
    - **`ext-zip` missing:** the Excel choice is not offered, and the screen says why.
    - Until v0.3 ships, CSV only. The writer needs no `composer.json` change. Its build and tests are for the v0.3 issues.
11. **Summary by customer is not in v0.2 (v0.2).** It would put customer identity in a report. Recommendation: leave it out; if users ask, group by customer id with the name as a personal column the owner must choose.

## 12. Version 0.2: states and behaviours (v0.2)
Permission for everything below: the `perfexport_capability` capability (§7); a user without it sees no control and the REST routes refuse with 403. Test coverage: §9, "v0.2 tests".

**F9 More filters** (components: `Query`, `Admin\FilterRows`)
- Empty: no coupon typed and no method ticked means no filter; the export is as in v0.1.
- Error: a coupon code that no order used matches nothing and is not an error; a shipping method WooCommerce no longer registers but a saved profile still holds is shown as "(unavailable)" and still filters. Nothing matching: the screen says "No orders match these filters." and Export is disabled; the CLI exits 1 with "No orders match." and writes no file.
- Given a coupon code `SPRING` typed in lower case, when the owner presses Preview, then only orders that used `SPRING` appear.
- Given two methods ticked, when the export runs, then every order with a shipping line of either method is written, once.
- Given a coupon, a shipping method and a product, when exported, then an order must match all three.
- Given a profile saved with these filters, when it is loaded or run from the CLI, then the same filters apply.
- Given a user without the capability, when they request the export screen, then they see no filter and the routes refuse.

**F10 Summary by product** (components: `Summary`, `ExportJob`, `BatchWriter`, `Admin\ProfileOptions`)
- Empty: no order in the filters means no file and the screen says "No orders match these filters."; an order with no line items adds no row. Cancel leaves no file and no working file.
- Error: if the working file cannot be written, the export stops with "Could not save the running totals; nothing was exported." and leaves no file; a failure mid-way deletes the working file.
- Given two orders for the same product, when exported, then one row shows the summed quantity and line total in that currency.
- Given the same product sold in two currencies, when exported, then two rows, one per currency, never summed.
- Given a refunded item, when exported, then the refunded quantity and amount appear on that product's row.
- Given more orders than one batch, when the export finishes, then the rows equal those of a single batch.
- Given the layout is chosen, when the owner opens the column picker, then no personal column is offered.
- Given Summary by product is chosen in the profile editor, then the column picker and the order-columns and refunds groups are hidden, one line lists the fixed columns, and the profile's saved columns are kept for switching back.
- Given a summary profile, when the owner presses Preview, then the first 5 rows of a summary of at most the first 50 matching orders (by ascending order id) are shown, with "Preview totals cover at most the first 50 matching orders."
- Given a product name starting with `=`, when written, then the formula guard neutralises it.

## 12a. Version 0.3: states and behaviours (v0.3)
Permission: the `perfexport_capability` capability; without it there is no editor. Test coverage: §9, "v0.3 tests".

**F11 Excel** (components: `Admin\ProfileOptions`, `Admin\ProfileActions`, `XlsxWriter`, `ExportJob`)
- Empty: a new or starter profile is CSV; an unknown posted format is CSV.
- Error: without PHP's zip extension (ZipArchive) the "Excel (.xlsx)" choice is not shown, and the editor says "Excel needs PHP's zip extension (ZipArchive), which this server doesn't have. Ask your host to enable it." A profile already saved as Excel keeps its format; its export is refused at the start with "Excel export needs PHP's zip extension (ZipArchive). Choose CSV in the profile, or ask your host to enable it." A sheet over 1,048,576 rows stops with the row-limit message and leaves no file.
- Given Excel is chosen, then Delimiter, Line endings, BOM, Decimal separator and Dates are hidden (on render and live), their saved values are kept for switching back to CSV, and one line says "Excel stores amounts as numbers and dates as dates; your spreadsheet shows them in its own format."
- Given an Excel profile, when exported or downloaded, then the file ends `.xlsx` and is a zip; money is a number and a date is a date.
- Given a profile with late tax-rate columns, then the header, written last, includes them.
- Given an Excel profile, when run from WP-CLI, then `--output` receives an .xlsx file.
- The export screen has no format control; the profile decides.

## 13. Open questions (v0.2)
- The leader's page says "filter by product, payment method and more" without listing the rest; F9 picks coupon and shipping method as not personal and read-only. Which others people expect is unknown.
- Whether people want the summary by product in the same screen or as its own report is unknown (the parity row says "ask users first"); F10 puts it in the profile as a layout.
