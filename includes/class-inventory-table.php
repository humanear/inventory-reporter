<?php
/**
 * Class SS_Inventory_Table
 *
 * Renders the full Inventory Report admin page HTML.
 * Responsibilities:
 *  - Page wrapper and heading.
 *  - Summary metrics bar.
 *  - Filter toolbar (date range, category, stock status, search).
 *  - Inventory data table with pagination.
 *  - "Export to CSV" and "Refresh Data" buttons.
 *  - Error / empty-state messages.
 *
 * SECURITY (Section 10.5 — XSS Prevention):
 *  - Every value output to HTML is escaped at the point of echo/print:
 *    • Text in table cells / headings → esc_html()
 *    • Attribute values → esc_attr()
 *    • URLs → esc_url()
 *    • Integer counts / sums → intval() or absint()
 *  - The wp_nonce_field() / wp_create_nonce() calls produce trusted strings
 *    (nonce values) that do not need esc_attr — they come from WP itself.
 *    However, they are placed inside hidden form inputs so no risk exists.
 *
 * @package SS_Inventory_Reporter
 */

// ABSPATH guard — prevents direct file execution.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SS_Inventory_Table {

	/**
	 * Query class instance (used to fetch products and categories).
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
	// MAIN RENDER ENTRY POINT
	// ============================================================

	/**
	 * Render the complete admin page.
	 *
	 * Called by SS_Inventory_Reporter::render_page() after the capability check.
	 * Fetches data, then delegates to sub-render methods.
	 *
	 * @param array $filters Sanitized filter array.
	 * @return void
	 */
	public function render( $filters ) {
		// Fetch the full (un-paginated) product set.
		$all_rows = $this->query->get_all_products( $filters );

		// Collect the SKUs available in the current (category/date/stock/search) result
		// set, each mapped to its Units Sold quantity, BEFORE applying the SKU selection
		// or the hide-zero toggle. This populates the SKU column's checkbox dropdown —
		// shown as "SKU (qty)" — and always lists every SKU in the category.
		$available_skus = is_array( $all_rows ) ? SS_Inventory_Query::collect_sku_quantities( $all_rows ) : array();

		// DISPLAY filter: keep only the SKUs the user checked in the SKU dropdown.
		if ( is_array( $all_rows ) && ! empty( $filters['sku'] ) ) {
			$all_rows = SS_Inventory_Query::filter_by_skus( $all_rows, $filters['sku'] );
		}

		// Optional DISPLAY filter: hide products with zero units sold in the period.
		// Done here in PHP (post-cache) so toggling never re-queries the DB, and so the
		// summary metrics + pagination below reflect exactly what's displayed.
		if ( is_array( $all_rows ) && ! empty( $filters['hide_zero_sold'] ) ) {
			$all_rows = SS_Inventory_Query::filter_out_zero_sold( $all_rows );
		}

		// DISPLAY filter: price range on a chosen tier (Retail or a dealer role).
		if ( is_array( $all_rows ) && ! empty( $filters['price_tier'] ) ) {
			$all_rows = SS_Inventory_Query::filter_by_price(
				$all_rows,
				$filters['price_tier'],
				isset( $filters['price_min'] ) ? $filters['price_min'] : '',
				isset( $filters['price_max'] ) ? $filters['price_max'] : ''
			);
		}

		// Apply the user-selected column sort to the FULL set BEFORE paginating, so
		// sorting spans every page (not just the visible one). Display order only —
		// this runs in PHP and does not re-query the database.
		if ( is_array( $all_rows ) ) {
			$all_rows = SS_Inventory_Query::sort_rows( $all_rows, $filters['orderby'], $filters['order'] );
		}

		// Compute summary metrics from the full set.
		$metrics = ( false !== $all_rows && is_array( $all_rows ) )
			? $this->query->compute_summary_metrics( $all_rows )
			: null;

		// Apply PHP-side pagination.
		$per_page    = SS_INV_PER_PAGE;
		$total_rows  = ( is_array( $all_rows ) ) ? count( $all_rows ) : 0;
		$total_pages = ( $total_rows > 0 ) ? (int) ceil( $total_rows / $per_page ) : 1;
		$current_page = max( 1, min( $filters['paged'], $total_pages ) );
		$offset       = ( $current_page - 1 ) * $per_page;

		// Slice just the rows for this page.
		$page_rows = ( is_array( $all_rows ) )
			? array_slice( $all_rows, $offset, $per_page )
			: array();

		// A fresh nonce for generating pagination URLs and the CSV export URL.
		// (The form itself uses wp_nonce_field() inside render_filters().)
		$filter_nonce_value = wp_create_nonce( 'ss_inventory_filter' );
		$csv_nonce_value    = wp_create_nonce( 'ss_inventory_csv_export' );

		// Human-readable label for the currently selected period (used in table header).
		$period_label = $this->get_period_label( $filters );

		// Page wrapper — uses WP Admin's standard wrap class.
		echo '<div class="wrap ss-inventory-reporter">';

		// Build the page heading dynamically from the WordPress site name
		// (Settings → General → Site Title) so the report is white-label and
		// works on any site without editing code, e.g. "Acme Widgets Inventory Report".
		// translators: %s is the WordPress site name.
		$page_heading = sprintf( __( '%s Inventory Report', 'ss-inventory-reporter' ), get_bloginfo( 'name' ) );
		echo '<h1 class="wp-heading-inline">' . esc_html( $page_heading ) . '</h1>';

		echo '<hr class="wp-header-end">';

		// Render the filter toolbar.
		$this->render_filters( $filters, $csv_nonce_value );

		// If the query failed completely, show an error and stop.
		if ( false === $all_rows ) {
			echo '<div class="notice notice-error inline"><p>'
				. esc_html__( 'Unable to load inventory data. Please try again.', 'ss-inventory-reporter' )
				. '</p></div>';
			echo '</div>'; // .wrap
			return;
		}

		// Summary metrics bar.
		if ( null !== $metrics ) {
			$this->render_summary( $metrics, $period_label );
		}

		// Always render the table shell so the column-level SKU filter row stays
		// available even when the current filters return no rows. render_table()
		// shows the empty-state message inside the table body when $page_rows is empty.
		$this->render_table( $page_rows, $period_label, $filters, $filter_nonce_value, $available_skus );

		// Pagination only makes sense when there are actually rows.
		if ( ! empty( $all_rows ) ) {
			$this->render_pagination( $total_rows, $current_page, $total_pages, $filters, $filter_nonce_value );
		}

		echo '</div>'; // .wrap
	}

	// ============================================================
	// FILTER TOOLBAR
	// ============================================================

	/**
	 * Render the filter toolbar and action buttons above the table.
	 *
	 * The form uses METHOD="get" so filters appear in the URL, making the
	 * results shareable and bookmarkable. The nonce is included as a hidden
	 * input and becomes part of the GET query string on submission.
	 *
	 * SECURITY: wp_nonce_field() generates a properly escaped hidden input.
	 * The form action uses esc_url() on admin_url().
	 *
	 * @param array  $filters         Sanitized filter values (for pre-populating form).
	 * @param string $csv_nonce_value Nonce value for the CSV export URL.
	 * @return void
	 */
	private function render_filters( $filters, $csv_nonce_value ) {
		// Categories for the dropdown.
		$categories = $this->query->get_categories();

		// Build the "Refresh Data" URL (busts the transient cache).
		$refresh_url = add_query_arg( array(
			'page'          => 'ss-inventory-report',
			'refresh_cache' => '1',
		), admin_url( 'admin.php' ) );

		// Build the "Export to CSV" URL — carries all current filters, the CSV nonce,
		// AND the active sort so the file downloads in the same order shown on screen.
		$csv_params = array_merge(
			$this->build_filter_query_args( $filters ),
			array(
				'export'          => 'csv',
				'ss_export_nonce' => $csv_nonce_value,
				'orderby'         => $filters['orderby'],
				'order'           => $filters['order'],
			)
		);
		$csv_url = add_query_arg( $csv_params, admin_url( 'admin.php' ) );

		// Base page URL used for the form action and the "Reset" link.
		$base_url = admin_url( 'admin.php?page=ss-inventory-report' );

		?>
		<div class="ss-toolbar">

			<form id="ss-filter-form" method="get" action="<?php echo esc_url( $base_url ); ?>">

				<?php
				// Hidden fields required by WP Admin GET form convention.
				// 'page' is always needed to route back to our page.
				?>
				<input type="hidden" name="page" value="ss-inventory-report">

				<?php
				// Hidden flag: tells get_sanitized_filters() that the form was submitted.
				?>
				<input type="hidden" name="ss_filtered" value="1">

				<?php
				// Preserve the active sort when the filter form is submitted, so changing
				// filters doesn't silently reset the column the user sorted by.
				?>
				<input type="hidden" name="orderby" value="<?php echo esc_attr( $filters['orderby'] ); ?>">
				<input type="hidden" name="order" value="<?php echo esc_attr( $filters['order'] ); ?>">

				<?php
				// SECURITY: WordPress nonce for CSRF protection.
				// wp_nonce_field() echoes two hidden inputs: _wpnonce and _wp_http_referer.
				// We use a custom field name to avoid collision with WP's built-in.
				wp_nonce_field( 'ss_inventory_filter', 'ss_filter_nonce' );
				?>

				<div class="ss-toolbar-row">

					<?php /* ---- DATE RANGE ---- */ ?>
					<div class="ss-filter-group">
						<label for="ss-date-range"><?php esc_html_e( 'Sales Period', 'ss-inventory-reporter' ); ?></label>
						<select id="ss-date-range" name="date_range">
							<?php
							$presets = array(
								'last_7_days'  => __( 'Last 7 Days',  'ss-inventory-reporter' ),
								'last_30_days' => __( 'Last 30 Days', 'ss-inventory-reporter' ),
								'last_90_days' => __( 'Last 90 Days', 'ss-inventory-reporter' ),
								'this_month'   => __( 'This Month',   'ss-inventory-reporter' ),
								'last_month'   => __( 'Last Month',   'ss-inventory-reporter' ),
								'this_year'    => __( 'This Year',    'ss-inventory-reporter' ),
								'last_year'    => __( 'Last Year',    'ss-inventory-reporter' ),
								'custom'       => __( 'Custom Range', 'ss-inventory-reporter' ),
							);
							foreach ( $presets as $value => $label ) {
								printf(
									'<option value="%s"%s>%s</option>',
									esc_attr( $value ),
									selected( $filters['date_range'], $value, false ),
									esc_html( $label )
								);
							}
							?>
						</select>
					</div>

					<?php /* ---- CUSTOM DATE RANGE (hidden by default, shown by JS) ---- */ ?>
					<div class="ss-filter-group ss-custom-dates" id="ss-custom-date-range"
						<?php echo ( 'custom' !== $filters['date_range'] ) ? 'style="display:none"' : ''; ?>>
						<label for="ss-date-from"><?php esc_html_e( 'From', 'ss-inventory-reporter' ); ?></label>
						<input type="date" id="ss-date-from" name="date_from"
							value="<?php echo esc_attr( $filters['date_from'] ); ?>">

						<label for="ss-date-to"><?php esc_html_e( 'To', 'ss-inventory-reporter' ); ?></label>
						<input type="date" id="ss-date-to" name="date_to"
							value="<?php echo esc_attr( $filters['date_to'] ); ?>">
					</div>

					<?php /* ---- CATEGORY (multi-select checkbox list) ---- */ ?>
					<div class="ss-filter-group ss-filter-categories">
						<label><?php esc_html_e( 'Categories', 'ss-inventory-reporter' ); ?></label>
						<div class="ss-category-box">
							<?php if ( empty( $categories ) ) : ?>
								<span class="ss-category-empty"><?php esc_html_e( 'No categories found.', 'ss-inventory-reporter' ); ?></span>
							<?php else : ?>
								<?php
								// Pre-checked state: the selected category IDs come in as an array.
								$selected_cats = array_map( 'absint', (array) $filters['category'] );
								?>
								<?php foreach ( $categories as $term ) : ?>
									<label class="ss-cat-option">
										<input type="checkbox" name="category[]"
											value="<?php echo esc_attr( $term->term_id ); ?>"
											<?php checked( in_array( (int) $term->term_id, $selected_cats, true ) ); ?>>
										<span><?php echo esc_html( $term->name ); ?></span>
									</label>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
						<span class="ss-category-hint"><?php esc_html_e( 'Leave all unchecked for every category.', 'ss-inventory-reporter' ); ?></span>
					</div>

					<?php /* ---- STOCK STATUS ---- */ ?>
					<div class="ss-filter-group">
						<label for="ss-stock-status"><?php esc_html_e( 'Stock Status', 'ss-inventory-reporter' ); ?></label>
						<select id="ss-stock-status" name="stock_status">
							<?php
							$stock_options = array(
								''            => __( 'All',          'ss-inventory-reporter' ),
								'instock'     => __( 'In Stock',     'ss-inventory-reporter' ),
								'outofstock'  => __( 'Out of Stock', 'ss-inventory-reporter' ),
								'lowstock'    => __( 'Low Stock',    'ss-inventory-reporter' ),
								'onbackorder' => __( 'On Backorder', 'ss-inventory-reporter' ),
							);
							foreach ( $stock_options as $value => $label ) {
								printf(
									'<option value="%s"%s>%s</option>',
									esc_attr( $value ),
									selected( $filters['stock_status'], $value, false ),
									esc_html( $label )
								);
							}
							?>
						</select>
					</div>

					<?php /* ---- SEARCH ---- */ ?>
					<div class="ss-filter-group ss-filter-search">
						<label for="ss-search"><?php esc_html_e( 'Search', 'ss-inventory-reporter' ); ?></label>
						<input type="search" id="ss-search" name="search"
							placeholder="<?php esc_attr_e( 'Product name or SKU…', 'ss-inventory-reporter' ); ?>"
							value="<?php echo esc_attr( $filters['search'] ); ?>">
					</div>

					<?php /* ---- PRICE FILTER (tier + min/max range) ---- */ ?>
					<div class="ss-filter-group ss-filter-price">
						<label for="ss-price-tier"><?php esc_html_e( 'Price Filter', 'ss-inventory-reporter' ); ?></label>
						<div class="ss-price-controls">
							<select id="ss-price-tier" name="price_tier" class="ss-price-tier">
								<option value=""><?php esc_html_e( '— Off —', 'ss-inventory-reporter' ); ?></option>
								<?php foreach ( SS_Inventory_Query::get_price_columns() as $ptier => $plabel ) : ?>
									<option value="<?php echo esc_attr( $ptier ); ?>" <?php selected( $filters['price_tier'], $ptier ); ?>>
										<?php echo esc_html( $plabel ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<input type="number" step="0.01" min="0" name="price_min" class="ss-price-input"
								placeholder="<?php esc_attr_e( 'Min', 'ss-inventory-reporter' ); ?>"
								value="<?php echo esc_attr( $filters['price_min'] ); ?>">
							<span class="ss-price-dash">&ndash;</span>
							<input type="number" step="0.01" min="0" name="price_max" class="ss-price-input"
								placeholder="<?php esc_attr_e( 'Max', 'ss-inventory-reporter' ); ?>"
								value="<?php echo esc_attr( $filters['price_max'] ); ?>">
						</div>
						<span class="ss-price-hint"><?php esc_html_e( 'Pick a tier, then set a min and/or max.', 'ss-inventory-reporter' ); ?></span>
					</div>

					<?php /* ---- HIDE ZERO-SALES TOGGLE ---- */ ?>
					<div class="ss-filter-group ss-filter-checkbox">
						<label class="ss-checkbox-label">
							<input type="checkbox" name="hide_zero_sold" value="1"
								<?php checked( ! empty( $filters['hide_zero_sold'] ) ); ?>>
							<span><?php esc_html_e( 'Hide 0 units sold', 'ss-inventory-reporter' ); ?></span>
						</label>
					</div>

					<?php /* ---- ACTION BUTTONS ---- */ ?>
					<div class="ss-filter-group ss-filter-actions">
						<button type="submit" class="button button-primary">
							<?php esc_html_e( 'Apply Filters', 'ss-inventory-reporter' ); ?>
						</button>
						<a href="<?php echo esc_url( $base_url ); ?>" class="button">
							<?php esc_html_e( 'Reset', 'ss-inventory-reporter' ); ?>
						</a>
					</div>

					<?php /* ---- CSV EXPORT & REFRESH (right-aligned) ---- */ ?>
					<div class="ss-filter-group ss-filter-right">
						<a href="<?php echo esc_url( $csv_url ); ?>" class="button button-secondary ss-export-btn">
							<?php esc_html_e( 'Export to CSV', 'ss-inventory-reporter' ); ?>
						</a>
						<a href="<?php echo esc_url( $refresh_url ); ?>" class="button ss-refresh-btn"
							title="<?php esc_attr_e( 'Bust the 15-minute data cache and reload fresh from the database.', 'ss-inventory-reporter' ); ?>">
							<?php esc_html_e( 'Refresh Data', 'ss-inventory-reporter' ); ?>
						</a>
					</div>

				</div><!-- .ss-toolbar-row -->

			</form>

		</div><!-- .ss-toolbar -->
		<?php
	}

	// ============================================================
	// SUMMARY METRICS BAR
	// ============================================================

	/**
	 * Render the summary metrics bar above the table.
	 *
	 * SECURITY: All metric values are integers passed through intval().
	 *
	 * @param array  $metrics     Array from SS_Inventory_Query::compute_summary_metrics().
	 * @param string $period_label Human-readable period label (e.g. "Last 30 Days").
	 * @return void
	 */
	private function render_summary( $metrics, $period_label ) {
		?>
		<div class="ss-summary-bar">

			<div class="ss-metric">
				<span class="ss-metric-value"><?php echo intval( $metrics['total_skus'] ); ?></span>
				<span class="ss-metric-label"><?php esc_html_e( 'Total SKUs', 'ss-inventory-reporter' ); ?></span>
			</div>

			<div class="ss-metric">
				<span class="ss-metric-value"><?php echo number_format( intval( $metrics['total_in_stock'] ) ); ?></span>
				<span class="ss-metric-label"><?php esc_html_e( 'Units In Stock', 'ss-inventory-reporter' ); ?></span>
			</div>

			<div class="ss-metric">
				<span class="ss-metric-value"><?php echo number_format( intval( $metrics['total_units_sold'] ) ); ?></span>
				<span class="ss-metric-label">
					<?php
					printf(
						/* translators: %s: period label e.g. "Last 30 Days" */
						esc_html__( 'Units Sold (%s)', 'ss-inventory-reporter' ),
						esc_html( $period_label )
					);
					?>
				</span>
			</div>

			<div class="ss-metric ss-metric-warning">
				<span class="ss-metric-value"><?php echo intval( $metrics['out_of_stock'] ); ?></span>
				<span class="ss-metric-label"><?php esc_html_e( 'Out of Stock', 'ss-inventory-reporter' ); ?></span>
			</div>

		</div><!-- .ss-summary-bar -->
		<?php
	}

	// ============================================================
	// DATA TABLE
	// ============================================================

	/**
	 * Render the inventory data table for the current page of rows.
	 *
	 * Uses WordPress native .wp-list-table CSS class for consistent admin styling.
	 *
	 * SECURITY: Every cell value is escaped with the appropriate function at
	 * the point of echo. No raw variables are echoed directly.
	 *
	 * @param array  $rows           Current page of product row objects.
	 * @param string $period_label   Human-readable period label for the "Units Sold" column header.
	 * @param array  $filters        Sanitized filter array (for sort links + SKU dropdown state).
	 * @param string $nonce_value    Current filter nonce value (for sort / clear links).
	 * @param array  $available_skus All SKUs in the current result set (for the SKU dropdown).
	 * @return void
	 */
	private function render_table( $rows, $period_label, $filters, $nonce_value, $available_skus ) {
		// Human-readable "Units Sold" header including the active period.
		$units_sold_label = sprintf(
			/* translators: %s: period label e.g. "Last 30 Days" */
			__( 'Units Sold (%s)', 'ss-inventory-reporter' ),
			$period_label
		);

		// Price columns (tier key => label): Retail + one per dealer role. Rendered just
		// after the Category column. $colspan spans the whole table for the empty-state row.
		$price_columns = SS_Inventory_Query::get_price_columns();
		$colspan       = 8 + count( $price_columns );

		// "Clear" link for the SKU dropdown: the current view with the SKU selection
		// removed (keeps every other filter + the active sort, returns to page 1).
		$sku_clear_args = $this->build_filter_query_args( $filters );
		unset( $sku_clear_args['sku'] );
		$sku_clear_args = array_merge(
			$sku_clear_args,
			array(
				'ss_filtered'     => '1',
				'ss_filter_nonce' => $nonce_value,
				'orderby'         => $filters['orderby'],
				'order'           => $filters['order'],
				'paged'           => 1,
			)
		);
		$sku_clear_url = add_query_arg( $sku_clear_args, admin_url( 'admin.php' ) );
		?>
		<table class="wp-list-table widefat fixed striped ss-inventory-table">
			<thead>
				<tr>
					<?php
					// Each header is a clickable sort link. sortable_th() handles the
					// active-column highlight, the asc/desc arrow, and the toggle URL.
					$this->sortable_th( 'product_name', __( 'Product Name', 'ss-inventory-reporter' ),  'ss-col-name',      $filters, $nonce_value );
					$this->sortable_th( 'sku',          __( 'SKU', 'ss-inventory-reporter' ),           'ss-col-sku',       $filters, $nonce_value );
					$this->sortable_th( 'type_string',  __( 'Type', 'ss-inventory-reporter' ),          'ss-col-type',      $filters, $nonce_value );
					$this->sortable_th( 'categories',   __( 'Category', 'ss-inventory-reporter' ),      'ss-col-cat',       $filters, $nonce_value );
					// Price columns: Retail + each dealer role (sortable, numeric, right-aligned).
					foreach ( $price_columns as $ptier => $plabel ) {
						$this->sortable_th( 'price_' . $ptier, $plabel, 'ss-col-price ss-col-price-' . sanitize_html_class( $ptier ), $filters, $nonce_value );
					}
					$this->sortable_th( 'stock_status', __( 'Stock Status', 'ss-inventory-reporter' ),  'ss-col-status',    $filters, $nonce_value );
					$this->sortable_th( 'stock_qty',    __( 'Stock Qty', 'ss-inventory-reporter' ),     'ss-col-qty',       $filters, $nonce_value );
					$this->sortable_th( 'units_sold',   $units_sold_label,                              'ss-col-sold',      $filters, $nonce_value );
					$this->sortable_th( 'last_sale',    __( 'Last Sale Date', 'ss-inventory-reporter' ),'ss-col-last-sale', $filters, $nonce_value );
					?>
				</tr>

				<?php /* ---- COLUMN-LEVEL SKU FILTER ROW ---- */ ?>
				<tr class="ss-col-filter-row">
					<th class="ss-col-name"></th>
					<th class="ss-col-sku">
						<?php
						// SKU MULTI-SELECT. The list is every SKU in the current category/
						// date/stock/search set ($available_skus). Each checkbox is bound to
						// the toolbar form via form="ss-filter-form", so applying submits the
						// SKU selection ALONGSIDE the other filters. It's a native <details>
						// element (no JavaScript needed) and starts OPEN whenever a SKU
						// selection is active, so you can see and adjust what's applied.
						$selected_skus = array_map( 'strval', (array) $filters['sku'] );
						$sku_count     = count( $selected_skus );
						?>
						<details class="ss-sku-filter"<?php echo $sku_count > 0 ? ' open' : ''; ?>>
							<summary class="ss-sku-filter-toggle">
								<?php
								if ( $sku_count > 0 ) {
									/* translators: %d: number of SKUs currently selected */
									echo esc_html( sprintf( _n( 'SKU (%d)', 'SKUs (%d)', $sku_count, 'ss-inventory-reporter' ), $sku_count ) );
								} else {
									esc_html_e( 'Filter SKUs', 'ss-inventory-reporter' );
								}
								?>
							</summary>
							<div class="ss-sku-filter-panel">
								<?php if ( empty( $available_skus ) ) : ?>
									<p class="ss-sku-empty"><?php esc_html_e( 'No SKUs in the current results.', 'ss-inventory-reporter' ); ?></p>
								<?php else : ?>
									<div class="ss-sku-options">
										<?php foreach ( $available_skus as $sku_value => $sku_qty ) : ?>
											<label class="ss-sku-option">
												<input type="checkbox"
													form="ss-filter-form"
													name="sku[]"
													value="<?php echo esc_attr( $sku_value ); ?>"
													<?php checked( in_array( (string) $sku_value, $selected_skus, true ) ); ?>>
												<span class="ss-sku-name"><?php echo esc_html( $sku_value ); ?></span>
												<span class="ss-sku-qty">(<?php echo (int) $sku_qty; ?>)</span>
											</label>
										<?php endforeach; ?>
									</div>
									<div class="ss-sku-filter-actions">
										<button type="submit" form="ss-filter-form" class="button button-small button-primary">
											<?php esc_html_e( 'Apply', 'ss-inventory-reporter' ); ?>
										</button>
										<?php if ( $sku_count > 0 ) : ?>
											<a href="<?php echo esc_url( $sku_clear_url ); ?>" class="ss-sku-clear">
												<?php esc_html_e( 'Clear', 'ss-inventory-reporter' ); ?>
											</a>
										<?php endif; ?>
									</div>
								<?php endif; ?>
							</div>
						</details>
					</th>
					<th class="ss-col-type"></th>
					<th class="ss-col-cat"></th>
					<?php foreach ( array_keys( $price_columns ) as $ptier ) : ?>
						<th class="ss-col-price ss-col-price-<?php echo esc_attr( sanitize_html_class( $ptier ) ); ?>"></th>
					<?php endforeach; ?>
					<th class="ss-col-status"></th>
					<th class="ss-col-qty"></th>
					<th class="ss-col-sold"></th>
					<th class="ss-col-last-sale"></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr class="ss-empty-row">
						<td colspan="<?php echo (int) $colspan; ?>" class="ss-no-results-cell">
							<?php esc_html_e( 'No products found matching your filters.', 'ss-inventory-reporter' ); ?>
						</td>
					</tr>
				<?php else : ?>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<?php /* Product Name — esc_html() prevents XSS. */ ?>
						<td class="ss-col-name column-primary">
							<strong><?php echo esc_html( $row->product_name ); ?></strong>
						</td>

						<?php /* SKU — esc_html() on potentially user-entered data from WooCommerce. */ ?>
						<td class="ss-col-sku"><?php echo esc_html( $row->sku ?: '—' ); ?></td>

						<?php /* Type string — developer-built string, still escaped as a best practice. */ ?>
						<td class="ss-col-type"><?php echo esc_html( $row->type_string ); ?></td>

						<?php /* Categories — developer-assembled from DB values, still escaped. */ ?>
						<td class="ss-col-cat"><?php echo esc_html( $row->categories ?: '—' ); ?></td>

						<?php /* Price columns: Retail + each dealer role. wc_price() is safe HTML. */ ?>
						<?php foreach ( array_keys( $price_columns ) as $ptier ) : ?>
							<?php $pprop = 'price_' . $ptier; ?>
							<td class="ss-col-price ss-col-price-<?php echo esc_attr( sanitize_html_class( $ptier ) ); ?>">
								<?php echo wp_kses_post( $this->format_price( isset( $row->$pprop ) ? $row->$pprop : null ) ); ?>
							</td>
						<?php endforeach; ?>

						<?php /* Stock Status — display with a CSS class for colour-coding. */ ?>
						<td class="ss-col-status">
							<span class="ss-status ss-status-<?php echo esc_attr( $row->stock_status ); ?>">
								<?php echo esc_html( $this->format_stock_status( $row->stock_status ) ); ?>
							</span>
						</td>

						<?php /* Stock Qty — intval if set, em dash if not managed. */ ?>
						<td class="ss-col-qty">
							<?php
							if ( null === $row->stock_qty ) {
								echo '&mdash;';
							} else {
								// stock_qty comes from DB as a string; intval() makes it safe.
								echo intval( $row->stock_qty );
							}
							?>
						</td>

						<?php /* Units Sold — integer from our sales aggregation. */ ?>
						<td class="ss-col-sold"><?php echo intval( $row->units_sold ); ?></td>

						<?php /* Last Sale Date — date string from DB or em dash. */ ?>
						<td class="ss-col-last-sale">
							<?php echo $row->last_sale ? esc_html( $row->last_sale ) : '&mdash;'; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
			<tfoot>
				<tr>
					<th scope="col"><?php esc_html_e( 'Product Name', 'ss-inventory-reporter' ); ?></th>
					<th scope="col"><?php esc_html_e( 'SKU', 'ss-inventory-reporter' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'ss-inventory-reporter' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Category', 'ss-inventory-reporter' ); ?></th>
					<?php foreach ( $price_columns as $plabel ) : ?>
						<th scope="col"><?php echo esc_html( $plabel ); ?></th>
					<?php endforeach; ?>
					<th scope="col"><?php esc_html_e( 'Stock Status', 'ss-inventory-reporter' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Stock Qty', 'ss-inventory-reporter' ); ?></th>
					<th scope="col"><?php echo esc_html( sprintf( __( 'Units Sold (%s)', 'ss-inventory-reporter' ), $period_label ) ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last Sale Date', 'ss-inventory-reporter' ); ?></th>
				</tr>
			</tfoot>
		</table>
		<?php
	}

	/**
	 * Format a price for on-screen display using WooCommerce currency formatting.
	 * Returns an em dash for null/blank (e.g. a product with no price for that tier).
	 *
	 * @param float|null $val The price, or null.
	 * @return string HTML (a wc_price span) or an em dash entity.
	 */
	private function format_price( $val ) {
		if ( null === $val || '' === $val ) {
			return '&mdash;';
		}
		return wc_price( (float) $val );
	}

	// ============================================================
	// PAGINATION
	// ============================================================

	/**
	 * Render the pagination controls below the table.
	 *
	 * Builds page URLs by appending the current filters + nonce.
	 * SECURITY: All URL parameters are passed through add_query_arg()
	 * and the final URL is wrapped in esc_url().
	 *
	 * @param int    $total_rows   Total number of matching rows (all pages).
	 * @param int    $current_page Current page number.
	 * @param int    $total_pages  Total number of pages.
	 * @param array  $filters      Sanitized filter array (for building page links).
	 * @param string $nonce_value  Current filter nonce value (included in every page URL).
	 * @return void
	 */
	private function render_pagination( $total_rows, $current_page, $total_pages, $filters, $nonce_value ) {
		if ( $total_pages <= 1 ) {
			// No pagination needed for single-page result sets.
			return;
		}

		// Base params shared by all pagination links — current filters (incl. multi
		// category), the filter nonce, and the active sort so paging preserves order.
		$base_params = array_merge(
			$this->build_filter_query_args( $filters ),
			array(
				'ss_filtered'     => '1',
				'ss_filter_nonce' => $nonce_value,
				'orderby'         => $filters['orderby'],
				'order'           => $filters['order'],
			)
		);

		$per_page = SS_INV_PER_PAGE;

		echo '<div class="tablenav bottom ss-pagination">';
		echo '<div class="tablenav-pages">';

		printf(
			'<span class="displaying-num">%s</span>',
			esc_html(
				sprintf(
					/* translators: %d: number of items */
					_n( '%d item', '%d items', $total_rows, 'ss-inventory-reporter' ),
					intval( $total_rows )
				)
			)
		);

		echo '<span class="pagination-links">';

		// « First page.
		if ( $current_page > 1 ) {
			$url = add_query_arg( array_merge( $base_params, array( 'paged' => 1 ) ), admin_url( 'admin.php' ) );
			printf( '<a class="first-page button" href="%s"><span aria-hidden="true">&laquo;</span></a>', esc_url( $url ) );
		} else {
			echo '<span class="first-page button disabled" aria-hidden="true">&laquo;</span>';
		}

		// ‹ Previous page.
		if ( $current_page > 1 ) {
			$url = add_query_arg( array_merge( $base_params, array( 'paged' => $current_page - 1 ) ), admin_url( 'admin.php' ) );
			printf( '<a class="prev-page button" href="%s"><span aria-hidden="true">&lsaquo;</span></a>', esc_url( $url ) );
		} else {
			echo '<span class="prev-page button disabled" aria-hidden="true">&lsaquo;</span>';
		}

		// Current / total indicator.
		printf(
			'<span class="paging-input">%d / %d</span>',
			intval( $current_page ),
			intval( $total_pages )
		);

		// › Next page.
		if ( $current_page < $total_pages ) {
			$url = add_query_arg( array_merge( $base_params, array( 'paged' => $current_page + 1 ) ), admin_url( 'admin.php' ) );
			printf( '<a class="next-page button" href="%s"><span aria-hidden="true">&rsaquo;</span></a>', esc_url( $url ) );
		} else {
			echo '<span class="next-page button disabled" aria-hidden="true">&rsaquo;</span>';
		}

		// » Last page.
		if ( $current_page < $total_pages ) {
			$url = add_query_arg( array_merge( $base_params, array( 'paged' => $total_pages ) ), admin_url( 'admin.php' ) );
			printf( '<a class="last-page button" href="%s"><span aria-hidden="true">&raquo;</span></a>', esc_url( $url ) );
		} else {
			echo '<span class="last-page button disabled" aria-hidden="true">&raquo;</span>';
		}

		echo '</span>'; // .pagination-links
		echo '</div>'; // .tablenav-pages
		echo '</div>'; // .tablenav.bottom
	}

	// ============================================================
	// HELPER METHODS
	// ============================================================

	/**
	 * Build the base set of query args every report URL needs: the page slug plus
	 * all active filters. Shared by the CSV export link, the pagination links, and
	 * the sortable column headers so they all stay perfectly in sync.
	 *
	 * Category is multi-value now, so it is only included when at least one category
	 * is selected (an empty array would otherwise add a meaningless empty parameter).
	 *
	 * @param array $filters Sanitized filter array.
	 * @return array Query args suitable for add_query_arg().
	 */
	private function build_filter_query_args( $filters ) {
		$args = array(
			'page'         => 'ss-inventory-report',
			'date_range'   => $filters['date_range'],
			'date_from'    => $filters['date_from'],
			'date_to'      => $filters['date_to'],
			'stock_status' => $filters['stock_status'],
			'search'       => $filters['search'],
		);

		// Only carry category[] when something is actually selected.
		if ( ! empty( $filters['category'] ) ) {
			$args['category'] = array_map( 'absint', (array) $filters['category'] );
		}

		// Carry the SKU multi-select when any SKUs are chosen.
		if ( ! empty( $filters['sku'] ) ) {
			$args['sku'] = array_values( (array) $filters['sku'] );
		}

		// Carry the "hide 0 units sold" toggle when on.
		if ( ! empty( $filters['hide_zero_sold'] ) ) {
			$args['hide_zero_sold'] = '1';
		}

		// Carry the price filter (tier + min/max) when a tier is chosen.
		if ( ! empty( $filters['price_tier'] ) ) {
			$args['price_tier'] = $filters['price_tier'];
			if ( isset( $filters['price_min'] ) && '' !== $filters['price_min'] ) {
				$args['price_min'] = $filters['price_min'];
			}
			if ( isset( $filters['price_max'] ) && '' !== $filters['price_max'] ) {
				$args['price_max'] = $filters['price_max'];
			}
		}

		return $args;
	}

	/**
	 * Echo one sortable column header (<th>) with a click-to-sort link.
	 *
	 * Behaviour:
	 *  - If this is the currently sorted column, it shows an arrow (▲ asc / ▼ desc)
	 *    and clicking it TOGGLES the direction.
	 *  - If it is not the active column, clicking sorts ascending by that column.
	 *  - Clicking always returns to page 1 (the old page number is meaningless once
	 *    the order changes).
	 *
	 * Uses WordPress's native .sortable / .sorted column classes for hover styling,
	 * plus our own arrow glyph (see admin.css) so the indicator renders reliably.
	 *
	 * @param string $column_key  Row property to sort by (must match the whitelist).
	 * @param string $label       Already-translated, human-readable header text.
	 * @param string $col_class   The ss-col-* class for column width/alignment.
	 * @param array  $filters     Sanitized filter array (for current sort + URL args).
	 * @param string $nonce_value Current filter nonce (included in the sort URL).
	 * @return void
	 */
	private function sortable_th( $column_key, $label, $col_class, $filters, $nonce_value ) {
		$current_orderby = $filters['orderby'];
		$current_order   = $filters['order'];
		$is_sorted       = ( $current_orderby === $column_key );

		// If already sorted by this column, clicking toggles direction; otherwise asc.
		$link_order = ( $is_sorted && 'asc' === $current_order ) ? 'desc' : 'asc';

		// Build the sort URL: all current filters + nonce + this column's sort, page 1.
		$args = array_merge(
			$this->build_filter_query_args( $filters ),
			array(
				'ss_filtered'     => '1',
				'ss_filter_nonce' => $nonce_value,
				'orderby'         => $column_key,
				'order'           => $link_order,
				'paged'           => 1,
			)
		);
		$url = add_query_arg( $args, admin_url( 'admin.php' ) );

		// CSS classes: 'sorted asc|desc' when active (shows the arrow), else 'sortable'.
		$th_class = $col_class . ' ' . ( $is_sorted ? 'sorted ' . $current_order : 'sortable' );

		printf(
			'<th scope="col" class="%1$s"><a href="%2$s"><span>%3$s</span><span class="ss-sort-arrow"></span></a></th>',
			esc_attr( $th_class ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Convert a WooCommerce stock_status slug to a human-readable label.
	 *
	 * @param string $status WooCommerce stock status slug.
	 * @return string Human-readable label.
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
	 * Get a human-readable label for the selected date range preset.
	 *
	 * Used in column headers and summary bar so the admin can see which
	 * period the "Units Sold" numbers apply to.
	 *
	 * @param array $filters Sanitized filter array.
	 * @return string e.g. "Last 30 Days", "Jan 2025 – Mar 2025", "Custom Range".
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

		// Custom range: show the validated date strings.
		if ( 'custom' === $filters['date_range'] && $filters['date_from'] && $filters['date_to'] ) {
			return $filters['date_from'] . ' – ' . $filters['date_to'];
		}

		return __( 'Selected Period', 'ss-inventory-reporter' );
	}
}
