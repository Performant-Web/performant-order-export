=== Performant Order Export for WooCommerce ===
Contributors: performantweb
Tags: woocommerce, order export, csv, export orders, bookkeeping
Requires at least: 6.8
Tested up to: 7.2
WC requires at least: 11.2
WC tested up to: 11.4.1
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export WooCommerce orders to CSV with exactly the columns your bookkeeper wants. Big stores export without timeouts.

== Description ==

Choose the columns, their order and their labels. Choose one row per order or one row per line item. Filter by date, status, currency, payment method, product, coupon code and shipping method. Preview the first 5 rows, then export: the export runs in the background, in batches, so a large store does not time out or run out of memory. Save each set of choices as a profile. Exports can also be run from the command line with WP-CLI.

Nothing is sent from your site.

== Frequently Asked Questions ==

= Can I export from the command line (WP-CLI)? =

Yes. `wp performant-orders export --profile=Bookkeeping --from=2026-01-01 --to=2026-03-31 --output=/path/to/q1.csv` writes the same file the export screen would, straight to the path, in batches, so memory stays flat on big stores. `--profile` takes a profile's name or id. `--from` and `--to` (YYYY-MM-DD) are optional and use the profile's date type. `--status=completed,processing` replaces the profile's statuses. The file must not exist yet: an export never overwrites one. If nothing matches, the command exits 1 with "No orders match." and writes no file. An Excel profile writes an .xlsx workbook to the path (it needs PHP's zip extension). On a multisite network, `--url` picks the store.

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

== Privacy ==

The plugin makes no outside connections and sends nothing from your site. It stores its profiles, its list of past exports and its settings in your WordPress database. An export holds personal data (names, email addresses, addresses) only when you choose those columns. The export file is written to your uploads folder, is private, and is deleted after 24 hours. See the changelog for what "Keep profiles and past exports" leaves behind when the plugin is deleted.

== Changelog ==

= 0.1.0 =
* First release.
* The export screen, WooCommerce → Order Export: pick a profile, a date range (by date created, paid or completed), statuses, currency, payment method, product, coupon codes and shipping methods. Preview shows the first 5 rows; Export shows progress with Cancel, and a Download button when it is done. A failed export shows its error.
* The Orders list has a bulk action, "Export with Order Export": tick orders, choose it, and the export screen exports exactly those orders, whatever their status, with the profile you pick.
* Columns, grouped in the picker: order, totals, tax by rate, shipping, coupons, refunds, line items, customer and addresses (personal data is marked), and order custom fields by key. Line-item columns are name, SKU, quantity, price, line totals and tax, and any product attribute or product custom field typed by name.
* Tax by rate gives one column per tax rate that the exported orders hold. A rate deleted since then, that an exported order still holds, gets its own column at the end. Every row has as many cells as the header.
* Layouts: one row per order (line items joined with " | "), or one row per line item with the order columns on every item row or on the first only. Refunds appear as rows with negative amounts, or as columns.
* Summary by product: one row per product and currency, with the quantity sold, the line total, the line tax, and the refunded quantity and amount. Amounts are never added up across currencies.
* Coupon code and shipping method filters, in the export screen, the profile editor and WP-CLI. A coupon filter matches orders that used any of the codes typed; a shipping method filter matches orders with a shipping line of any ticked method. Both combine with the other filters.
* File options: comma, semicolon or tab delimiter; UTF-8 with or without a byte order mark; decimal point or decimal comma; ISO 8601 or the site's date format; Windows or Unix line endings. Refund amounts are plain negative numbers (-10.00, or -10,00 with the decimal comma). A cell that a spreadsheet would run as a formula is written as text.
* Saved profiles are free and unlimited: columns with your own labels and their order, layout, filters and file options. A starter profile, "Bookkeeping", holds the order number, dates, status, currency, subtotal, discount, shipping, tax, total, refunded amount and payment method. It has no personal data.
* The profile editor (New profile, or Edit profile on the export screen): save, save as a new profile, or delete.
* Export files are kept private: random file names, in a folder that refuses direct requests (with a PHP exit stub for servers that ignore .htaccess). They can be downloaded only by users who may manage WooCommerce. A daily clean-up deletes them after 24 hours, and the clean-up also runs when a new export starts.
* Past exports: the last 10 finished exports under the export form, with when, profile, orders, rows, size, who ran it, and when the file expires. Download and Delete until it does.
* Exports run in the background in batches of 200 orders or 20 seconds, whichever comes first, with progress and Cancel. Developers can change the batch with the `perfexport_batch_size` and `perfexport_batch_seconds` filters.
* Only users who may manage WooCommerce can start, watch, cancel, preview or download an export. Developers can change who with the `perfexport_capability` filter.
* WP-CLI: `wp performant-orders export --profile=<name or id> [--from=<date>] [--to=<date>] [--status=<list>] --output=<path>` writes an export straight to a file, in batches, with a progress bar in a terminal. It never overwrites a file, and a failed export leaves no partial file. It applies the profile's filters too.
* Copy diagnostics (a link at the foot of the export screen) and a "Performant Order Export" section in Tools → Site Health → Info: versions, settings, the exports folder, the last export, the batch queue, the theme and plugin names and versions, and any problem found, with its cause and its fix. Nothing personal, and nothing leaves your site.
* Deactivating the plugin stops the daily clean-up and any export still running (that export is marked cancelled). Your profiles, past exports and files stay.
* Deleting the plugin removes its settings, profiles, past exports and export files on every site, unless you tick "Keep profiles and past exports when the plugin is deleted" at the bottom of the export screen. Files kept that way are not deleted after 24 hours once the plugin is gone: if they hold personal data, delete the folder uploads/performant-order-export yourself.
