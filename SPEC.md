# SPEC: Performant Order Export for WooCommerce

| Field | Value |
| --- | --- |
| Slug | `performant-order-export-for-woocommerce` (Decision 1; free on WordPress.org "when checked" per the research, 2026-12-06; recheck before the repo is created) |
| Status | approved (Mike, 2026-12-16, planning chat: 17:58 "all approved"; 18:36 the parity decisions in §11) |
| Category | store-operations |
| Last updated | 2026-12-16 |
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
| Excel (XLSX), XML, JSON, PDF, HTML | Excel: later, free (the first release after v0.1); the others: not doing | Decision 8 |
| Summary reports grouped by product or customer | later | a report, not an export; ask users first |
| Saved profiles | v0.1 (their page describes none for free) | F4 |
| Schedules, destinations | Pro candidate (theirs too) | §6 |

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
- **F7 WP-CLI.** `wp performant-orders export --profile=<name> --from=<date> --to=<date> [--status=] --output=<path>`, streaming straight to the path: `--profile` matches a profile id, then a name in any case; `--from` and `--to` (Y-m-d, by the profile's date type) are each optional; `--status` is a comma-separated list, with or without `wc-` (default: the profile's statuses); the profile's other filters apply. The rows are the export screen's, written in batches of `perfexport_batch_size`, with a progress bar on a terminal and `Success: Wrote N orders (M rows) to <path>.` at the end. The file is created, never overwritten; an unknown profile or status, a bad date, an existing or unwritable file, or a failure mid-way exits 1 and leaves no file. No history entry, no exports folder.
- **F8 Developers and support.** Filters `perfexport_columns` (add a column) and `perfexport_row` (change a row); the Copy diagnostics block (CORE C8).

**Pro (later, candidates):** scheduled exports to email, SFTP or Google Sheets; accounting formats (QuickBooks, Xero and others); "only orders since the last export".

**Not in v0.1, and why:** importing orders (another product); products, customers or coupons as their own exports (ask first whether people want them); Excel (free, next release: Decision 8).

## 7. Design
- **Components** (one class each): `Columns` (the registry: key, label, group, personal or not, how to read it from an order; the tax-by-rate, refund, line-item and customer groups live in `Columns\TaxColumns`, `Columns\RefundColumns`, `Columns\ItemColumns` and `Columns\CustomerColumns` to keep it short) and `Column` (one entry of it, the value object `Rows` and the picker read; its scope is `order`, read from the order, or `item`, read from one line item: `attr:<name>` takes a variation's stored attribute, else the product's, and `pmeta:<key>` the variation's meta, then the parent's), `Profile` and `Profiles` (stored as one option, `perfexport_profiles`, not autoloaded), `Query` (filters to pages of order ids through `wc_get_orders()`), `Rows` (an order to one or many rows), `CsvWriter` (quoting, separators, BOM, the formula guard), `ExportJob` (start, progress, cancel, the lock; its per-batch and per-order writing is `BatchWriter`), `ExportColumns` (the job's columns: the profile's keys with tax by rate expanded, rates found later added at the end, and the final header; when rates were found later, rows written before them get empty cells so every row is as wide as the header), `Files` (folder, names, expiry, deny rules for Apache and a fallback PHP-served path for nginx), `Download` (the authenticated handler), `Admin\ExportRest` (the REST routes under `perfexport/v1` the export screen calls: start, progress, cancel, and the five-row preview; every route needs the `perfexport_capability` capability, `manage_woocommerce` by default), `History` (the last 10 finished exports in `perfexport_history`; the oldest's file is deleted as it falls off), `Admin\ExportScreen` (its filter rows, shared with the profile editor, are `Admin\FilterRows`), `Admin\PastExports` (the export screen's "Past exports" section and its admin-post Delete, `perfexport_delete_export`), `Admin\BulkExport` (the Orders list's bulk action, "Export with Order Export", on both order stores: the ticked ids go in the user's transient `perfexport_selection_<user_id>` for an hour, and the export screen's `selection=1` mode exports exactly those, whatever their status, forgetting them once the export starts), `Admin\ProfileEditor` (a view of the export screen, `view=profile`; its layout, file and column-row controls live in `Admin\ProfileOptions`, and its admin-post save and delete in `Admin\ProfileActions`), `Cli` (`wp performant-orders export`, F7: writes to the owner's path with `BatchWriter`'s per-order writer, without the job runner), `Diagnostics` (F8, CORE C8: the Copy diagnostics facts by section and the plain-text block, in English, nothing personal, each detected problem with its cause, fix and guide), `SiteHealth` (the same facts in Site Health → Info, section `performant-order-export`, admin only), `Admin\SupportView` (the export screen's `view=support`, linked as "Copy diagnostics": the block in a read-only textarea and a Copy button; the facts are built only there and in Site Health), `Lifecycle` (deactivation, uninstall on every site, and the "Keep data" checkbox with its admin-post save, `perfexport_keep_data`); CORE C1 (with the HPOS declaration), C5, C8.
- **Data.** Options `perfexport_profiles` and `perfexport_history` (the last 10), neither autoloaded. Files in `uploads/performant-order-export/`. No table.
- **Amounts** come from the order's own stored totals, never recomputed; tax columns from the order's tax lines.
- **Capability** `manage_woocommerce` for everything (filterable).

## 8. Performance budget
- Front-end page loads, checkout, and admin screens other than ours: +0 queries, 0 bytes of our code (PR gate).
- An export batch: 200 orders or 20 seconds, whichever comes first.
- Memory: peak memory for an export of the large fixture is within 10% of the peak for the small fixture (a test compares them), so it cannot grow with the store.
- Our screen: 6 queries or fewer; it never counts all orders on load (the total is counted when Export is pressed).

## 9. Compatibility and tests
- WordPress oldest-supported, most-common and newest; WooCommerce current and one back; HPOS on with sync off, and HPOS off; multisite (each store exports its own); alongside the factory's WooCommerce conflict set.
- PHPUnit: every column against a fixture order (taxes with two rates, a fee, a coupon, a partial refund, a full refund, a guest order, an order in a second currency); both layouts; refund rows; the formula guard; quoting of commas, quotes and newlines; BOM and separators; date ranges by each date type and across a timezone boundary; profiles saved and loaded; file expiry; the download handler refuses a wrong nonce, a wrong user and a guessed name.
- Playwright: Export now with the starter profile → the downloaded file's rows match the fixture orders; add personal columns → they appear and are marked; cancel mid-export; a direct request to the file's address is refused; the org pain suite (+0 on the front end and checkout, one menu, no nags).
- Large fixture: the export completes in batches, the row count equals the order count, and memory holds (§8). A test with HPOS on and the posts table emptied of orders proves Must never 3.

## 10. Privacy, security, install
- **Outside connections: none.**
- An export may hold personal data when the owner chooses those columns: files are private, expire after 24 hours, and are removed on uninstall. Nothing is copied into the database.
- Deactivate: nothing changes in the store; files and profiles kept. Our scheduled work stops: the daily clean-up and any pending batch, and an export left running is marked cancelled ("Stopped because the plugin was deactivated.").
- Uninstall removes, on every site, every `perfexport_` option and transient, our cron events, pending batches (when Action Scheduler is still loaded) and the exports folder, unless that site ticked "Keep data": a checkbox at the bottom of the export screen, "Keep profiles and past exports when the plugin is deleted", stored as `perfexport_keep_data` (unticked by default, provisional: Mike reviews it at the release gate).

## 11. Decisions for Mike (the lead's recommendations; approving the PR accepts them)
1. **Name and slug: "Performant Order Export for WooCommerce", `performant-order-export-for-woocommerce`.** NAMING.md says to add "for WooCommerce" where that is how people search, and every competitor's name does. The slug can never be changed, so this one matters; the repo can still be `performant-order-export`.
2. **Saved profiles are free and unlimited.** Schedules, destinations and accounting formats are Pro.
3. **Personal columns are off in the starter profile** and marked in the picker.
4. **Export files expire after 24 hours.**
5. **Batches of 200 orders.**
6. **CSV only in v0.1**; Excel follows, free (Decision 8).
7. **Menu:** WooCommerce → Order Export.
8. **Excel (XLSX) is free, in the first release after v0.1** (Mike, 12-16 18:36: "Yes I accept those recommendations as they more closely align with our brand and strategy"). The leader exports Excel for free, and a bookkeeper asking for "an Excel file" is the commonest case. It waits for v0.1 only because it needs a writer library, which is a dependency decision of its own (`needs-human`, STANDARDS §10.1). XML, JSON, PDF and HTML are not planned. Pro stays schedules, destinations and accounting formats.
9. **Parity additions to v0.1 (12-16):** rename column labels, product attribute and product custom-field columns, filters by product and payment method, exporting the orders ticked in the Orders list, and a five-row preview. All are in the leader's free version and none needs a decision beyond this line.
