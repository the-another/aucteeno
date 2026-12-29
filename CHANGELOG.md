# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.19.0

### Added
- Action `aucteeno_listing_queried` ($kind, $args, $result) after a listing is answered by its own query.
- Action `aucteeno_hps_row_deleting` ($kind, $id) while the row still exists.

### Changed
- Listing cards build auction and item links from the slugs the listing query already read, so a card no longer builds the WooCommerce product (and for a lot, its auction) to find its link.

## 1.18.0

### Changed
- WordPress core search (`?s=`, `/search/<term>/` and their feeds) runs again instead of redirecting to the Search Auctions page, and no longer searches auctions or items.
- On a search page, an auctions or items Query Loop block shows what the search found instead of a lot listing.
- For visitors who cannot edit products, the public product APIs (`/wc/store/v1/products`, its `collection-data`, `/wp/v2/product` and `/wp/v2/search`) no longer return auctions or items; searching them scanned the whole catalog.
- Filter `aucteeno_search_excluded_product_types` changes which types are left out; an empty value turns both off.
- Filter `aucteeno_search_results_page` now names only the page that gets the search feed; an empty value turns the feed off.

## 1.17.0

### Added
- Filter `aucteeno_product_cta_url` for the external URL the product button opens.

### Changed
- The product button no longer adds `utm_source` / `utm_medium` to outbound links. Sites that want tracking add it through the filter.

## 1.16.0

### Added
- RSS feed on the Search Auctions page (`/search-auctions/feed/?keyword=...`) listing the matching auctions, advertised in the page head.
- Filter `aucteeno_search_results_page` names the page (by path) that replaces core search. Default `search-auctions`; an empty value keeps core search.

### Changed
- WordPress core search (`?s=`, `/search/<term>/` and their feeds) redirects to the Search Auctions page instead of running core's search query over every post.

## 1.14.1

### Fixed
- Block stylesheets are versioned with the plugin version instead of the WordPress version, so browsers and CDNs fetch the new file after an update.

## 1.14.0

### Added
- Filter `aucteeno_pre_listing_query` lets another source (such as a search server) answer item and auction listings with a list of ids and a total. Returning `null` keeps the SQL query.
- `Database_Items::hydrate_listing()` and `Database_Auctions::hydrate_listing()` build a listing result for known ids.
- `aucteeno_lot_price()` global function: the price shown for a lot.
- Filter `aucteeno_listing_query_args` changes the listing query arguments of the Query Loop block and the `html` and `search_row` REST formats.
- Filter `aucteeno_listing_extra_query_keys` names request parameters to pass to listing queries in `extra`. Paging and infinite scroll keep them.
- The search block shows the term from the page URL (`keyword` or `s`) in its trigger and input.
- Filter `aucteeno_search_filter_fields` adds filters under the search box input. They narrow the live results, are kept in the results page URL and are filled from it. With filters, live results are always on.
- A search filter select with `searchable` set is a searchable dropdown; options may carry a `depth`.
- A search filter select may name its empty choice (`empty_label`) and may order instead of filter (`ordering`): "Clear filters" keeps it.
- Live search shows a spinner while it is pending and dims the previous results.
- Live results name the auctioneer, with their logo. A closing time more than 7 days away shows as a date in the site's date format. The `search_row` REST format has `ends_date`, `seller_name` and `seller_logo`.
- While the search modal is open, the page behind it does not scroll.
- The search block sends a REST nonce only for logged-in users, so cached pages don't fail for visitors.

### Fixed
- The query loop block sends a REST nonce only for signed-in visitors, and error responses of the REST API are never cached.

## 1.5.0

### Changed (⚠ behavior change)
- `aucteeno/query-loop` block and `/aucteeno/v1/auctions` + `/aucteeno/v1/items` REST endpoints now **exclude expired listings by default** to reduce database load. Existing block instances that don't carry the new `includeExpired` attribute inherit the new default; REST callers that relied on receiving expired records must now pass `include_expired=1` explicitly.
- Operators with "Past Auctions" / "Auction Results" / archive-style listing pages must toggle **Include expired listings** ON in the block inspector for those pages.

### Added
- New block attribute `includeExpired` (boolean, default `false`) on `aucteeno/query-loop`.
- New REST query parameter `include_expired` on `/aucteeno/v1/auctions` and `/aucteeno/v1/items`.

## 1.4.1

### Changed

- Optimized bidding status count queries — split OR-based queries into per-status queries leveraging composite indexes (`idx_running_*`, `idx_upcoming_*`, `idx_expired_*`).
- Dropped `wp_posts` JOIN for expired counts (settled items) and added `wp_cache` with 60s TTL.
- Converted `Database_Items` and `Database_Auctions` from static to instance methods, registered as Container singletons.

### Added

- `aucteeno_query_auctions()` and `aucteeno_query_items()` global API functions for cross-plugin/theme use via `function_exists()`.

## 1.4.0

### Added

- New "Ending Soon" default sort for query loop — combines running and upcoming auctions/items into one group ordered by bidding end date, with expired items following.
- "By Status & Ending" sort option (`status_ending_soon`) — the previous default behavior, now available as an explicit choice. Groups by bidding status (running, upcoming, expired) with per-status date ordering.
- `query_combined_status_group` helper in `Database_Items` for querying multiple bidding statuses in a single SQL query.
- Sort-aware `Query_Orderer` — reads `aucteeno_sort` query variable to select between 2-group and 3-group UNION ALL patterns, with separate cache keys per sort mode.

## 1.3.0

### Added

- Filter-aware empty state message for the query loop block — when no results are found with active filters (search, location, seller, parent auction), the message now includes those filter details instead of a generic "No auctions/items found."
- `aucteeno_query_loop_no_results` filter hook for extensions to customize the empty state message. Receives both raw filter values (codes, IDs) and pre-resolved display labels.
- `Query_Loop_Empty_Message` container-managed service class for composing the no-results message.

### Fixed

- Stale location variables leaking into the empty state message when the query loop block is in product-IDs mode.

## 1.2.3

### Added

- New `Query_Loop_Location_Filter` helper class exposing the `aucteeno_query_loop_location` filter. Extension plugins can hook the filter to override the resolved country and subdivision before they are used to query the HPS tables. The helper is called from `blocks/query-loop/render.php` inside a `! $has_product_ids` guard. Consumed by the `aucteeno-geo-tagging` extension.

## [1.0.0] - 2025-12-30

### Added
- Initial release
- Custom WooCommerce product types: Auction and Item
- Custom database tables for auctions and items with high-performance indexing
- Service and repository architecture with WPDB and HPO implementations
- REST API endpoints for auctions and items (GET, POST, PUT, DELETE)
- Custom post statuses: schedule and expire
- Custom taxonomies: auction-type, country, and subdivision
- Admin UI for managing auction and item products
- Plugin settings page with general terms and conditions
- Parent-child relationship between items and auctions
- Dynamic price display for items based on auction status
- Database migration system using WordPress dbDelta
- Docker-based development environment
- Testing infrastructure with PHPUnit, BrainMonkey, and Mockery
- Linting with PHPCS (WordPress and VIP standards)

