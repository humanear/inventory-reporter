# Changelog

All notable changes to **Inventory Reporter** are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [1.4.1] - 2026-07-16
### Added
- Dealer price columns: a **Retail** column plus one per dealer role (**Bronze**,
  **Platinum**, **Pinnacle Trailers**), computed from the Role Based Pricing for
  WooCommerce plugin's per-product rules (per-role `_role_base_price_{role}` meta,
  double-serialized). Handles all adjustment types (fixed price, fixed
  increase/decrease, percentage increase/decrease). Columns are sortable and
  included in the CSV export.
- Price filter: choose a tier (Retail or a dealer role) and set a min and/or max
  price. Runs in PHP on the cached data and carries through sorting, pagination,
  and the CSV export.
- `ss_inv_role_price_roles` and `ss_inv_role_price_meta_prefix` filters so other
  stores can adapt the role labels and pricing meta key prefix.

## [1.3.3] - 2026-06-25
### Security
- Hardened the CSV export against formula/CSV injection: a cell that begins with
  a trigger character (`=`, `+`, `-`, `@`, tab, or carriage return) is now
  prefixed with a single quote instead of having the character stripped. The
  quote neutralizes the cell in Excel/LibreOffice/Google Sheets while preserving
  the original value, and the trigger list now also covers tab and carriage
  return.
### Fixed
- Data-fidelity bug in the CSV export where a leading `-` was removed from values
  (e.g. a negative/backordered stock quantity like `-3`, or a SKU such as `-100`).

## [1.3.2] - 2026-06-24
### Added
- Each SKU in the SKU column filter now shows its Units Sold quantity for the
  selected period in parentheses, e.g. `1156 (12)`.

## [1.3.1] - 2026-06-24
### Changed
- Reworked the SKU column filter into a multi-select checklist. Opening the
  **Filter SKUs** dropdown lists every SKU in the current category/date/stock
  result set; tick any number and apply to narrow the table to just those.
  Replaces the previous free-text "contains" SKU box.

## [1.3.0] - 2026-06-24
### Added
- Column-level SKU filter (initial version: a free-text "contains" match).
- **Hide 0 units sold** toggle in the toolbar to drop products with no sales
  in the selected period.
### Changed
- CSV export filename is now `YYYY.MM.DD-{site-slug}-inventory-report.csv`
  (e.g. `2026.06.24-sioux-city-tarp-inventory-report.csv`).

## [1.2.0] - 2026-06-24
### Added
- Click-to-sort on every column header (ascending/descending), applied across
  the full result set and reflected in the CSV export.
- Multi-category filtering via a checkbox list (matches any selected category,
  child categories included).

## [1.1.1] - 2026-06-24
### Fixed
- Variable (parent) products no longer appear as phantom "Simple" rows above
  their variations. Parents are now detected by their variation relationship
  rather than a stored product-type label.

## [1.1.0] - 2026-06-24
### Changed
- White-labeled the report: the page title now uses the site's own name, and
  all branding was made generic.

## [1.0.0] - 2026-06-24
### Added
- Initial release: WooCommerce inventory report with stock levels, sales
  history by period, category/stock/search filters, summary metrics,
  pagination, and CSV export. Read-only; never modifies stock.
