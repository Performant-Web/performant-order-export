=== Performant Order Export for WooCommerce ===
Tags: woocommerce, order export, csv, export orders, bookkeeping
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export WooCommerce orders to CSV with exactly the columns your bookkeeper wants. Big stores export without timeouts.

== Description ==

Performant Order Export for WooCommerce is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Line-item columns: name, SKU, quantity, price, line totals and tax, and any product attribute or product meta key typed by name.
* Layouts: one row per order (line items joined with " | ") or one row per line item, order columns on every item row or the first only, refunds as rows with negative amounts or as columns; decimal comma or point; ISO 8601 or the site's date format. Developers can change a row with the `perfexport_row` filter.
* Saved profiles, free and unlimited: columns (with your own labels) and their order, layout, filters and file options. A starter profile, "Bookkeeping", holds the money columns and no personal data.
* Export files are kept private: random names in a folder that refuses direct requests (with a PHP exit stub for servers that ignore .htaccess), deleted after 24 hours by a daily clean-up.
* Past exports: the last 10 finished exports under the form, with when, profile, orders, rows, size, who ran it and when the file expires; Download and Delete until it does.
* Exports run in the background in batches of 200 orders (or 20 seconds), with progress and Cancel; a failed export shows its error. Tax by rate gives one column per store tax rate. A rate deleted since that an exported order still holds gets its own column at the end, and every row has as many cells as the header. Developers can change the batch with the `perfexport_batch_size` and `perfexport_batch_seconds` filters.
* Export routes for the export screen: start, progress, cancel, and a preview of the first 5 rows. Only users who may manage WooCommerce (filter `perfexport_capability`) can use them.
* The export screen, WooCommerce → Order Export: pick a profile, a date range (created, paid or completed), statuses, currency, payment method and product; Preview shows the first 5 rows; Export shows progress with Cancel, and a Download button when done.
* The profile editor (New profile, Edit profile on the export screen): pick columns by group, with personal data marked; add order meta, product attribute and product meta keys by name; order and rename the columns in your file; choose the layout, the file options and the saved filters; save, save as a new profile, or delete.
* "Export with Order Export" in the Orders list's bulk actions: tick orders, choose it, and the export screen exports exactly those orders, whatever their status, with the profile you pick.
