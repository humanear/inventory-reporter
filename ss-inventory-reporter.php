<?php
/**
 * Plugin Name:  Inventory Reporter
 * Plugin URI:   https://humanear.com
 * Description:  WooCommerce inventory reporting tool with sales history, filtering, and CSV export. Admin-only. Read-only — does not modify stock levels.
 * Version:      1.4.1
 * Author:       Humanear, Inc.
 * Author URI:   https://humanear.com
 * License:      GPL-2.0+
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  ss-inventory-reporter
 * Requires PHP: 8.0
 *
 * SECURITY NOTE: This plugin reads live WooCommerce data. Security is the top priority.
 * Every untrusted input is treated as hostile. See class files for full implementation.
 */

// ============================================================
// ABSPATH GUARD — prevents direct file execution.
// Every PHP file in this plugin has this guard at the top.
// ============================================================
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// ============================================================
// PLUGIN CONSTANTS
// ============================================================

/** Plugin version string — used for asset cache-busting. */
define( 'SS_INV_VERSION', '1.4.1' );

/** Absolute path to this plugin's directory (with trailing slash). */
define( 'SS_INV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/** URL to this plugin's directory (with trailing slash). */
define( 'SS_INV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/** Per-page row count for the inventory table. */
define( 'SS_INV_PER_PAGE', 50 );

/**
 * Class SS_Inventory_Reporter
 *
 * Main plugin controller. Responsibilities:
 *  - Check that WooCommerce is active before doing anything.
 *  - Load the three supporting classes.
 *  - Register the WP Admin sub-menu page under WooCommerce.
 *  - Enqueue CSS/JS assets only on our admin page.
 *  - Intercept CSV export requests early (before headers are sent).
 *  - Sanitize and validate every incoming filter parameter.
 *  - Render the admin page.
 *
 * All user capability checks and nonce verifications happen in
 * this class or are delegated to the CSV export class.
 */
class SS_Inventory_Reporter {

	/**
	 * Database query handler.
	 *
	 * @var SS_Inventory_Query
	 */
	private $query;

	/**
	 * HTML table renderer.
	 *
	 * @var SS_Inventory_Table
	 */
	private $table;

	/**
	 * CSV export handler.
	 *
	 * @var SS_CSV_Export
	 */
	private $csv_export;

	/**
	 * Constructor. Hooks into WordPress lifecycle.
	 * We defer all real work to plugins_loaded so other plugins
	 * (including WooCommerce) are guaranteed to be loaded first.
	 */
	public function __construct() {
		// Show admin notice if WooCommerce is missing.
		add_action( 'admin_notices', array( $this, 'maybe_show_woocommerce_notice' ) );

		// All substantive initialization happens after all plugins are loaded.
		add_action( 'plugins_loaded', array( $this, 'init' ) );
	}

	/**
	 * Show an admin notice if WooCommerce is not active.
	 * This fires on 'admin_notices' every page load; we check WC status inline.
	 *
	 * @return void
	 */
	public function maybe_show_woocommerce_notice() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'The Inventory Reporter plugin requires WooCommerce to be installed and active.', 'ss-inventory-reporter' )
				. '</p></div>';
		}
	}

	/**
	 * Initialize the plugin once all plugins are loaded.
	 * Bails silently if WooCommerce is not active — the admin notice
	 * above handles the user-facing message.
	 *
	 * @return void
	 */
	public function init() {
		// Safety check: if WooCommerce isn't active, do nothing further.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Load the three supporting class files.
		require_once SS_INV_PLUGIN_DIR . 'includes/class-inventory-query.php';
		require_once SS_INV_PLUGIN_DIR . 'includes/class-inventory-table.php';
		require_once SS_INV_PLUGIN_DIR . 'includes/class-csv-export.php';

		// Instantiate the classes.
		$this->query      = new SS_Inventory_Query();
		$this->csv_export = new SS_CSV_Export( $this->query );
		$this->table      = new SS_Inventory_Table( $this->query );

		// Register the admin sub-menu page under WooCommerce.
		add_action( 'admin_menu', array( $this, 'register_menu' ) );

		// Enqueue our CSS/JS — only on our specific admin page.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// === SECURITY: CSV export is intercepted HERE, on admin_init,
		// BEFORE any page output is generated. This ensures we can
		// send proper HTTP download headers without WordPress echoing
		// anything first. The capability check and nonce verification
		// happen inside maybe_handle_csv_export() — not just the menu check.
		add_action( 'admin_init', array( $this, 'maybe_handle_csv_export' ) );
	}

	/**
	 * Register a sub-menu page under the WooCommerce menu group.
	 *
	 * Capability 'manage_woocommerce' restricts the menu link to Admins/Shop Managers.
	 * NOTE: The menu registration alone does NOT block direct URL access.
	 * Independent capability checks are performed in render_page() and
	 * maybe_handle_csv_export() as required by the security specification.
	 *
	 * @return void
	 */
	public function register_menu() {
		// Build the page <title> dynamically from the WordPress site name
		// (Settings → General → Site Title) so the plugin is white-label and
		// works on any site without editing the code per install.
		// translators: %s is the WordPress site name, e.g. "Acme Widgets".
		$page_title = sprintf( __( '%s Inventory Report', 'ss-inventory-reporter' ), get_bloginfo( 'name' ) );

		add_submenu_page(
			'woocommerce',                                                         // Parent: WooCommerce top menu.
			$page_title,                                                            // Page <title> — e.g. "Acme Widgets Inventory Report".
			__( 'Inventory Report', 'ss-inventory-reporter' ),                     // Menu link text (kept generic).
			'manage_woocommerce',                                                   // Minimum capability to see the link.
			'ss-inventory-report',                                                  // Menu slug (also used in URL: ?page=ss-inventory-report).
			array( $this, 'render_page' )                                          // Callback that renders the page.
		);
	}

	/**
	 * Enqueue plugin CSS and JS.
	 * Only loads on our admin page to avoid polluting other WP Admin screens.
	 *
	 * @param string $hook The current admin page hook (e.g. 'woocommerce_page_ss-inventory-report').
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		// The hook suffix for WooCommerce sub-menu pages follows this pattern.
		if ( 'woocommerce_page_ss-inventory-report' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'ss-inventory-reporter',
			SS_INV_PLUGIN_URL . 'assets/admin.css',
			array(),          // No CSS dependencies.
			SS_INV_VERSION    // Version for cache-busting.
		);

		wp_enqueue_script(
			'ss-inventory-reporter',
			SS_INV_PLUGIN_URL . 'assets/admin.js',
			array(),          // Vanilla JS — no jQuery dependency.
			SS_INV_VERSION,
			true              // Load in footer so DOM is ready.
		);
	}

	// ============================================================
	// EARLY CSV EXPORT HANDLER
	// ============================================================

	/**
	 * Detect and handle a CSV export request before any output is generated.
	 *
	 * Fires on 'admin_init'. We check:
	 *   1. Are we on our admin page?
	 *   2. Is &export=csv in the URL?
	 *   3. Does the current user have the required capability?
	 *   4. Is the CSV-specific nonce valid?
	 *
	 * If all pass, we hand off to SS_CSV_Export::handle_export(), which
	 * streams the file and calls exit(). Nothing else runs after.
	 *
	 * SECURITY: This method performs its OWN independent capability check.
	 * It does NOT rely on the menu registration for access control.
	 *
	 * @return void
	 */
	public function maybe_handle_csv_export() {
		// We only operate in the admin context.
		if ( ! is_admin() ) {
			return;
		}

		// Check we're on our specific page slug.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below after this gate.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'ss-inventory-report' !== $page ) {
			return;
		}

		// Check the export parameter — only the exact string 'csv' is accepted.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below.
		$export_raw = isset( $_GET['export'] ) ? sanitize_text_field( wp_unslash( $_GET['export'] ) ) : '';
		if ( 'csv' !== $export_raw ) {
			return; // Not a CSV export request — nothing to do.
		}

		// === SECURITY 10.1: Independent capability check. ===
		// The WP menu registration is NOT sufficient — anyone who knows the URL
		// could reach this handler. We must verify capability explicitly.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'ss-inventory-reporter' ) );
		}

		// === SECURITY 10.2: Verify the CSV-specific nonce. ===
		// This nonce is separate from the filter form nonce, as required.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized via sanitize_text_field below.
		$nonce = isset( $_GET['ss_export_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['ss_export_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ss_inventory_csv_export' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'ss-inventory-reporter' ) );
		}

		// Collect and sanitize all filter parameters (same logic as the page render).
		$filters = $this->get_sanitized_filters( false ); // false = skip filter-form nonce check here (already checked above).

		// Hand off to the CSV export class. This will stream the file and exit.
		$this->csv_export->handle_export( $filters );

		// This line is never reached because handle_export() calls exit().
		// It is here to make the flow explicit for code reviewers.
		exit;
	}

	// ============================================================
	// PAGE RENDER
	// ============================================================

	/**
	 * Render the main Inventory Report admin page.
	 *
	 * Called by WordPress when the user visits ?page=ss-inventory-report.
	 * SECURITY: Performs an independent capability check at the very top,
	 * before any queries or output. Never relies on menu registration alone.
	 *
	 * @return void
	 */
	public function render_page() {
		// === SECURITY 10.1: Independent capability check. ===
		// This must be the FIRST thing that runs — before queries, before output.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'ss-inventory-reporter' ) );
		}

		// Sanitize and validate all incoming filter parameters.
		$filters = $this->get_sanitized_filters( true ); // true = verify filter nonce if form was submitted.

		// Delegate all rendering to the table class.
		$this->table->render( $filters );
	}

	// ============================================================
	// FILTER SANITIZATION
	// ============================================================

	/**
	 * Read, sanitize, and validate all filter parameters from $_GET.
	 *
	 * This is the single authoritative source of sanitized filter values.
	 * It is called by both the page renderer and the CSV export handler.
	 *
	 * SECURITY (Section 10.3):
	 *  - Every $_GET value is treated as hostile.
	 *  - Each input type has its own sanitization strategy.
	 *  - Invalid values are silently replaced with safe defaults.
	 *  - Unexpected values are logged to WP debug log.
	 *
	 * SECURITY (Section 10.2 — Nonce):
	 *  - When $verify_filter_nonce is true AND the filter form was submitted,
	 *    the filter nonce is required and verified. Failure → wp_die().
	 *
	 * @param bool $verify_filter_nonce Whether to verify the ss_inventory_filter nonce.
	 *                                  Pass true for page renders, false when called from
	 *                                  the CSV export handler (which verifies its own nonce).
	 * @return array {
	 *     Sanitized filter values.
	 *
	 *     @type string $date_range    Preset key e.g. 'last_30_days'.
	 *     @type string $date_from     Y-m-d start date (custom range or computed from preset).
	 *     @type string $date_to       Y-m-d end date   (custom range or computed from preset).
	 *     @type int    $category      Term ID, or 0 for "All Categories".
	 *     @type string $stock_status  One of: '', 'instock', 'outofstock', 'lowstock', 'onbackorder'.
	 *     @type string $search        Sanitized search string.
	 *     @type int    $paged         Current page number (≥ 1).
	 *     @type bool   $refresh_cache Whether to bust the transient cache.
	 *     @type bool   $submitted     Whether the filter form was explicitly submitted.
	 * }
	 */
	public function get_sanitized_filters( $verify_filter_nonce = true ) {

		// Detect whether the filter form was actually submitted.
		// We use a dedicated hidden field 'ss_filtered' in the form.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$submitted = isset( $_GET['ss_filtered'] ) && '1' === $_GET['ss_filtered'];

		// === SECURITY 10.2: Nonce verification for filter form. ===
		if ( $verify_filter_nonce && $submitted ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$filter_nonce = isset( $_GET['ss_filter_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['ss_filter_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $filter_nonce, 'ss_inventory_filter' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'ss-inventory-reporter' ) );
			}
		}

		// ----------------------------------------------------------
		// DATE RANGE PRESET — Whitelist validation only.
		// ----------------------------------------------------------
		$allowed_presets = array(
			'last_7_days', 'last_30_days', 'last_90_days',
			'this_month',  'last_month',
			'this_year',   'last_year',
			'custom',
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$preset_raw = isset( $_GET['date_range'] ) ? sanitize_text_field( wp_unslash( $_GET['date_range'] ) ) : 'last_30_days';
		if ( in_array( $preset_raw, $allowed_presets, true ) ) {
			$date_range = $preset_raw;
		} else {
			// Value is not in the whitelist — log and fall back to default.
			if ( ! empty( $preset_raw ) ) {
				error_log( 'SS Inventory Reporter: Invalid date_range value rejected: ' . sanitize_text_field( $preset_raw ) );
			}
			$date_range = 'last_30_days';
		}

		// ----------------------------------------------------------
		// CUSTOM DATE RANGE — Format validation with DateTime.
		// Only relevant when preset is 'custom'.
		// ----------------------------------------------------------
		$date_from = '';
		$date_to   = '';

		if ( 'custom' === $date_range ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$from_raw = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$to_raw   = isset( $_GET['date_to'] )   ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) )   : '';

			// Strict Y-m-d validation using DateTime::createFromFormat.
			// We also check that re-formatting the parsed date matches the input,
			// which catches dates like '2025-13-01' that PHP would roll over.
			$from_dt = DateTime::createFromFormat( 'Y-m-d', $from_raw );
			if ( $from_dt && $from_dt->format( 'Y-m-d' ) === $from_raw ) {
				$date_from = $from_raw;
			} else {
				error_log( 'SS Inventory Reporter: Invalid date_from value rejected: ' . sanitize_text_field( $from_raw ) );
			}

			$to_dt = DateTime::createFromFormat( 'Y-m-d', $to_raw );
			if ( $to_dt && $to_dt->format( 'Y-m-d' ) === $to_raw ) {
				$date_to = $to_raw;
			} else {
				error_log( 'SS Inventory Reporter: Invalid date_to value rejected: ' . sanitize_text_field( $to_raw ) );
			}

			// If custom dates are missing or invalid, fall back to last_30_days preset.
			if ( empty( $date_from ) || empty( $date_to ) ) {
				$date_range = 'last_30_days';
				$date_from  = '';
				$date_to    = '';
			}
		}

		// Compute the actual date range from the preset (or use validated custom dates).
		list( $date_from, $date_to ) = $this->compute_date_range( $date_range, $date_from, $date_to );

		// ----------------------------------------------------------
		// CATEGORY — now MULTI-VALUE. Accepts category[]=1&category[]=2 from the
		// checkbox list. We coerce to an array, absint() every entry, drop zeros
		// and duplicates. An EMPTY array means "All Categories".
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$category_raw = isset( $_GET['category'] ) ? wp_unslash( $_GET['category'] ) : array();
		// Tolerate a single scalar value too (e.g. an old bookmarked ?category=5 URL).
		if ( ! is_array( $category_raw ) ) {
			$category_raw = array( $category_raw );
		}
		$category = array();
		foreach ( $category_raw as $cat_id ) {
			$cat_id = absint( $cat_id ); // Any non-integer becomes 0.
			if ( $cat_id > 0 ) {
				$category[] = $cat_id;
			}
		}
		$category = array_values( array_unique( $category ) );

		// ----------------------------------------------------------
		// STOCK STATUS — Whitelist validation only.
		// ----------------------------------------------------------
		$allowed_stock_statuses = array( '', 'instock', 'outofstock', 'lowstock', 'onbackorder' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$stock_status_raw = isset( $_GET['stock_status'] ) ? sanitize_text_field( wp_unslash( $_GET['stock_status'] ) ) : '';
		if ( in_array( $stock_status_raw, $allowed_stock_statuses, true ) ) {
			$stock_status = $stock_status_raw;
		} else {
			if ( ! empty( $stock_status_raw ) ) {
				error_log( 'SS Inventory Reporter: Invalid stock_status value rejected: ' . sanitize_text_field( $stock_status_raw ) );
			}
			$stock_status = '';
		}

		// ----------------------------------------------------------
		// SEARCH — sanitize_text_field() strips tags, encodes HTML entities,
		// removes extra whitespace.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';

		// ----------------------------------------------------------
		// PAGINATION — absint() ensures a positive integer.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		if ( $paged < 1 ) {
			$paged = 1;
		}

		// ----------------------------------------------------------
		// REFRESH CACHE — only accept the literal string '1'.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$refresh_cache = isset( $_GET['refresh_cache'] ) && '1' === $_GET['refresh_cache'];

		// ----------------------------------------------------------
		// SORT: ORDERBY — whitelist of sortable row properties only.
		// Anything not on the list falls back to the default 'product_name'.
		// (Sorting is applied in PHP on the cached result set — see
		// SS_Inventory_Query::sort_rows() — so it never re-runs the DB query.)
		// ----------------------------------------------------------
		$allowed_orderby = array(
			'product_name', 'sku', 'type_string', 'categories',
			'stock_status', 'stock_qty', 'units_sold', 'last_sale',
		);
		// Add the price columns too (price_retail + price_{role} for each dealer role).
		foreach ( array_keys( SS_Inventory_Query::get_price_columns() ) as $price_tier_key ) {
			$allowed_orderby[] = 'price_' . $price_tier_key;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby_raw = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : 'product_name';
		$orderby     = in_array( $orderby_raw, $allowed_orderby, true ) ? $orderby_raw : 'product_name';

		// ----------------------------------------------------------
		// SORT: ORDER — only 'asc' or 'desc'; anything else defaults to 'asc'.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_raw = isset( $_GET['order'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) : 'asc';
		$order     = ( 'desc' === $order_raw ) ? 'desc' : 'asc';

		// ----------------------------------------------------------
		// SKU FILTER — MULTI-SELECT of exact SKUs chosen from the SKU column dropdown.
		// Accepts sku[]=ABC-1&sku[]=ABC-2. Each entry is sanitized and trimmed; empties
		// are dropped and duplicates removed. Empty array = no SKU filter.
		// This is applied as a DISPLAY filter in PHP (see SS_Inventory_Table::render()),
		// NOT in SQL — that way the dropdown can list every SKU in the current category
		// set without the current selection narrowing the list.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sku_raw = isset( $_GET['sku'] ) ? wp_unslash( $_GET['sku'] ) : array();
		// Tolerate a single scalar value (e.g. an old/bookmarked ?sku=ABC URL).
		if ( ! is_array( $sku_raw ) ) {
			$sku_raw = array( $sku_raw );
		}
		$sku = array();
		foreach ( $sku_raw as $one_sku ) {
			$one_sku = trim( sanitize_text_field( $one_sku ) );
			if ( '' !== $one_sku ) {
				$sku[] = $one_sku;
			}
		}
		$sku = array_values( array_unique( $sku ) );

		// ----------------------------------------------------------
		// HIDE ZERO SOLD — checkbox. Only the literal string '1' enables it.
		// This is a DISPLAY filter applied in PHP after the data is fetched
		// (units_sold is computed in PHP, not in the SQL), so toggling it never
		// re-queries the database.
		// ----------------------------------------------------------
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$hide_zero_sold = isset( $_GET['hide_zero_sold'] ) && '1' === $_GET['hide_zero_sold'];

		// ----------------------------------------------------------
		// PRICE FILTER — min/max range on a chosen price tier (Retail or a dealer role).
		// price_tier is whitelisted to 'retail' or a configured role slug ('' = off).
		// price_min / price_max are kept as numeric strings ('' when unset). Applied as a
		// DISPLAY filter in PHP (see SS_Inventory_Query::filter_by_price()), never in SQL.
		// ----------------------------------------------------------
		$allowed_price_tiers = array_keys( SS_Inventory_Query::get_price_columns() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$price_tier_raw = isset( $_GET['price_tier'] ) ? sanitize_text_field( wp_unslash( $_GET['price_tier'] ) ) : '';
		$price_tier     = in_array( $price_tier_raw, $allowed_price_tiers, true ) ? $price_tier_raw : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$price_min_raw = isset( $_GET['price_min'] ) ? sanitize_text_field( wp_unslash( $_GET['price_min'] ) ) : '';
		$price_min     = is_numeric( $price_min_raw ) ? (string) (float) $price_min_raw : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$price_max_raw = isset( $_GET['price_max'] ) ? sanitize_text_field( wp_unslash( $_GET['price_max'] ) ) : '';
		$price_max     = is_numeric( $price_max_raw ) ? (string) (float) $price_max_raw : '';

		return array(
			'date_range'     => $date_range,
			'date_from'      => $date_from,
			'date_to'        => $date_to,
			'category'       => $category,
			'stock_status'   => $stock_status,
			'search'         => $search,
			'paged'          => $paged,
			'refresh_cache'  => $refresh_cache,
			'submitted'      => $submitted,
			'orderby'        => $orderby,
			'order'          => $order,
			'sku'            => $sku,
			'hide_zero_sold' => $hide_zero_sold,
			'price_tier'     => $price_tier,
			'price_min'      => $price_min,
			'price_max'      => $price_max,
		);
	}

	/**
	 * Compute the actual date_from and date_to strings (Y-m-d) from a preset name.
	 *
	 * For 'custom' preset, the provided $date_from/$date_to are returned as-is.
	 *
	 * @param string $preset    Preset key (e.g. 'last_30_days').
	 * @param string $date_from Already-validated date_from (for 'custom' preset).
	 * @param string $date_to   Already-validated date_to   (for 'custom' preset).
	 * @return array [ $date_from (Y-m-d), $date_to (Y-m-d) ]
	 */
	private function compute_date_range( $preset, $date_from, $date_to ) {
		$today = new DateTime( 'now', new DateTimeZone( wp_timezone_string() ) );

		switch ( $preset ) {
			case 'last_7_days':
				$from = ( clone $today )->modify( '-6 days' );
				$to   = $today;
				break;

			case 'last_30_days':
				$from = ( clone $today )->modify( '-29 days' );
				$to   = $today;
				break;

			case 'last_90_days':
				$from = ( clone $today )->modify( '-89 days' );
				$to   = $today;
				break;

			case 'this_month':
				$from = ( clone $today )->modify( 'first day of this month' );
				$to   = $today;
				break;

			case 'last_month':
				$from = ( clone $today )->modify( 'first day of last month' );
				$to   = ( clone $today )->modify( 'last day of last month' );
				break;

			case 'this_year':
				$from = new DateTime( $today->format( 'Y' ) . '-01-01', new DateTimeZone( wp_timezone_string() ) );
				$to   = $today;
				break;

			case 'last_year':
				$last_year = (int) $today->format( 'Y' ) - 1;
				$from      = new DateTime( $last_year . '-01-01', new DateTimeZone( wp_timezone_string() ) );
				$to        = new DateTime( $last_year . '-12-31', new DateTimeZone( wp_timezone_string() ) );
				break;

			case 'custom':
				// Already validated above — return as-is.
				return array( $date_from, $date_to );

			default:
				// Fallback — should never reach here given whitelist check above.
				$from = ( clone $today )->modify( '-29 days' );
				$to   = $today;
				break;
		}

		return array( $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) );
	}
}

// ============================================================
// BOOTSTRAP
// Instantiate the main class. WordPress hooks are registered inside.
// ============================================================
new SS_Inventory_Reporter();
