<?php
/**
 * Term Index Database Table Class
 *
 * Manages the denormalized category/tag index table.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Database;

use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag;

/**
 * Class Database_Term_Index
 *
 * One row per (term, product): an auction or item, a category or tag. A product
 * in a child category also carries a row for each ancestor (`is_direct = 0`),
 * so "everything under a root category" is a single index range. The status,
 * date, owner and location columns are copied from the HPS row so a filtered,
 * ordered listing never needs to join back to `term_relationships` or `posts`.
 *
 * The table is derived data: `wp aucteeno term-index rebuild` recreates it from
 * `term_relationships` and the HPS tables.
 */
class Database_Term_Index {

	/**
	 * Table name (without prefix).
	 *
	 * @var string
	 */
	private const TABLE_NAME = 'aucteeno_term_index';

	/**
	 * Object kind: auction.
	 *
	 * @var int
	 */
	public const KIND_AUCTION = 1;

	/**
	 * Object kind: item (lot).
	 *
	 * @var int
	 */
	public const KIND_ITEM = 2;

	/**
	 * Taxonomy kind: category.
	 *
	 * @var int
	 */
	public const TAXONOMY_CATEGORY = 1;

	/**
	 * Taxonomy kind: tag.
	 *
	 * @var int
	 */
	public const TAXONOMY_TAG = 2;

	/**
	 * Get full table name with prefix.
	 *
	 * @return string Table name with prefix.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * The taxonomies the index covers, keyed by taxonomy slug.
	 *
	 * @return array<string, int> Taxonomy slug => taxonomy kind.
	 */
	public static function get_indexed_taxonomies(): array {
		return array(
			Taxonomy_Category::TAXONOMY => self::TAXONOMY_CATEGORY,
			Taxonomy_Tag::TAXONOMY      => self::TAXONOMY_TAG,
		);
	}

	/**
	 * Get table schema for dbDelta.
	 *
	 * The primary key leads with the term, so a term's rows are contiguous.
	 * The `idx_term_*` keys mirror the HPS `idx_running_*` / `idx_upcoming_*`
	 * keys behind a (term_id, object_kind) prefix, `lot_sort_key` included, so
	 * the Query_Orderer's ordering can be read straight off them: `running` and
	 * `upcoming` serve the per-status groups, `active` the default "ending soon"
	 * ordering that spans both statuses (status is the last column, so it is an
	 * index condition rather than a leading equality). `running`, `upcoming` and
	 * `location` are covering for the live counts. `idx_object` serves the per-product
	 * delete-and-rewrite and the trash/delete cleanup.
	 *
	 * @return string CREATE TABLE SQL statement.
	 */
	public static function get_schema(): string {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
		object_id bigint(20) UNSIGNED NOT NULL,
		object_kind tinyint(3) UNSIGNED NOT NULL,
		term_id bigint(20) UNSIGNED NOT NULL,
		taxonomy_kind tinyint(3) UNSIGNED NOT NULL,
		is_direct tinyint(1) UNSIGNED NOT NULL DEFAULT 1,
		bidding_status tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
		bidding_starts_at int(10) UNSIGNED NOT NULL DEFAULT 0,
		bidding_ends_at int(10) UNSIGNED NOT NULL DEFAULT 0,
		lot_sort_key bigint(20) UNSIGNED NOT NULL DEFAULT 0,
		user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
		location_country varchar(2) NOT NULL DEFAULT '',
		location_subdivision varchar(50) NOT NULL DEFAULT '',
		PRIMARY KEY  (term_id, object_kind, object_id),
		KEY idx_object (object_id, taxonomy_kind),
		KEY idx_term_running (term_id, object_kind, bidding_status, bidding_ends_at, lot_sort_key, object_id),
		KEY idx_term_upcoming (term_id, object_kind, bidding_status, bidding_starts_at, lot_sort_key, object_id),
		KEY idx_term_active (term_id, object_kind, bidding_ends_at, lot_sort_key, object_id, bidding_status),
		KEY idx_term_location (term_id, object_kind, location_country, location_subdivision, bidding_status)
	) {$charset_collate};";

		return $sql;
	}

	/**
	 * Create or update the table using dbDelta.
	 *
	 * @return void
	 */
	public static function create_table(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( self::get_schema() );
	}

	/**
	 * Drop the table. Used by the uninstaller; the data is derived and rebuildable.
	 *
	 * @return void
	 */
	public static function drop_table(): void {
		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
	}
}
