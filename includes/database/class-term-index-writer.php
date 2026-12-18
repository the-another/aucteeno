<?php
/**
 * Term Index Writer Class
 *
 * Set-based writes to the term index table.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Database;

/**
 * Class Term_Index_Writer
 *
 * Every write the index ever sees goes through `resync_range()`: delete the rows
 * of a run of products, re-insert them from `term_relationships` joined to the
 * HPS row, then add the ancestor rows. Live maintenance resyncs one product and
 * the rebuild resyncs batches of them, so the two cannot drift apart: the index
 * is by construction "what a rebuild would produce" for every product the
 * hooks have visited.
 *
 * A product with no HPS row, or one that is not published (trashed, draft, ...),
 * has no index rows. WordPress re-runs save_post after wp_trash_post, which re-creates
 * the HPS row of a trashed product, so the index decides on post_status itself.
 */
class Term_Index_Writer {

	/**
	 * Ancestor passes per resync. Categories are two levels; the cap only bounds
	 * a malformed parent loop.
	 *
	 * @var int
	 */
	private const MAX_ANCESTOR_PASSES = 5;

	/**
	 * Rows deleted per statement when removing a term's rows.
	 *
	 * @var int
	 */
	private const TERM_DELETE_CHUNK = 5000;

	/**
	 * Column list of the index table, in insert order.
	 *
	 * @var string
	 */
	private const COLUMNS = 'object_id, object_kind, term_id, taxonomy_kind, is_direct, bidding_status, bidding_starts_at, bidding_ends_at, lot_sort_key, user_id, location_country, location_subdivision';

	/**
	 * Get the HPS table and its id column for an object kind.
	 *
	 * @param int $object_kind Database_Term_Index::KIND_* constant.
	 * @return array{0: string, 1: string, 2: string} Table name, id column, lot_sort_key expression.
	 */
	private static function hps_source( int $object_kind ): array {
		if ( Database_Term_Index::KIND_AUCTION === $object_kind ) {
			return array( Database_Auctions::get_table_name(), 'auction_id', '0' );
		}

		return array( Database_Items::get_table_name(), 'item_id', 'h.lot_sort_key' );
	}

	/**
	 * Resolve which kind a product is by looking it up in the HPS tables.
	 *
	 * @param int $object_id Product ID.
	 * @return int Database_Term_Index::KIND_* constant, or 0 when the product has no HPS row.
	 */
	public static function resolve_kind( int $object_id ): int {
		global $wpdb;

		foreach ( array( Database_Term_Index::KIND_ITEM, Database_Term_Index::KIND_AUCTION ) as $kind ) {
			list( $table, $id_column ) = self::hps_source( $kind );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT {$id_column} FROM {$table} WHERE {$id_column} = %d",
					$object_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $found ) {
				return $kind;
			}
		}

		return 0;
	}

	/**
	 * Rewrite one product's rows. A no-op beyond the delete when it has no HPS row.
	 *
	 * @param int $object_id Product ID.
	 * @return void
	 */
	public static function resync_object( int $object_id ): void {
		$kind = self::resolve_kind( $object_id );

		if ( 0 === $kind ) {
			self::delete_object( $object_id );
			return;
		}

		self::resync_range( $kind, $object_id, $object_id );
	}

	/**
	 * Rewrite the rows of every product of a kind whose ID falls in a range.
	 *
	 * @param int $object_kind Database_Term_Index::KIND_* constant.
	 * @param int $from_id     First product ID (inclusive).
	 * @param int $to_id       Last product ID (inclusive).
	 * @return int Rows written, ancestor rows included.
	 */
	public static function resync_range( int $object_kind, int $from_id, int $to_id ): int {
		global $wpdb;

		$index_table                              = Database_Term_Index::get_table_name();
		list( $hps_table, $id_column, $sort_key ) = self::hps_source( $object_kind );
		$columns                                  = self::COLUMNS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		// The ids are unique across kinds, so the kind column is only a guard.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$index_table} WHERE object_id BETWEEN %d AND %d AND object_kind = %d",
				$from_id,
				$to_id,
				$object_kind
			)
		);

		$category_slug = \The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category::TAXONOMY;
		$tag_slug      = \The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag::TAXONOMY;

		$inserted = (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$index_table} ({$columns})
				SELECT h.{$id_column}, %d, tt.term_id,
					CASE tt.taxonomy WHEN %s THEN %d ELSE %d END,
					1, h.bidding_status, h.bidding_starts_at, h.bidding_ends_at, {$sort_key},
					h.user_id, h.location_country, h.location_subdivision
				FROM {$hps_table} h
				INNER JOIN {$wpdb->posts} p ON p.ID = h.{$id_column} AND p.post_status = 'publish'
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = h.{$id_column}
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE h.{$id_column} BETWEEN %d AND %d
					AND tt.taxonomy IN (%s, %s)",
				$object_kind,
				$category_slug,
				Database_Term_Index::TAXONOMY_CATEGORY,
				Database_Term_Index::TAXONOMY_TAG,
				$from_id,
				$to_id,
				$category_slug,
				$tag_slug
			)
		);

		// Ancestor rows, one level per pass, until no new parent turns up.
		for ( $pass = 0; $pass < self::MAX_ANCESTOR_PASSES; $pass++ ) {
			$added = (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$index_table} ({$columns})
					SELECT x.object_id, x.object_kind, tt.parent, x.taxonomy_kind, 0, x.bidding_status,
						x.bidding_starts_at, x.bidding_ends_at, x.lot_sort_key, x.user_id,
						x.location_country, x.location_subdivision
					FROM {$index_table} x
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = x.term_id AND tt.taxonomy = %s
					WHERE x.object_id BETWEEN %d AND %d
						AND x.object_kind = %d
						AND x.taxonomy_kind = %d
						AND tt.parent > 0",
					$category_slug,
					$from_id,
					$to_id,
					$object_kind,
					Database_Term_Index::TAXONOMY_CATEGORY
				)
			);

			$inserted += $added;

			if ( 0 === $added ) {
				break;
			}
		}

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return $inserted;
	}

	/**
	 * Remove every row of a product (trash, delete).
	 *
	 * @param int $object_id Product ID.
	 * @return void
	 */
	public static function delete_object( int $object_id ): void {
		global $wpdb;

		$index_table = Database_Term_Index::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$index_table} WHERE object_id = %d",
				$object_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Remove every row of a term (term deleted), in chunks.
	 *
	 * @param int $term_id Term ID.
	 * @return void
	 */
	public static function delete_term_rows( int $term_id ): void {
		global $wpdb;

		$index_table = Database_Term_Index::get_table_name();

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$index_table} WHERE term_id = %d LIMIT %d",
					$term_id,
					self::TERM_DELETE_CHUNK
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} while ( self::TERM_DELETE_CHUNK === $deleted );
	}

	/**
	 * Mirror a bulk HPS bidding_status change (the status reconciler) into the index.
	 *
	 * @param int        $object_kind Database_Term_Index::KIND_* constant.
	 * @param array<int> $object_ids  Product IDs.
	 * @param int        $new_status  New bidding status.
	 * @return void
	 */
	public static function update_status( int $object_kind, array $object_ids, int $new_status ): void {
		global $wpdb;

		$object_ids = array_values( array_filter( array_map( 'absint', $object_ids ) ) );
		if ( empty( $object_ids ) ) {
			return;
		}

		$index_table  = Database_Term_Index::get_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) );
		$values       = array_merge( array( $new_status, $object_kind ), $object_ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per id.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$index_table} SET bidding_status = %d WHERE object_kind = %d AND object_id IN ({$placeholders})",
				$values
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Remove rows whose product no longer has an HPS row (rebuild clean-up).
	 *
	 * @param int $object_kind Database_Term_Index::KIND_* constant.
	 * @return int Rows removed.
	 */
	public static function delete_orphans( int $object_kind ): int {
		global $wpdb;

		$index_table                   = Database_Term_Index::get_table_name();
		list( $hps_table, $id_column ) = self::hps_source( $object_kind );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE x FROM {$index_table} x
				LEFT JOIN {$hps_table} h ON h.{$id_column} = x.object_id
				WHERE x.object_kind = %d AND h.{$id_column} IS NULL",
				$object_kind
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $deleted;
	}
}
