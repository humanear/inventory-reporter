/**
 * Inventory Reporter — Admin JavaScript
 *
 * Vanilla JS only (no jQuery, no frameworks).
 * Loaded in the footer so the DOM is fully ready when this runs.
 *
 * Current responsibilities:
 *  - Show / hide the custom date range inputs when "Custom Range" is selected
 *    in the date preset dropdown.
 *
 * Intentionally minimal: all filtering is done server-side via GET form submission,
 * not AJAX. This keeps the logic simple and avoids race conditions.
 */

( function () {

	'use strict';

	// ============================================================
	// CUSTOM DATE RANGE TOGGLE
	// ============================================================

	/**
	 * Show or hide the #ss-custom-date-range element based on the
	 * selected value in the #ss-date-range dropdown.
	 *
	 * The custom date pickers are in a div that starts hidden (set via
	 * PHP-rendered inline style when the page loads). This JS reacts to
	 * dropdown changes after the page is loaded.
	 */
	function initDateRangeToggle() {
		var dateRangeSelect  = document.getElementById( 'ss-date-range' );
		var customDateGroup  = document.getElementById( 'ss-custom-date-range' );

		// Bail gracefully if either element is missing (shouldn't happen, but safe).
		if ( ! dateRangeSelect || ! customDateGroup ) {
			return;
		}

		/**
		 * Update visibility of the custom date inputs.
		 * @param {string} value - Current value of the date range dropdown.
		 */
		function toggleCustomDates( value ) {
			if ( 'custom' === value ) {
				customDateGroup.style.display = ''; // Show (remove inline style).
			} else {
				customDateGroup.style.display = 'none';
			}
		}

		// Run once on page load in case 'custom' is already selected
		// (e.g. the page reloaded after the form was submitted with custom dates).
		toggleCustomDates( dateRangeSelect.value );

		// React to dropdown changes.
		dateRangeSelect.addEventListener( 'change', function () {
			toggleCustomDates( this.value );
		} );
	}

	// ============================================================
	// INITIALIZE
	// ============================================================

	/**
	 * Bootstrap all UI enhancements once the DOM is available.
	 * Since this script is loaded in the footer, the DOM is already ready
	 * by the time this runs — no DOMContentLoaded wrapper needed.
	 * But we add it anyway for defensive correctness in case script loading
	 * order ever changes.
	 */
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initDateRangeToggle );
	} else {
		// DOM is already ready.
		initDateRangeToggle();
	}

} )();
