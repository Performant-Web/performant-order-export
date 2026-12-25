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

== Frequently Asked Questions ==

= Can I export from the command line (WP-CLI)? =

Yes. `wp performant-orders export --profile=Bookkeeping --from=2026-01-01 --to=2026-03-31 --output=/path/to/q1.csv` writes the same file the export screen would, straight to the path, in batches, so memory stays flat on big stores. `--profile` takes a profile's name or id. `--from` and `--to` (YYYY-MM-DD) are optional and use the profile's date type. `--status=completed,processing` replaces the profile's statuses. The file must not exist yet: an export never overwrites one. If nothing matches, the command exits 1 with "No orders match." and writes no file. On a multisite network, `--url` picks the store.

= Where do I get help, and what should I send? =

Open WooCommerce → Order Export, follow "Copy diagnostics" at the foot of the screen, press Copy diagnostics and paste your diagnostics into your support request. The block holds versions, settings and any problems found, each with its fix; no customer, order, user, profile or file names. Nothing is sent from your site: you choose where to paste it. The same facts are in Tools → Site Health → Info, under "Performant Order Export".

= For developers: can I add a column or change a row? =

Yes, with two filters. `perfexport_columns` adds a column to the picker and to exports; return the array with your `Column` added, keyed by its key. Mark it personal (the fourth argument) if it holds personal data:

`add_filter( 'perfexport_columns', function ( $columns ) {
    $columns['gift_note'] = new \Performant\OrderExport\Column( 'gift_note', 'Gift note', 'order', true, fn( $order ) => $order->get_meta( '_gift_note' ) );
    return $columns;
} );`

`perfexport_row` changes a row before it is written: it gets the cells in column order, the order and the column keys, and must return an array:

`add_filter( 'perfexport_row', function ( $row, $order, $keys ) {
    $i = array_search( 'status', $keys, true );
    if ( false !== $i ) {
        $row[ $i ] = strtoupper( (string) $row[ $i ] );
    }
    return $row;
}, 10, 3 );`

== Changelog ==

= 0.1.0 =
* In development.
* Refund amounts with refunds as rows are written as plain negative numbers (-10.00, or -10,00 with the decimal comma), not prefixed with an apostrophe. Text that is not exactly a signed decimal is still guarded against formulas.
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
* WP-CLI: `wp performant-orders export --profile=<name> [--from=<date>] [--to=<date>] [--status=<list>] --output=<path>` writes an export straight to a file, in batches, with a progress bar. It never overwrites a file, and a failed export leaves no partial file. It applies the profile's coupon and shipping-method filters too, and a run that matches no order exits 1 with "No orders match." and writes no file.
* Copy diagnostics (a link at the foot of the export screen) and a Performant Order Export section in Site Health → Info: versions, HPOS, profiles' shapes, the exports folder, the last export, the batch queue, the theme and plugins, and any problem found with its cause, fix and guide. Nothing personal, and nothing leaves your site.
* Deactivating stops the daily clean-up and any export still running; your profiles and files stay. Deleting the plugin removes its settings, profiles and export files on every site, unless you tick "Keep profiles and past exports when the plugin is deleted" at the bottom of the export screen.
