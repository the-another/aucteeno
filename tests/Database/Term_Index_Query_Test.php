<?php
/**
 * Term index query integration tests (real MySQL, opt-in via AUCTEENO_TEST_MYSQL).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use The_Another\Plugin\Aucteeno\Database\Query_Orderer;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Query;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Writer;
use The_Another\Plugin\Aucteeno\Tests\Support\Term_Index_Db_Test_Case;
use WP_Query;

/**
 * Class Term_Index_Query_Test
 */
class Term_Index_Query_Test extends Term_Index_Db_Test_Case {

	protected function setUp(): void {
		parent::setUp();

		$this->addTerm( 10, self::CATEGORY );
		$this->addTerm( 11, self::CATEGORY, 10 );
		$this->addTerm( 20, self::CATEGORY );
		$this->addTerm( 30, self::TAG );

		// Running items: 100 (ends 5000) in 11, 101 (ends 3000) in 10, 102 (ends 4000) in 20; upcoming 103 in 11; tag 30 on 100 and 102.
		$this->addProduct( 2, 100, array( 'bidding_ends_at' => 4000005000 ) );
		$this->addProduct( 2, 101, array( 'bidding_ends_at' => 4000003000 ) );
		$this->addProduct( 2, 102, array( 'bidding_ends_at' => 4000004000 ) );
		$this->addProduct( 2, 103, array( 'bidding_status' => 20, 'bidding_starts_at' => 4000000000, 'bidding_ends_at' => 4000009000 ) );
		$this->addProduct( 1, 50, array( 'bidding_ends_at' => 4000001000 ) );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 101, self::CATEGORY, array( 10 ) );
		$this->setTerms( 102, self::CATEGORY, array( 20 ) );
		$this->setTerms( 103, self::CATEGORY, array( 11 ) );
		$this->setTerms( 50, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30 ) );
		$this->setTerms( 102, self::TAG, array( 30 ) );
	}

	/**
	 * Run the orderer for a product_type plus extra tax_query clauses.
	 *
	 * @param array<int, array<string, mixed>> $clauses Extra clauses.
	 * @return array<int> Ordered post IDs.
	 */
	private function orderedIds( string $product_type, array $clauses, array $vars = array() ): array {
		$query = new WP_Query();
		$query->set( 'post_type', 'product' );
		$query->set( 'posts_per_page', 10 );
		$query->set(
			'tax_query',
			array_merge(
				array(
					array(
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => $product_type,
					),
				),
				$clauses
			)
		);
		foreach ( $vars as $key => $value ) {
			$query->set( $key, $value );
		}

		( new Query_Orderer() )->maybe_apply_custom_ordering( $query );

		$ids = $query->get( 'post__in' );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	public function test_RootCategoryClause_ReturnsRootAndChildrenOrderedByEndsAt(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ) ) ), array( 'aucteeno_sort' => 'status_ending_soon' ) );

		// 101 (root, ends 3000), 100 (child, ends 5000); upcoming 103 follows in its own group; auction 50 is not an item.
		$this->assertSame( array( 101, 100, 103 ), $ids );
	}

	public function test_ChildCategoryClause_ExcludesTheParentsOtherProducts(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 11 ) ) ) );

		$this->assertSame( array( 100, 103 ), $ids );
	}

	public function test_IncludeChildrenFalse_MatchesDirectAssignmentsOnly(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ), 'include_children' => false ) ) );

		$this->assertSame( array( 101 ), $ids );
	}

	public function test_TagClause_FiltersByTag(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::TAG, 'field' => 'term_id', 'terms' => array( 30 ) ) ) );

		$this->assertSame( array( 102, 100 ), $ids );
	}

	public function test_CategoryAndTagClauses_AreCombinedWithAnd(): void {
		$ids = $this->orderedIds(
			'aucteeno-ext-item',
			array(
				array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ) ),
				array( 'taxonomy' => self::TAG, 'field' => 'term_id', 'terms' => array( 30 ) ),
			)
		);

		$this->assertSame( array( 100 ), $ids );
	}

	public function test_NotInClause_ExcludesTheTermsProducts(): void {
		$ids = $this->orderedIds(
			'aucteeno-ext-item',
			array(
				array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10, 20 ) ),
				array( 'taxonomy' => self::TAG, 'field' => 'term_id', 'terms' => array( 30 ), 'operator' => 'NOT IN' ),
			)
		);

		$this->assertSame( array( 101, 103 ), $ids );
	}

	public function test_AuctionQuery_UsesAuctionKindRows(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-auction', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ) ) ) );

		$this->assertSame( array( 50 ), $ids );
	}

	public function test_UnknownTerm_MatchesNothing(): void {
		$ids = $this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 999 ) ) ) );

		$this->assertSame( array( 0 ), $ids );
	}

	public function test_OrRelation_IsLeftToWpQuery(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				'relation' => 'OR',
				array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ) ),
			)
		);

		$this->assertSame( array(), $filters );
	}

	public function test_Explain_CategoryDrivenQuery_ReadsTheTermIndexKeysAndNoTermRelationshipsScan(): void {
		// On a handful of rows MySQL prefers the primary key; seed enough that the optimiser plans for real volume.
		$this->db->raw(
			'SET SESSION cte_max_recursion_depth = 70000;
			CREATE TEMPORARY TABLE seq (n int unsigned PRIMARY KEY);
			INSERT INTO seq WITH RECURSIVE s(n) AS (SELECT 1000 UNION ALL SELECT n + 1 FROM s WHERE n < 60000) SELECT n FROM s;
			INSERT INTO wp_posts (ID, post_title) SELECT n, CONCAT("Bulk ", n) FROM seq;
			INSERT INTO wp_term_relationships SELECT n, 109001 FROM seq;
			INSERT INTO wp_aucteeno_items (item_id, auction_id, user_id, bidding_status, bidding_starts_at, bidding_ends_at, lot_sort_key, location_country)
				SELECT n, 1, n % 20, ELT(1 + n % 3, 10, 20, 30), 1000, 4000000000 + n, n, "US" FROM seq;
			INSERT INTO wp_term_relationships SELECT n, IF(n % 2, 100011, 100020) FROM seq;
			DROP TEMPORARY TABLE seq;'
		);
		Term_Index_Writer::resync_range( 2, 1000, 60000 );
		foreach ( array( 'wp_aucteeno_term_index', 'wp_aucteeno_items', 'wp_term_relationships' ) as $table ) {
			$this->db->query( "ANALYZE TABLE {$table}" );
		}

		foreach ( array( 'ending_soon', 'status_ending_soon' ) as $sort ) {
			$this->db->log = array();
			$this->orderedIds( 'aucteeno-ext-item', array( array( 'taxonomy' => self::CATEGORY, 'field' => 'term_id', 'terms' => array( 10 ) ) ), array( 'aucteeno_sort' => $sort ) );

			$ordered_sql = '';
			foreach ( $this->db->log as $sql ) {
				if ( str_contains( $sql, 'SELECT ordered.item_id' ) ) {
					$ordered_sql = $sql;
				}
			}
			$this->assertNotSame( '', $ordered_sql, 'The ordered-id query ran.' );

			$plan = $this->db->get_results( 'EXPLAIN ' . $ordered_sql );

			$index_keys = array();
			foreach ( $plan as $row ) {
				if ( 'i' === $row['table'] ) {
					// The driving table is aliased `i`: it must be the index, read by an idx_term_* key.
					$index_keys[] = (string) $row['key'];
					$this->assertStringNotContainsString( 'filesort', (string) $row['Extra'], 'The index order serves the ORDER BY ... LIMIT.' );
				}
				if ( 'tr' === $row['table'] ) {
					$this->assertNotContains( $row['type'], array( 'ALL', 'index' ), 'term_relationships is only probed by key (the product_type join).' );
				}
			}

			$this->assertNotEmpty( $index_keys );
			foreach ( $index_keys as $key ) {
				$this->assertStringStartsWith( 'idx_term_', $key );
			}
		}
	}
}
