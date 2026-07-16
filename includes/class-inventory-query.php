<?php
/**
 * Class SS_Inventory_Query
 *
 * Handles ALL database queries for the Inventory Reporter plugin.
 * This is the only file that touches the database.
 *
 * SECURITY RULES (Section 10.4 — enforced throughout this file):
 *  - Every query uses $wpdb->prepare() with typed placeholders (%d, %s, %f).
 *  - No user input is ever concatenated directly into SQL strings.
 *  - Table names always use $wpdb->prefix — never hardcoded.
 *  - $wpdb->get_results() / get_col() / get_var() are used for SELECT queries.
 *  - Whitelist-checked values (stock_status, date_range) still use placeholders
 *    where possible. Where string literals must appear in SQL (e.g. IN lists
 *    for order statuses which are developer-controlled), they are hardcoded
 *    constants — not user input.
 *
 * CACHING:
 *  - The full product + inventory result set is cached in a WP transient
 *    for 15 minutes, keyed by an MD5 hash of the filter array.
 *  - When $filters['refresh_cache'] is true, the transient is deleted before querying.
 *  - Sales data is included in the same cached set.
 *
 * @package SS_Inventory_Reporter
 */

// ABSPATH guard — prevents direct file execution.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SS_Inventory_Query {

	/**
	 * WordPress database object. Injected from global $wpdb in constructor.
	 *
	 * @var wpdb
	 */
	private $wpdb;

	/**
	 * WooCommerce low-stock threshold setting.
	 * Read once from WC options and stored here to avoid repeated option lookups.
	 *
	 * @var int
	 */
	private $low_stock_threshold;

	/**
	 * Constructor. Grabs the global $wpdb reference and reads WC settings.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;

		// Read the WooCommerce low-stock threshold (defaults to 2 if not set).
		$this->low_stock_threshold = absint( get_option( 'woocommerce_notify_low_stock_amount', 2 ) );
	}

	// ============================================================
	// PUBLIC API — called by SS_Inventory_Table and SS_CSV_Export
	// ============================================================

	/**
	 * Get the full (un-paginated) list of products matching the current filters.
	 *
	 * Results are cached in a WP transient for 15 minutes. The cache key is
	 * derived from the filters so different filter combinations are cached independently.
	 *
	 * Each returned row is a stdClass with properties:
	 *   - product_id   (int)    WP post ID of the product or variation.
	 *   - parent_id    (int)    0 for simple products; parent post ID for variations.
	 *   - product_name (string) Base product name (parent title for variations).
	 *   - type_string  (string) "Simple" or "Variable / Attr: Val, Attr: Val".
	 *   - sku          (string) SKU, or empty string.
	 *   - stock_status (string) 'instock', 'outofstock', or 'onbackorder'.
	 *   - stock_qty    (int|null) Numeric stock qty, or null if stock not managed.
	 *   - categories   (string) Comma-separated category names, or empty string.
	 *   - units_sold   (int)    Units sold in the selected date period.
	 *   - last_sale    (string) Y-m-d of most recent sale, or empty string.
	 *
	 * @param array $filters Sanitized filter array from SS_Inventory_Reporter::get_sanitized_filters().
	 * @return array|false Array of stdClass product rows, or false on query failure.
	 */
	public function get_all_products( $filters ) {
		// Build the transient cache key from the filters.
		// We exclude 'paged' and 'refresh_cache' from the key because:
		//  - paged: the full (all pages) result is cached; pagination is done in PHP.
		//  - refresh_cache: this is the instruction to BUST the cache, not part of the data key.
		$cache_filters = $filters;
		// 'orderby', 'order', 'hide_zero_sold', 'sku' and the price filter (tier/min/max)
		// are excluded too: these are all applied in PHP AFTER the cache is read (see
		// sort_rows() / filter_out_zero_sold() / filter_by_skus() / filter_by_price()), so
		// sorting, the toggles, the SKU multi-select and the price range all share ONE
		// cached data set per category/date/stock/search combination instead of triggering
		// fresh DB queries.
		unset(
			$cache_filters['paged'],
			$cache_filters['refresh_cache'],
			$cache_filters['submitted'],
			$cache_filters['orderby'],
			$cache_filters['order'],
			$cache_filters['hide_zero_sold'],
			$cache_filters['sku'],
			$cache_filters['price_tier'],
			$cache_filters['price_min'],
			$cache_filters['price_max']
		);
		$cache_key = 'ss_inv_products_' . md5( serialize( $cache_filters ) );

		// If a cache refresh was requested, delete the existing transient first.
		if ( ! empty( $filters['refresh_cache'] ) ) {
			delete_transient( $cache_key );
		}

		// Attempt to load from cache.
		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		// No cache — run the queries.
		$rows = $this->run_product_query( $filters );

		if ( false === $rows ) {
			// Query failure — return false so the caller can show an error message.
			return false;
		}

		// Cache the full result set for 15 minutes.
		set_transient( $cache_key, $rows, 15 * MINUTE_IN_SECONDS );

		return $rows;
	}

	/**
	 * Get all WooCommerce product categories for the filter dropdown.
	 *
	 * Uses WordPress term functions (not raw SQL) because category hierarchy
	 * is already handled by WP and WC, and this is not user-influenced data.
	 *
	 * @return WP_Term[] Array of WP_Term objects for 'product_cat' taxonomy.
	 */
	public function get_categories() {
		$terms = get_terms( array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		) );

		// get_terms() returns WP_Error on failure; normalize to empty array.
		if ( is_wp_error( $terms ) ) {
			error_log( 'SS Inventory Reporter: get_terms() error: ' . $terms->get_error_message() );
			return array();
		}

		return $terms;
	}

	// ============================================================
	// PRIVATE — CORE QUERY ORCHESTRATION
	// ============================================================

	/**
	 * Run the full database query pipeline for products + sales.
	 *
	 * Steps:
	 *  1. Fetch simple products and variations (with stock meta).
	 *  2. Fetch variation attribute strings in a single batch query.
	 *  3. Fetch category names for all relevant parent products in a batch query.
	 *  4. Fetch sales totals for all product IDs in a single batch query.
	 *  5. Merge all data and return sorted rows.
	 *
	 * @param array $filters Sanitized filter array.
	 * @return array|false
	 */
	private function run_product_query( $filters ) {
		// Step 1: Get raw product rows (simple + variations) from the database.
		$raw_rows = $this->fetch_products( $filters );

		if ( false === $raw_rows ) {
			return false; // DB error — logged inside fetch_products().
		}

		if ( empty( $raw_rows ) ) {
			return array(); // No matching products.
		}

		// Collect all product IDs (for sales query) and parent IDs (for category query).
		$all_product_ids   = array();
		$variation_ids     = array();
		$all_parent_ids    = array(); // parent IDs for category lookups.

		foreach ( $raw_rows as $row ) {
			$all_product_ids[] = (int) $row->product_id;

			if ( (int) $row->parent_id > 0 ) {
				$variation_ids[]  = (int) $row->product_id;
				$all_parent_ids[] = (int) $row->parent_id;
			} else {
				$all_parent_ids[] = (int) $row->product_id; // Simple: the product IS the parent.
			}
		}

		$all_parent_ids = array_unique( $all_parent_ids );

		// Step 2: Batch-fetch variation attribute strings.
		$attribute_map = array(); // [ variation_id => 'Size: XL, Color: Black' ]
		if ( ! empty( $variation_ids ) ) {
			$attribute_map = $this->fetch_variation_attributes( $variation_ids );
		}

		// Step 3: Batch-fetch category names keyed by parent product ID.
		$category_map = array(); // [ parent_product_id => 'Category A, Category B' ]
		if ( ! empty( $all_parent_ids ) ) {
			$category_map = $this->fetch_categories_for_products( $all_parent_ids );
		}

		// Step 4: Batch-fetch sales data keyed by product/variation ID.
		$sales_map = array(); // [ product_id_or_variation_id => [ 'units_sold' => N, 'last_sale' => 'Y-m-d' ] ]
		if ( ! empty( $all_product_ids ) ) {
			$sales_map = $this->fetch_sales( $all_product_ids, $filters['date_from'], $filters['date_to'] );
		}

		// Step 4.5: Batch-fetch per-role dealer prices keyed by product/variation ID.
		$role_prices_map = array(); // [ product_id => [ role_slug => rule_array ] ]
		if ( ! empty( $all_product_ids ) ) {
			$role_prices_map = $this->fetch_role_prices( $all_product_ids );
		}

		// Step 5: Merge all data into final row objects.
		$merged = array();
		foreach ( $raw_rows as $row ) {
			$product_id = (int) $row->product_id;
			$parent_id  = (int) $row->parent_id;
			$is_variation = $parent_id > 0;

			// Build the Type string.
			if ( $is_variation ) {
				$attr_string  = isset( $attribute_map[ $product_id ] ) ? $attribute_map[ $product_id ] : '';
				$type_string  = $attr_string ? 'Variable / ' . $attr_string : 'Variable';
			} else {
				$type_string = 'Simple';
			}

			// Category names come from the parent product.
			$cat_parent_id = $is_variation ? $parent_id : $product_id;
			$categories    = isset( $category_map[ $cat_parent_id ] ) ? $category_map[ $cat_parent_id ] : '';

			// Stock quantity: null if stock management is disabled.
			$stock_qty = ( 'yes' === $row->manage_stock ) ? $row->stock_qty : null;

			// Sales data lookup by this product/variation ID.
			$sales      = isset( $sales_map[ $product_id ] ) ? $sales_map[ $product_id ] : array();
			$units_sold = isset( $sales['units_sold'] ) ? (int) $sales['units_sold'] : 0;
			$last_sale  = isset( $sales['last_sale'] )  ? $sales['last_sale']        : '';

			// --- Price columns: Retail + one per dealer role. ---
			// Base price for computations: the regular (retail) price. Fall back to the
			// active price only if a product has no explicit regular price set.
			$base_price = null;
			if ( '' !== $row->regular_price && is_numeric( $row->regular_price ) ) {
				$base_price = (float) $row->regular_price;
			} elseif ( '' !== $row->active_price && is_numeric( $row->active_price ) ) {
				$base_price = (float) $row->active_price;
			}

			// Per-role dealer rules for THIS product/variation: [ role_slug => rule_array ].
			$role_rules = isset( $role_prices_map[ $product_id ] ) ? $role_prices_map[ $product_id ] : array();

			$row_data = array(
				'product_id'   => $product_id,
				'parent_id'    => $parent_id,
				'product_name' => $row->product_name,
				'type_string'  => $type_string,
				'sku'          => $row->sku,
				'stock_status' => $row->stock_status,
				'stock_qty'    => $stock_qty,
				'manage_stock' => $row->manage_stock,
				'categories'   => $categories,
				'units_sold'   => $units_sold,
				'last_sale'    => $last_sale,
				'price_retail' => $base_price,
			);

			// One computed price per configured role, stored as price_{roleslug}.
			foreach ( self::get_role_price_map() as $role_slug => $role_label ) {
				if ( null === $base_price ) {
					$row_data[ 'price_' . $role_slug ] = null;
				} else {
					$rule = isset( $role_rules[ $role_slug ] ) ? $role_rules[ $role_slug ] : null;
					$row_data[ 'price_' . $role_slug ] = self::compute_role_price( $base_price, $rule );
				}
			}

			$merged[] = (object) $row_data;
		}

		// Sort: alphabetical by product_name, then type_string (to group variations nicely).
		usort( $merged, function( $a, $b ) {
			$name_cmp = strcmp( $a->product_name, $b->product_name );
			if ( 0 !== $name_cmp ) {
				return $name_cmp;
			}
			return strcmp( $a->type_string, $b->type_string );
		} );

		return $merged;
	}

	// ============================================================
	// PRIVATE — INDIVIDUAL QUERIES
	// ============================================================

	/**
	 * Fetch raw product rows from the database.
	 *
	 * Includes:
	 *  - Simple products (post_type = 'product', _product_type NOT 'variable')
	 *  - Product variations (post_type = 'product_variation', parent published)
	 *
	 * Applies: stock status filter, search filter, category filter.
	 *
	 * SECURITY: All filter values are passed as $wpdb->prepare() placeholders.
	 * The SQL string itself is developer-controlled; no user data appears in it
	 * except via %s / %d / %f placeholders.
	 *
	 * @param array $filters Sanitized filter array.
	 * @return array|false Array of raw stdClass rows, or false on DB error.
	 */
	private function fetch_products( $filters ) {
		$db = $this->wpdb;

		// Base columns selected in the query.
		// stock_qty and manage_stock are kept separate here; null-coalescing happens in PHP.
		// regular_price / active_price feed the price columns (the per-role dealer prices
		// are fetched separately in fetch_role_prices() and merged in run_product_query()).
		$sql_parts = array(
			'select' => "
				SELECT
					p.ID                  AS product_id,
					p.post_parent         AS parent_id,
					CASE
						WHEN p.post_parent = 0 THEN p.post_title
						ELSE pp.post_title
					END                   AS product_name,
					COALESCE( sku_m.meta_value,  '' )        AS sku,
					COALESCE( ss_m.meta_value,   'instock' ) AS stock_status,
					COALESCE( sq_m.meta_value,   '' )        AS stock_qty,
					COALESCE( ms_m.meta_value,   'no' )      AS manage_stock,
					COALESCE( rp_m.meta_value,   '' )        AS regular_price,
					COALESCE( pr_m.meta_value,   '' )        AS active_price
			",
			'from' => "
				FROM      {$db->posts}        p
				LEFT JOIN {$db->posts}        pp     ON p.post_parent = pp.ID
				                                     AND pp.post_status = 'publish'
				LEFT JOIN {$db->postmeta}     sku_m  ON p.ID = sku_m.post_id  AND sku_m.meta_key  = '_sku'
				LEFT JOIN {$db->postmeta}     ss_m   ON p.ID = ss_m.post_id   AND ss_m.meta_key   = '_stock_status'
				LEFT JOIN {$db->postmeta}     sq_m   ON p.ID = sq_m.post_id   AND sq_m.meta_key   = '_stock'
				LEFT JOIN {$db->postmeta}     ms_m   ON p.ID = ms_m.post_id   AND ms_m.meta_key   = '_manage_stock'
				LEFT JOIN {$db->postmeta}     rp_m   ON p.ID = rp_m.post_id   AND rp_m.meta_key   = '_regular_price'
				LEFT JOIN {$db->postmeta}     pr_m   ON p.ID = pr_m.post_id   AND pr_m.meta_key   = '_price'
			",
		);

		// === Core WHERE conditions (developer-controlled strings, no user input). ===
		$where_clauses = array(
			"p.post_status = 'publish'",
			// Include simple/non-variable products AND published variations only.
			//
			// We must exclude variable PARENT products — the container post that holds
			// the variations. A variable parent has no SKU or stock of its own, so it
			// would otherwise render as a phantom "Simple" row above its real variations.
			//
			// We identify a variable parent by RELATIONSHIP rather than by a stored
			// product-type label: any product whose ID appears as the post_parent of a
			// product_variation is a variable parent and is excluded. This is robust
			// regardless of how the store records product type (taxonomy vs. meta).
			"(
				(
					p.post_type = 'product'
					AND p.ID NOT IN (
						SELECT DISTINCT post_parent
						FROM   {$db->posts}
						WHERE  post_type   = 'product_variation'
						AND    post_parent > 0
					)
				)
				OR (
					p.post_type = 'product_variation'
					AND pp.ID IS NOT NULL
				)
			)",
		);

		// Prepare values array for $wpdb->prepare() — starts empty, appended as we add clauses.
		$prepare_values = array();

		// === FILTER: Stock Status ===
		if ( ! empty( $filters['stock_status'] ) ) {
			if ( 'lowstock' === $filters['stock_status'] ) {
				// Low stock: in-stock + stock managed + qty > 0 AND <= threshold.
				$where_clauses[]  = "ss_m.meta_value  = 'instock'";
				$where_clauses[]  = "ms_m.meta_value  = 'yes'";
				$where_clauses[]  = 'CAST( sq_m.meta_value AS SIGNED ) > 0';
				$where_clauses[]  = 'CAST( sq_m.meta_value AS SIGNED ) <= %d';
				$prepare_values[] = $this->low_stock_threshold;
			} else {
				// Standard stock status values are whitelist-validated before this point.
				$where_clauses[]  = 'ss_m.meta_value = %s';
				$prepare_values[] = $filters['stock_status'];
			}
		}

		// === FILTER: Search (product name + SKU) ===
		if ( ! empty( $filters['search'] ) ) {
			// $wpdb->esc_like() escapes the % and _ wildcard characters in the search term.
			$like_val         = '%' . $db->esc_like( $filters['search'] ) . '%';
			$where_clauses[]  = '( p.post_title LIKE %s OR pp.post_title LIKE %s OR sku_m.meta_value LIKE %s )';
			$prepare_values[] = $like_val;
			$prepare_values[] = $like_val; // For pp.post_title (variation parent search).
			$prepare_values[] = $like_val;
		}

		// === FILTER: Category (MULTI-SELECT) ===
		// $filters['category'] is now an ARRAY of selected term IDs (may be empty).
		// A product matches if it belongs to ANY selected category (OR logic).
		// For each selected category we also pull in its child categories.
		if ( ! empty( $filters['category'] ) ) {
			$category_ids = array();
			foreach ( (array) $filters['category'] as $cat_id ) {
				$cat_id = absint( $cat_id );
				if ( $cat_id <= 0 ) {
					continue;
				}
				$category_ids[] = $cat_id;

				// Include child categories of this selection too.
				$child_ids = get_term_children( $cat_id, 'product_cat' );
				if ( is_array( $child_ids ) ) {
					foreach ( $child_ids as $child_id ) {
						$category_ids[] = absint( $child_id );
					}
				}
			}

			// Remove duplicates and any zeros that slipped through.
			$category_ids = array_values( array_unique( array_filter( $category_ids ) ) );

			// Only add the clause if at least one valid term ID remains.
			if ( ! empty( $category_ids ) ) {
				// Build %d placeholders for the IN clause.
				$id_placeholders = implode( ', ', array_fill( 0, count( $category_ids ), '%d' ) );

				// Category filter: for simple products use p.ID; for variations use parent ID.
				$where_clauses[] = "
					CASE WHEN p.post_parent = 0 THEN p.ID ELSE p.post_parent END IN (
						SELECT DISTINCT tr.object_id
						FROM   {$db->term_relationships} tr
						JOIN   {$db->term_taxonomy}      tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
						WHERE  tt.taxonomy = 'product_cat'
						AND    tt.term_id  IN ( {$id_placeholders} )
					)
				";
				// Merge category IDs into the prepare values (all integers, %d placeholders).
				$prepare_values = array_merge( $prepare_values, $category_ids );
			}
		}

		// NOTE: The SKU filter is no longer a SQL clause. It is now a MULTI-SELECT of
		// exact SKUs chosen from the SKU column dropdown, applied as a PHP display filter
		// (see SS_Inventory_Query::filter_by_skus() and the table renderer). This lets the
		// dropdown list every SKU in the current category set regardless of the selection.

		// Assemble the final SQL string.
		$where_sql = 'WHERE ' . implode( "\nAND ", $where_clauses );
		$order_sql = "ORDER BY product_name ASC, sku ASC";

		$full_sql = $sql_parts['select'] . $sql_parts['from'] . $where_sql . "\n" . $order_sql;

		// === SECURITY: Run through $wpdb->prepare() if there are bound values. ===
		if ( ! empty( $prepare_values ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $full_sql is developer-controlled; user data is in $prepare_values as placeholders.
			$prepared_sql = $db->prepare( $full_sql, ...$prepare_values );
		} else {
			// No user-supplied values — SQL is entirely developer-controlled.
			$prepared_sql = $full_sql;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- already prepared above.
		$results = $db->get_results( $prepared_sql );

		if ( null === $results ) {
			// $wpdb->get_results() returns null on error (not false or empty array).
			error_log( 'SS Inventory Reporter: fetch_products() query error: ' . $db->last_error );
			return false;
		}

		return $results;
	}

	/**
	 * Batch-fetch variation attribute strings for a set of variation IDs.
	 *
	 * Reads all postmeta rows with meta_key LIKE 'attribute_%' for the given IDs.
	 * Builds a human-readable string like "Size: XL, Color: Black" for each variation.
	 *
	 * @param int[] $variation_ids Array of variation post IDs.
	 * @return array [ variation_id (int) => attribute_string (string) ]
	 */
	private function fetch_variation_attributes( $variation_ids ) {
		if ( empty( $variation_ids ) ) {
			return array();
		}

		$db = $this->wpdb;

		// Build %d placeholders for the IN clause.
		$placeholders = implode( ', ', array_fill( 0, count( $variation_ids ), '%d' ) );

		// Fetch all attribute-type postmeta for these variation IDs.
		// SECURITY: variation_ids are all integers (collected from DB query results above),
		// and are passed as %d placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders contains only %d tokens; no user input.
		$prepared = $db->prepare(
			"SELECT post_id, meta_key, meta_value
			 FROM   {$db->postmeta}
			 WHERE  post_id  IN ( {$placeholders} )
			 AND    meta_key LIKE 'attribute\_%'
			 ORDER  BY post_id, meta_key",
			...$variation_ids
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $prepared );

		if ( empty( $rows ) ) {
			return array();
		}

		// Group by post_id and build the human-readable attribute string.
		$attribute_map = array();
		foreach ( $rows as $row ) {
			$variation_id = (int) $row->post_id;
			$meta_key     = $row->meta_key;  // e.g. 'attribute_pa_color' or 'attribute_size'
			$meta_value   = $row->meta_value; // e.g. 'black' or 'XL'

			if ( empty( $meta_value ) ) {
				continue; // Skip "Any" attribute values (represented as empty string).
			}

			// Strip the 'attribute_' prefix to get the raw attribute key.
			$attr_key = substr( $meta_key, strlen( 'attribute_' ) );

			// Use WooCommerce's built-in function to get the human-readable label.
			// wc_attribute_label() handles both 'pa_color' → 'Color' (taxonomy)
			// and 'size' → 'Size' (custom attribute).
			$label = function_exists( 'wc_attribute_label' )
				? wc_attribute_label( $attr_key )
				: ucwords( str_replace( array( 'pa_', '-', '_' ), array( '', ' ', ' ' ), $attr_key ) );

			// For the value: taxonomy attribute values are stored as slugs (e.g. 'extra-large').
			// Convert to a display-friendly format.
			$value_display = ucwords( str_replace( '-', ' ', $meta_value ) );

			if ( ! isset( $attribute_map[ $variation_id ] ) ) {
				$attribute_map[ $variation_id ] = array();
			}
			$attribute_map[ $variation_id ][] = $label . ': ' . $value_display;
		}

		// Join multiple attributes with ', '.
		$result = array();
		foreach ( $attribute_map as $id => $parts ) {
			$result[ $id ] = implode( ', ', $parts );
		}

		return $result;
	}

	/**
	 * Batch-fetch category names for a set of parent product IDs.
	 *
	 * Returns categories joined into a comma-separated string per product.
	 * Only reads the 'product_cat' taxonomy.
	 *
	 * @param int[] $parent_ids Array of parent product post IDs.
	 * @return array [ parent_product_id (int) => 'Cat A, Cat B' (string) ]
	 */
	private function fetch_categories_for_products( $parent_ids ) {
		if ( empty( $parent_ids ) ) {
			return array();
		}

		$db           = $this->wpdb;
		$parent_ids   = array_map( 'absint', $parent_ids ); // Ensure all are safe integers.
		$placeholders = implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders contains only %d tokens.
		$prepared = $db->prepare(
			"SELECT   tr.object_id AS product_id, t.name AS cat_name
			 FROM     {$db->term_relationships} tr
			 JOIN     {$db->term_taxonomy}      tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			 JOIN     {$db->terms}              t  ON tt.term_id          = t.term_id
			 WHERE    tt.taxonomy   = 'product_cat'
			 AND      tr.object_id  IN ( {$placeholders} )
			 ORDER BY tr.object_id, t.name",
			...$parent_ids
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $prepared );

		if ( empty( $rows ) ) {
			return array();
		}

		// Group category names by product ID.
		$map = array();
		foreach ( $rows as $row ) {
			$pid = (int) $row->product_id;
			if ( ! isset( $map[ $pid ] ) ) {
				$map[ $pid ] = array();
			}
			$map[ $pid ][] = $row->cat_name;
		}

		// Join to comma-separated strings.
		$result = array();
		foreach ( $map as $pid => $cats ) {
			$result[ $pid ] = implode( ', ', $cats );
		}

		return $result;
	}

	/**
	 * Batch-fetch sales totals for a set of product/variation IDs within a date range.
	 *
	 * Only counts orders with status 'wc-completed' or 'wc-processing'.
	 * For simple products: matches _product_id (when _variation_id is 0 or empty).
	 * For variations: matches _variation_id.
	 *
	 * NOTE: This query uses the legacy wp_posts order storage as specified in the
	 * requirements (Section 9.1). Sites using WooCommerce HPOS (High Performance
	 * Order Storage) would need this adapted to query the wc_orders table instead.
	 *
	 * @param int[]  $product_ids Array of all product/variation IDs to look up.
	 * @param string $date_from   Y-m-d start date (inclusive).
	 * @param string $date_to     Y-m-d end date (inclusive, to 23:59:59).
	 * @return array [ product_or_variation_id => [ 'units_sold' => int, 'last_sale' => 'Y-m-d' ] ]
	 */
	private function fetch_sales( $product_ids, $date_from, $date_to ) {
		if ( empty( $product_ids ) ) {
			return array();
		}

		$db          = $this->wpdb;
		$product_ids = array_map( 'absint', $product_ids );
		$id_placeholders = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );

		// Date range bounds: full-day coverage.
		$date_from_dt = $date_from . ' 00:00:00';
		$date_to_dt   = $date_to   . ' 23:59:59';

		// The 'item_id' CASE logic:
		//   If _variation_id is set and non-zero → use variation ID (matches our variation rows).
		//   Otherwise → use _product_id (matches our simple product rows).
		// This lets us key the result by the same product_id stored in our product rows.
		//
		// Order statuses are developer-controlled constants (wc-completed, wc-processing) —
		// they are NOT user input and are safe to include as string literals.
		//
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $id_placeholders contains only %d tokens.
		$prepared = $db->prepare(
			"SELECT
				CASE
					WHEN COALESCE( vm.meta_value, '0' ) != '0'
					THEN CAST( vm.meta_value AS UNSIGNED )
					ELSE CAST( pm.meta_value AS UNSIGNED )
				END                              AS item_id,
				SUM( CAST( qm.meta_value AS SIGNED ) ) AS units_sold,
				MAX( DATE( o.post_date ) )       AS last_sale
			FROM      {$db->prefix}woocommerce_order_items oi
			JOIN      {$db->posts}                          o
				ON    oi.order_id    = o.ID
				AND   o.post_type    = 'shop_order'
				AND   o.post_status  IN ( 'wc-completed', 'wc-processing' )
				AND   o.post_date   >= %s
				AND   o.post_date   <= %s
			JOIN {$db->prefix}woocommerce_order_itemmeta pm
				ON  pm.order_item_id = oi.order_item_id
				AND pm.meta_key      = '_product_id'
			JOIN {$db->prefix}woocommerce_order_itemmeta qm
				ON  qm.order_item_id = oi.order_item_id
				AND qm.meta_key      = '_qty'
			LEFT JOIN {$db->prefix}woocommerce_order_itemmeta vm
				ON  vm.order_item_id = oi.order_item_id
				AND vm.meta_key      = '_variation_id'
			WHERE oi.order_item_type = 'line_item'
			AND (
				CASE
					WHEN COALESCE( vm.meta_value, '0' ) != '0'
					THEN CAST( vm.meta_value AS UNSIGNED )
					ELSE CAST( pm.meta_value AS UNSIGNED )
				END
			) IN ( {$id_placeholders} )
			GROUP BY item_id",
			// Positional values: date_from, date_to, then all product IDs.
			array_merge( array( $date_from_dt, $date_to_dt ), $product_ids )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $prepared );

		if ( empty( $rows ) ) {
			return array();
		}

		// Index by item_id for fast lookup.
		$sales_map = array();
		foreach ( $rows as $row ) {
			$sales_map[ (int) $row->item_id ] = array(
				'units_sold' => (int) $row->units_sold,
				'last_sale'  => $row->last_sale ? $row->last_sale : '',
			);
		}

		return $sales_map;
	}

	/**
	 * Batch-fetch per-role dealer pricing rules for a set of product/variation IDs.
	 *
	 * The Role Based Pricing plugin stores each role's rule under its own meta key,
	 * '{prefix}{role_slug}' (e.g. '_role_base_price_bronze'), as a DOUBLE-serialized
	 * array (the plugin serializes the array, then WordPress serializes it again on
	 * save), so each value is unserialized twice.
	 *
	 * @param int[] $product_ids Product/variation IDs to look up.
	 * @return array [ product_id => [ role_slug => rule_array ] ]
	 */
	private function fetch_role_prices( $product_ids ) {
		$db    = $this->wpdb;
		$roles = self::get_role_price_map();

		if ( empty( $product_ids ) || empty( $roles ) ) {
			return array();
		}

		// Build the exact meta keys to fetch: prefix + each role slug.
		$prefix    = self::get_role_price_meta_prefix();
		$meta_keys = array();
		foreach ( array_keys( $roles ) as $slug ) {
			$meta_keys[] = $prefix . $slug;
		}

		$product_ids = array_map( 'intval', $product_ids );
		$id_ph       = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );
		$key_ph      = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );

		$sql = "SELECT post_id, meta_key, meta_value
				FROM   {$db->postmeta}
				WHERE  post_id  IN ( {$id_ph} )
				AND    meta_key IN ( {$key_ph} )";

		$params = array_merge( $product_ids, $meta_keys );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$prepared = $db->prepare( $sql, ...$params );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $db->get_results( $prepared );

		if ( empty( $rows ) ) {
			return array();
		}

		$prefix_len = strlen( $prefix );
		$map        = array();

		foreach ( $rows as $r ) {
			$pid  = (int) $r->post_id;
			$slug = substr( $r->meta_key, $prefix_len ); // strip prefix → role slug

			// Values are DOUBLE-serialized, so unserialize twice. maybe_unserialize() is
			// safe on already-decoded values, so this is harmless if only single-encoded.
			$rule = maybe_unserialize( maybe_unserialize( $r->meta_value ) );

			if ( is_array( $rule ) ) {
				$map[ $pid ][ $slug ] = $rule;
			}
		}

		return $map;
	}

	// ============================================================
	// SUMMARY METRICS
	// ============================================================

	/**
	 * Compute summary bar metrics from the full (un-paginated) product rows.
	 *
	 * Called by SS_Inventory_Table after get_all_products() returns.
	 * Operates in PHP on the already-fetched result set (no extra DB query).
	 *
	 * @param array $rows Full array of product row objects from get_all_products().
	 * @return array {
	 *     @type int $total_skus       Total number of rows in the current filtered set.
	 *     @type int $total_in_stock   Sum of stock quantities (for items with stock management on).
	 *     @type int $total_units_sold Sum of units_sold across all rows.
	 *     @type int $out_of_stock     Count of rows where stock_status = 'outofstock'.
	 * }
	 */
	public function compute_summary_metrics( $rows ) {
		$total_skus       = count( $rows );
		$total_in_stock   = 0;
		$total_units_sold = 0;
		$out_of_stock     = 0;

		foreach ( $rows as $row ) {
			// Stock quantity — only when stock management is on and qty is numeric.
			if ( null !== $row->stock_qty && is_numeric( $row->stock_qty ) ) {
				$total_in_stock += (int) $row->stock_qty;
			}

			$total_units_sold += (int) $row->units_sold;

			if ( 'outofstock' === $row->stock_status ) {
				++$out_of_stock;
			}
		}

		return array(
			'total_skus'       => $total_skus,
			'total_in_stock'   => $total_in_stock,
			'total_units_sold' => $total_units_sold,
			'out_of_stock'     => $out_of_stock,
		);
	}

	// ============================================================
	// SORTING (display order only — never re-queries the database)
	// ============================================================

	/**
	 * Sort the merged product rows by a chosen column and direction.
	 *
	 * Runs in PHP on the full (cached) result set, so it does NOT trigger another
	 * database query. Called by SS_Inventory_Table (for the screen) and by
	 * SS_CSV_Export (so the exported file matches the on-screen order).
	 *
	 * Comparison rules:
	 *  - Numeric columns (stock_qty, units_sold) compare as numbers.
	 *  - Date column (last_sale) compares as Y-m-d strings (which sort chronologically).
	 *  - All other columns compare as case-insensitive strings.
	 *  - Empty / null / unmanaged values always sink to the BOTTOM, regardless of
	 *    asc/desc — so "no data" rows never float to the top of a descending sort.
	 *
	 * @param array  $rows    Array of product row objects from get_all_products().
	 * @param string $orderby Column key (already whitelist-validated by the caller).
	 * @param string $order   'asc' or 'desc'.
	 * @return array The same rows, re-ordered.
	 */
	public static function sort_rows( $rows, $orderby, $order ) {
		// Nothing to do for empty sets or a single row.
		if ( ! is_array( $rows ) || count( $rows ) < 2 ) {
			return $rows;
		}

		// Direction multiplier: 1 for ascending, -1 for descending.
		$dir = ( 'desc' === strtolower( (string) $order ) ) ? -1 : 1;

		// Which columns get numeric vs. date treatment. Every price_* column (Retail and
		// each dealer role) is numeric too.
		$numeric_cols = array( 'stock_qty', 'units_sold' );
		$is_numeric   = in_array( $orderby, $numeric_cols, true ) || 0 === strpos( (string) $orderby, 'price_' );
		$date_cols    = array( 'last_sale' );

		usort( $rows, function ( $a, $b ) use ( $orderby, $dir, $is_numeric, $date_cols ) {
			$va = isset( $a->$orderby ) ? $a->$orderby : null;
			$vb = isset( $b->$orderby ) ? $b->$orderby : null;

			// --- Numeric columns ---
			if ( $is_numeric ) {
				$a_empty = ( null === $va || '' === $va );
				$b_empty = ( null === $vb || '' === $vb );
				// Empty values always last (intentionally NOT multiplied by $dir).
				if ( $a_empty && $b_empty ) {
					return 0;
				} elseif ( $a_empty ) {
					return 1;
				} elseif ( $b_empty ) {
					return -1;
				}
				return ( (float) $va <=> (float) $vb ) * $dir;
			}

			// --- Date column ---
			if ( in_array( $orderby, $date_cols, true ) ) {
				$a_empty = empty( $va );
				$b_empty = empty( $vb );
				if ( $a_empty && $b_empty ) {
					return 0;
				} elseif ( $a_empty ) {
					return 1;
				} elseif ( $b_empty ) {
					return -1;
				}
				// Y-m-d strings sort chronologically with a plain string compare.
				return strcmp( (string) $va, (string) $vb ) * $dir;
			}

			// --- String columns (case-insensitive) ---
			$cmp = strcasecmp( (string) $va, (string) $vb );

			// For product_name, break ties by type_string so a variable product's
			// variations stay grouped together in a predictable order.
			if ( 0 === $cmp && 'product_name' === $orderby ) {
				$cmp = strcasecmp( (string) $a->type_string, (string) $b->type_string );
			}

			return $cmp * $dir;
		} );

		return $rows;
	}

	/**
	 * Remove rows that had zero units sold in the selected period.
	 *
	 * Runs in PHP on the (cached) result set — units_sold is computed during the
	 * sales merge, not in SQL, so this can't be a WHERE clause. Called by both the
	 * table renderer and the CSV export when the "Hide 0 units sold" box is checked.
	 *
	 * @param array $rows Array of product row objects from get_all_products().
	 * @return array Only the rows with units_sold > 0 (re-indexed).
	 */
	public static function filter_out_zero_sold( $rows ) {
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		return array_values( array_filter( $rows, function ( $row ) {
			return (int) $row->units_sold > 0;
		} ) );
	}

	/**
	 * Collect the distinct, non-empty SKUs present in a row set, each mapped to its
	 * Units Sold quantity for the current period, naturally sorted by SKU.
	 *
	 * Used to populate the SKU column's multi-select dropdown, where each SKU is shown
	 * with its quantity in parentheses, e.g. "1156 (12)". Because it's built from the
	 * rows BEFORE the SKU selection is applied, the dropdown always lists every SKU in
	 * the current category/date/stock/search set — not just the checked ones.
	 *
	 * @param array $rows Array of product row objects from get_all_products().
	 * @return array<string,int> Map of SKU => units sold, natural-case-insensitive
	 *                           sorted by SKU key. (Numeric SKU strings may surface as
	 *                           integer keys — callers must cast to string as needed.)
	 */
	public static function collect_sku_quantities( $rows ) {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$map = array();
		foreach ( $rows as $row ) {
			$sku = isset( $row->sku ) ? trim( (string) $row->sku ) : '';
			if ( '' === $sku ) {
				continue;
			}
			$qty = isset( $row->units_sold ) ? (int) $row->units_sold : 0;
			// Sum quantities if a SKU somehow appears on more than one row.
			if ( isset( $map[ $sku ] ) ) {
				$map[ $sku ] += $qty;
			} else {
				$map[ $sku ] = $qty;
			}
		}
		// Natural, case-insensitive sort BY KEY so RT-1, RT-2, RT-10 order sensibly.
		uksort( $map, 'strnatcasecmp' );
		return $map;
	}

	/**
	 * Keep only the rows whose SKU is in the selected set (exact match).
	 *
	 * Applied in PHP (post-cache) so toggling the SKU selection never re-queries the DB.
	 * Called by the table renderer and the CSV export.
	 *
	 * @param array    $rows Array of product row objects.
	 * @param string[] $skus Selected SKU strings to keep.
	 * @return array Filtered, re-indexed rows.
	 */
	public static function filter_by_skus( $rows, $skus ) {
		if ( ! is_array( $rows ) || empty( $skus ) ) {
			return $rows;
		}
		// Flip to an associative map for fast O(1) lookups.
		$wanted = array_flip( array_map( 'strval', $skus ) );
		return array_values( array_filter( $rows, function ( $row ) use ( $wanted ) {
			$sku = isset( $row->sku ) ? (string) $row->sku : '';
			return '' !== $sku && isset( $wanted[ $sku ] );
		} ) );
	}

	// ============================================================
	// ROLE-BASED PRICING (dealer-level prices)
	// ============================================================

	/**
	 * The dealer roles to show as price columns: role slug => display label, in order.
	 *
	 * Defaults match this store (Addify "Role Based Pricing for WooCommerce"). Override
	 * via the 'ss_inv_role_price_roles' filter to adapt to a different store's roles.
	 *
	 * @return array<string,string>
	 */
	public static function get_role_price_map() {
		return apply_filters( 'ss_inv_role_price_roles', array(
			'bronze'            => 'Bronze',
			'platinum'          => 'Platinum',
			'pinnacle_trailers' => 'Pinnacle Trailers',
		) );
	}

	/**
	 * The post-meta key PREFIX for per-role pricing rules. Each role stores its rule
	 * under {prefix}{role_slug} — e.g. '_role_base_price_bronze' (Addify). The value is
	 * a double-serialized array. Override the prefix via 'ss_inv_role_price_meta_prefix'.
	 *
	 * @return string
	 */
	public static function get_role_price_meta_prefix() {
		return (string) apply_filters( 'ss_inv_role_price_meta_prefix', '_role_base_price_' );
	}

	/**
	 * All price columns in display order: tier key => label. Always starts with
	 * 'retail' (the regular price), then one entry per configured dealer role. The
	 * row property for each tier is 'price_' . $key (e.g. price_retail, price_bronze).
	 *
	 * @return array<string,string>
	 */
	public static function get_price_columns() {
		return array_merge( array( 'retail' => __( 'Retail', 'ss-inventory-reporter' ) ), self::get_role_price_map() );
	}

	/**
	 * Compute one role's price from the regular price and that role's rule.
	 *
	 * Mirrors the Addify plugin's adjustment types. Returns the regular price unchanged
	 * when there is no active rule for the role, so a product with no dealer override
	 * simply shows retail for that tier.
	 *
	 * Only the single-unit base price is computed: quantity-tier rules (min_qty > 1) and
	 * rules outside their start/end date window are treated as not currently applicable.
	 *
	 * @param float      $regular The product's regular (retail) price.
	 * @param array|null $rule    The role's rule array, or null if none.
	 * @return float The computed price, rounded to 2 decimals.
	 */
	public static function compute_role_price( $regular, $rule ) {
		if ( ! is_array( $rule ) ) {
			return $regular;
		}

		$type    = isset( $rule['discount_type'] )  ? $rule['discount_type']  : '';
		$value   = isset( $rule['discount_value'] ) ? $rule['discount_value'] : '';
		$replace = isset( $rule['replace_orignal_price'] ) ? $rule['replace_orignal_price'] : 'yes';

		// No usable rule → retail. ('replace_orignal_price' = 'no' means the rule is off.)
		if ( '' === $type || '' === $value || ! is_numeric( $value ) || 'no' === $replace ) {
			return $regular;
		}

		// Quantity-tier rule (kicks in above 1 unit) → show retail as the base price.
		$min_qty = isset( $rule['min_qty'] ) ? $rule['min_qty'] : '';
		if ( '' !== $min_qty && (int) $min_qty > 1 ) {
			return $regular;
		}

		// Date-limited rule that is not currently in effect → retail.
		$today = current_time( 'Y-m-d' );
		$start = isset( $rule['start_date'] ) ? trim( (string) $rule['start_date'] ) : '';
		$end   = isset( $rule['end_date'] )   ? trim( (string) $rule['end_date'] )   : '';
		if ( ( '' !== $start && $today < $start ) || ( '' !== $end && $today > $end ) ) {
			return $regular;
		}

		$value = (float) $value;
		switch ( $type ) {
			case 'fixed_price':         $price = $value;                          break;
			case 'fixed_decrease':      $price = $regular - $value;               break;
			case 'fixed_increase':      $price = $regular + $value;               break;
			case 'percentage_decrease': $price = $regular * ( 1 - $value / 100 ); break;
			case 'percentage_increase': $price = $regular * ( 1 + $value / 100 ); break;
			default:                    return $regular; // Unknown type — don't guess.
		}

		if ( $price < 0 ) {
			$price = 0;
		}
		return round( $price, 2 );
	}

	/**
	 * Keep only rows whose price for the chosen tier falls within [min, max].
	 *
	 * Applied in PHP (post-cache) like the SKU and hide-zero filters. Rows with no price
	 * for the chosen tier are excluded whenever a min or max bound is set.
	 *
	 * @param array  $rows Product row objects.
	 * @param string $tier Tier key ('retail' or a role slug). Empty = no price filter.
	 * @param string $min  Minimum price, or '' for no minimum.
	 * @param string $max  Maximum price, or '' for no maximum.
	 * @return array Filtered, re-indexed rows.
	 */
	public static function filter_by_price( $rows, $tier, $min, $max ) {
		if ( ! is_array( $rows ) || '' === $tier ) {
			return $rows;
		}
		$has_min = ( '' !== $min && is_numeric( $min ) );
		$has_max = ( '' !== $max && is_numeric( $max ) );
		if ( ! $has_min && ! $has_max ) {
			return $rows; // No bounds set — nothing to filter.
		}

		$prop  = 'price_' . $tier;
		$min_f = $has_min ? (float) $min : null;
		$max_f = $has_max ? (float) $max : null;

		return array_values( array_filter( $rows, function ( $row ) use ( $prop, $min_f, $max_f ) {
			$val = isset( $row->$prop ) ? $row->$prop : null;
			if ( null === $val || '' === $val ) {
				return false; // No price for this tier — excluded while filtering.
			}
			$val = (float) $val;
			if ( null !== $min_f && $val < $min_f ) {
				return false;
			}
			if ( null !== $max_f && $val > $max_f ) {
				return false;
			}
			return true;
		} ) );
	}
}
