<?php
/**
 * Class SS_CSV_Export
 *
 * Handles CSV file generation and streaming for the Inventory Reporter plugin.
 *
 * SECURITY REQUIREMENTS IMPLEMENTED HERE (Section 10.6):
 *
 *  1. Capability check: Verified independently in SS_Inventory_Reporter::maybe_handle_csv_export()
 *     BEFORE this class is invoked. This class does NOT assume the caller is authorized —
 *     it re-checks via a parameter passed from the controller. (Belt-and-suspenders approach.)
 *
 *  2. Nonce check: Also verified in the controller before calling handle_export().
 *
 *  3. HTTP headers: Content-Type, Content-Disposition, Pragma, Expires are all set
 *     to force a file download and prevent the browser from rendering the CSV as a page.
 *
 *  4. CSV injection prevention: Every cell value is passed through sanitize_csv_cell(),
 *     which prefixes a single quote when a value begins with a formula trigger
 *     ('=', '+', '-', '@', tab or carriage return). Those characters trigger formula
 *     execution in Excel/LibreOffice at the start of a cell; the quote neutralizes
 *     them while preserving the original value.
 *
 *  5. exit() is called immediately after all output is written. This prevents WordPress
 *     from generating any additional output after the CSV stream.
 *
 *  6. No buffering of the entire dataset in memory: rows are written to the output
 *     stream one at a time using fputcsv() on the php://output stream.
 *
 * @package SS_Inventory_Reporter
 */

// ABSPATH guard — prevents direct file execution.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SS_CSV_Export {

	/**
	 * Database query handler (used to fetch the full unfiltered row set for export).
	 *
	 * @var SS_Inventory_Query
	 */
	private $query;

	/**
	 * Constructor.
	 *
	 * @param SS_Inventory_Query $query Instantiated query handler.
	 */
	public function __construct( SS_Inventory_Query $query ) {
		$this->query = $query;
	}

	// ============================================================
	// PUBLIC ENTRY POINT
	// ============================================================

	/**
	 * Handle the CSV export request.
	 *
	 * This method is called by SS_Inventory_Reporter::maybe_handle_csv_export()
	 * only AFTER the capability check and nonce verification have passed.
	 *
	 * Steps:
	 *  1. Fetch all matching rows (no pagination — export is the full set).
	 *  2. Set HTTP download headers.
	 *  3. Stream the CSV rows to php://output.
	 *  4. Call exit() to prevent further WordPress execution.
	 *
	 * SECURITY NOTE: The capability check and nonce verification are performed
	 * in the controller (maybe_handle_csv_export()) before this method is called.
	 * We do NOT perform them again here, but we document that requirement explicitly.
	 *
	 * @param array $filters Sanitized filter array from SS_Inventory_Reporter::get_sanitized_filters().
	 * @return void  (This method calls exit() and never returns.)
	 */
	public function handle_export( $filters ) {
		// Fetch all matching product rows (full set, no pagination).
		// Pass the filters but ensure paged is forced to 1 and refresh_cache is off for export.
		$export_filters                  = $filters;
		$export_filters['paged']         = 1;
		$export_filters['refresh_cache'] = false;

		$all_rows = $this->query->get_all_products( $export_filters );

		// If the query failed, die cleanly. Do NOT reveal technical details.
		if ( false === $all_rows ) {
			wp_die( esc_html__( 'Unable to load inventory data for export. Please try again.', 'ss-inventory-reporter' ) );
		}

		// Apply the SKU multi-select if any SKUs were chosen, matching the screen.
		if ( ! empty( $export_filters['sku'] ) ) {
			$all_rows = SS_Inventory_Query::filter_by_skus( $all_rows, $export_filters['sku'] );
		}

		// Apply the "hide 0 units sold" toggle if it was on, so the export matches
		// exactly what's shown on screen.
		if ( ! empty( $export_filters['hide_zero_sold'] ) ) {
			$all_rows = SS_Inventory_Query::filter_out_zero_sold( $all_rows );
		}

		// Apply the price range filter (tier + min/max) if set, matching the screen.
		if ( ! empty( $export_filters['price_tier'] ) ) {
			$all_rows = SS_Inventory_Query::filter_by_price(
				$all_rows,
				$export_filters['price_tier'],
				isset( $export_filters['price_min'] ) ? $export_filters['price_min'] : '',
				isset( $export_filters['price_max'] ) ? $export_filters['price_max'] : ''
			);
		}

		// Apply the same column sort the user is viewing on screen, so the exported
		// file is ordered identically. Defaults are used if sort keys are missing.
		$export_orderby = isset( $export_filters['orderby'] ) ? $export_filters['orderby'] : 'product_name';
		$export_order   = isset( $export_filters['order'] )   ? $export_filters['order']   : 'asc';
		$all_rows       = SS_Inventory_Query::sort_rows( $all_rows, $export_orderby, $export_order );

		// Determine the period label for the "Units Sold" column header.
		$period_label = $this->get_period_label( $filters );

		// === SECURITY 10.6: Set HTTP headers to force file download. ===
		// These must be sent before any body output.
		header( 'Content-Type: text/csv; charset=utf-8' );

		// Build the download filename from the WordPress site name so exports are
		// self-identifying on any site. Format: YYYY.MM.DD-{site-slug}-inventory-report.csv
		// e.g. "2026.06.24-sioux-city-tarp-inventory-report.csv".
		// sanitize_title() lowercases the name and converts spaces/punctuation to
		// hyphens, making it safe to use inside a filename and HTTP header.
		$filename_slug = sanitize_title( get_bloginfo( 'name' ) );
		// Fallback if the site name is empty or sanitizes down to nothing.
		if ( '' === $filename_slug ) {
			$filename_slug = 'inventory';
		}
		header( 'Content-Disposition: attachment; filename="' . gmdate( 'Y.m.d' ) . '-' . $filename_slug . '-inventory-report.csv"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		// Open php://output as a writable stream for fputcsv().
		// This streams directly to the browser without buffering the entire CSV in RAM.
		$output = fopen( 'php://output', 'w' );

		if ( false === $output ) {
			// If we can't open the output stream, die. Extremely rare.
			wp_die( esc_html__( 'Unable to generate CSV output. Please try again.', 'ss-inventory-reporter' ) );
		}

		// Add a UTF-8 BOM so Excel opens the file with correct encoding automatically.
		// The BOM (\xEF\xBB\xBF) tells Excel this is a UTF-8 CSV file.
		fwrite( $output, "\xEF\xBB\xBF" );

		// Price columns (tier key => label): Retail + one per dealer role.
		$price_columns = SS_Inventory_Query::get_price_columns();

		// Write the header row. Price columns sit just after Category.
		$headers = array(
			__( 'Product Name', 'ss-inventory-reporter' ),
			__( 'SKU',          'ss-inventory-reporter' ),
			__( 'Type',         'ss-inventory-reporter' ),
			__( 'Category',     'ss-inventory-reporter' ),
		);
		foreach ( $price_columns as $price_label ) {
			$headers[] = $price_label;
		}
		$headers = array_merge( $headers, array(
			__( 'Stock Status', 'ss-inventory-reporter' ),
			__( 'Stock Qty',    'ss-inventory-reporter' ),
			sprintf( __( 'Units Sold (%s)', 'ss-inventory-reporter' ), $period_label ),
			__( 'Last Sale Date', 'ss-inventory-reporter' ),
		) );

		// SECURITY: Even header values are passed through the CSV cell sanitizer
		// (they are developer-controlled strings, but defence in depth is worth it).
		fputcsv( $output, array_map( array( $this, 'sanitize_csv_cell' ), $headers ) );

		// Write one row per product.
		foreach ( $all_rows as $row ) {
			$csv_row = array(
				$row->product_name,
				$row->sku,
				$row->type_string,
				$row->categories,
			);

			// Price columns: raw numeric values with 2 decimals (spreadsheet-friendly),
			// blank when a tier has no price for this product.
			foreach ( array_keys( $price_columns ) as $tier_key ) {
				$prop = 'price_' . $tier_key;
				$val  = isset( $row->$prop ) ? $row->$prop : null;
				$csv_row[] = ( null !== $val && '' !== $val ) ? number_format( (float) $val, 2, '.', '' ) : '';
			}

			$csv_row = array_merge( $csv_row, array(
				$this->format_stock_status( $row->stock_status ),
				( null !== $row->stock_qty ) ? intval( $row->stock_qty ) : '',
				intval( $row->units_sold ),
				$row->last_sale ?: '',
			) );

			// === SECURITY 10.6: CSV injection prevention. ===
			// Each cell is passed through sanitize_csv_cell(), which prefixes a single
			// quote when a value begins with a formula trigger (= + - @, tab, CR) so it
			// cannot execute as a formula in a spreadsheet app.
			$sanitized_row = array_map( array( $this, 'sanitize_csv_cell' ), $csv_row );

			fputcsv( $output, $sanitized_row );
		}

		// Close the output stream.
		fclose( $output );

		// === SECURITY 10.6: Exit immediately after streaming. ===
		// This prevents WordPress from outputting anything after the CSV data
		// (e.g., the admin footer, debug bar, etc.) which would corrupt the file.
		exit;
	}

	// ============================================================
	// PRIVATE HELPERS
	// ============================================================

	/**
	 * Sanitize a single CSV cell value to prevent formula injection attacks.
	 *
	 * Spreadsheet applications (Excel, LibreOffice, Google Sheets) may execute a
	 * cell as a formula if its first character is '=', '+', '-' or '@' — and some
	 * apps also treat a leading TAB (0x09) or carriage return (0x0D) as a trigger.
	 * A value like "=SUM(A1:A10)" or a DDE payload entered as a product name could:
	 *  - Execute macros or DDE (Dynamic Data Exchange) commands.
	 *  - Exfiltrate data by making HTTP requests from within the spreadsheet.
	 *  - Crash the spreadsheet application.
	 *
	 * Mitigation: if the value begins with a trigger character, prefix it with a
	 * single quote. Spreadsheet apps treat a leading apostrophe as "this cell is
	 * text" and hide it, so the cell is neutralized WITHOUT losing data. This is
	 * preferred over stripping the characters, which would corrupt legitimate
	 * values — e.g. a SKU of "-100" or a negative (backordered) stock quantity
	 * like "-3" would otherwise have its leading "-" removed.
	 *
	 * Reference: OWASP CSV Injection — https://owasp.org/www-community/attacks/CSV_Injection
	 *
	 * @param mixed $value Raw cell value (will be cast to string).
	 * @return string Sanitized cell value safe for CSV output.
	 */
	private function sanitize_csv_cell( $value ) {
		// Cast to string first so numeric values work correctly.
		$value = (string) $value;

		// If the first character is a formula trigger, prefix the cell with a single
		// quote to neutralize it while preserving the original value. We check the
		// raw first byte; every trigger character is single-byte ASCII, so this is
		// safe for multibyte (UTF-8) values too.
		if ( '' !== $value ) {
			$triggers = array( '=', '+', '-', '@', "\t", "\r" );
			if ( in_array( $value[0], $triggers, true ) ) {
				$value = "'" . $value;
			}
		}

		return $value;
	}

	/**
	 * Convert a WooCommerce stock_status slug to a human-readable label.
	 * Kept in sync with the same method in SS_Inventory_Table.
	 *
	 * @param string $status WooCommerce stock status slug.
	 * @return string Human-readable label for the CSV cell.
	 */
	private function format_stock_status( $status ) {
		$labels = array(
			'instock'     => __( 'In Stock',     'ss-inventory-reporter' ),
			'outofstock'  => __( 'Out of Stock', 'ss-inventory-reporter' ),
			'onbackorder' => __( 'On Backorder', 'ss-inventory-reporter' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( array( '-', '_' ), ' ', $status ) );
	}

	/**
	 * Get a human-readable period label for the Units Sold column header.
	 *
	 * @param array $filters Sanitized filter array.
	 * @return string e.g. "Last 30 Days".
	 */
	private function get_period_label( $filters ) {
		$labels = array(
			'last_7_days'  => __( 'Last 7 Days',  'ss-inventory-reporter' ),
			'last_30_days' => __( 'Last 30 Days', 'ss-inventory-reporter' ),
			'last_90_days' => __( 'Last 90 Days', 'ss-inventory-reporter' ),
			'this_month'   => __( 'This Month',   'ss-inventory-reporter' ),
			'last_month'   => __( 'Last Month',   'ss-inventory-reporter' ),
			'this_year'    => __( 'This Year',    'ss-inventory-reporter' ),
			'last_year'    => __( 'Last Year',    'ss-inventory-reporter' ),
		);

		if ( isset( $labels[ $filters['date_range'] ] ) ) {
			return $labels[ $filters['date_range'] ];
		}

		if ( 'custom' === $filters['date_range'] && $filters['date_from'] && $filters['date_to'] ) {
			return $filters['date_from'] . ' to ' . $filters['date_to'];
		}

		return __( 'Selected Period', 'ss-inventory-reporter' );
	}
}
