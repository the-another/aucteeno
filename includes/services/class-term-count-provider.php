<?php
/**
 * Term Count Provider Class
 *
 * Provides cached live counts of auctions and items per category or tag.
 *
 * @package Aucteeno
 * @since TBD
 */

declare(strict_types=1);

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;

/**
 * Class Term_Count_Provider
 *
 * Counts come from `aucteeno_term_index` (covering reads on `idx_term_running`,
 * `idx_term_upcoming` and `idx_term_location`), cached on a TTL the same way
 * Location_Count_Provider caches location counts. A root category's count
 * includes its children, because the index carries ancestor rows.
 * `term_taxonomy.count` stays core's total and is not touched.
 */
class Term_Count_Provider {

	/**
	 * Transient key prefix.
	 *
	 * @var string
	 */
	private const TRANSIENT_PREFIX = 'aucteeno_term_count_';

	/**
	 * Get the running and upcoming counts of a term.
	 *
	 * Running: status 10 and not yet ended. Upcoming: status 20 and not yet started.
	 *
	 * @param int $term_id       Category or tag term ID.
	 * @param int $object_kind   Database_Term_Index::KIND_AUCTION or KIND_ITEM.
	 * @param int $cache_minutes Cache duration in minutes. 0 = bypass cache.
	 * @return array{running: int, upcoming: int} Counts.
	 */
	public function get_counts( int $term_id, int $object_kind, int $cache_minutes = 5 ): array {
		if ( $term_id <= 0 ) {
			return array(
				'running'  => 0,
				'upcoming' => 0,
			);
		}

		$transient_key = self::TRANSIENT_PREFIX . 'status_' . $term_id . '_' . $object_kind;

		if ( $cache_minutes > 0 ) {
			$cached = get_transient( $transient_key );
			if ( is_array( $cached ) ) {
				return array(
					'running'  => (int) ( $cached['running'] ?? 0 ),
					'upcoming' => (int) ( $cached['upcoming'] ?? 0 ),
				);
			}
		}

		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) ) {
			// Unknown term: answer zero and never cache it (a URL could otherwise fill the cache).
			return array(
				'running'  => 0,
				'upcoming' => 0,
			);
		}

		global $wpdb;
		$index_table = Database_Term_Index::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$running = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$index_table}
				WHERE term_id = %d AND object_kind = %d AND bidding_status = 10 AND bidding_ends_at > UNIX_TIMESTAMP()",
				$term_id,
				$object_kind
			)
		);

		$upcoming = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$index_table}
				WHERE term_id = %d AND object_kind = %d AND bidding_status = 20 AND bidding_starts_at > UNIX_TIMESTAMP()",
				$term_id,
				$object_kind
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array(
			'running'  => $running,
			'upcoming' => $upcoming,
		);

		if ( $cache_minutes > 0 ) {
			set_transient( $transient_key, $counts, $cache_minutes * MINUTE_IN_SECONDS );
		}

		return $counts;
	}

	/**
	 * Get the running-plus-upcoming count of a term per location country.
	 *
	 * @param int $term_id       Category or tag term ID.
	 * @param int $object_kind   Database_Term_Index::KIND_AUCTION or KIND_ITEM.
	 * @param int $cache_minutes Cache duration in minutes. 0 = bypass cache.
	 * @return array<string, int> Country code => count, ordered by country.
	 */
	public function get_counts_by_country( int $term_id, int $object_kind, int $cache_minutes = 5 ): array {
		if ( $term_id <= 0 ) {
			return array();
		}

		$transient_key = self::TRANSIENT_PREFIX . 'country_' . $term_id . '_' . $object_kind;

		if ( $cache_minutes > 0 ) {
			$cached = get_transient( $transient_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) ) {
			// Unknown term: answer zero and never cache it (a URL could otherwise fill the cache).
			return array();
		}

		global $wpdb;
		$index_table = Database_Term_Index::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT location_country, COUNT(*) AS term_count FROM {$index_table}
				WHERE term_id = %d AND object_kind = %d AND bidding_status IN (10, 20) AND location_country != ''
				GROUP BY location_country
				ORDER BY location_country ASC",
				$term_id,
				$object_kind
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['location_country'] ] = (int) $row['term_count'];
		}

		if ( $cache_minutes > 0 ) {
			set_transient( $transient_key, $counts, $cache_minutes * MINUTE_IN_SECONDS );
		}

		return $counts;
	}
}
