<?php
/**
 * Unit tests for Term_Index_Query (no database).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Query;

/**
 * Class Term_Index_Query_Resolver_Test
 */
class Term_Index_Query_Resolver_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$GLOBALS['wpdb']         = new \stdClass();
		$GLOBALS['wpdb']->prefix = 'wp_';
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_ResolveFilters_IgnoresOtherTaxonomies(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => 'aucteeno-ext-item' ),
				array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array( 5 ) ),
			)
		);

		$this->assertSame( array(), $filters );
	}

	public function test_ResolveFilters_ResolvesSlugsThroughGetTermBy(): void {
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\expect( 'get_term_by' )->once()->with( 'slug', 'tractors', 'aucteeno-category' )->andReturn( (object) array( 'term_id' => 42 ) );

		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => 'aucteeno-category', 'field' => 'slug', 'terms' => 'tractors' ) ) );

		$this->assertSame( array( 42 ), $filters[0]['term_ids'] );
		$this->assertTrue( $filters[0]['include_children'] );
	}

	public function test_ResolveFilters_UnknownSlug_IsAnImpossibleClause(): void {
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_term_by' )->justReturn( false );

		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => 'aucteeno-tag', 'field' => 'slug', 'terms' => 'nope' ) ) );

		$this->assertTrue( $filters[0]['impossible'] );
		$plan = Term_Index_Query::build_plan( $filters, 2, 'i', 'item_id', true );
		$this->assertSame( array( '1 = 0' ), $plan['conditions'] );
		$this->assertFalse( $plan['driven'] );
	}

	public function test_ResolveFilters_OrRelation_IsLeftToWpQuery(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				'relation' => 'OR',
				array( 'taxonomy' => 'aucteeno-tag', 'field' => 'term_id', 'terms' => array( 1 ) ),
			)
		);

		$this->assertSame( array(), $filters );
	}

	public function test_BuildPlan_SingleInTerm_DrivesFromTheIndex(): void {
		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( 7 ) ) ) );

		$plan = Term_Index_Query::build_plan( $filters, Database_Term_Index::KIND_ITEM, 'i', 'item_id', true );

		$this->assertTrue( $plan['driven'] );
		$this->assertSame( 'object_id', $plan['id_column'] );
		$this->assertSame( array( 'i.term_id = 7 AND i.object_kind = 2' ), $plan['conditions'] );
	}

	public function test_BuildPlan_DriverNotAllowed_FallsBackToExistsProbe(): void {
		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( 7 ) ) ) );

		$plan = Term_Index_Query::build_plan( $filters, Database_Term_Index::KIND_ITEM, 'i', 'item_id', false );

		$this->assertFalse( $plan['driven'] );
		$this->assertSame( 'item_id', $plan['id_column'] );
		$this->assertSame(
			array( 'EXISTS (SELECT 1 FROM wp_aucteeno_term_index tx WHERE tx.term_id IN (7) AND tx.object_kind = 2 AND tx.object_id = i.item_id)' ),
			$plan['conditions']
		);
	}

	public function test_BuildPlan_MultipleTermsAndNotIn_UseProbesAndOnlyOneDriver(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( 7, 8 ) ),
				array( 'taxonomy' => 'aucteeno-tag', 'field' => 'term_id', 'terms' => array( 3 ) ),
				array( 'taxonomy' => 'aucteeno-tag', 'field' => 'term_id', 'terms' => array( 4 ), 'operator' => 'NOT IN' ),
			)
		);

		$plan = Term_Index_Query::build_plan( $filters, Database_Term_Index::KIND_AUCTION, 'a', 'auction_id', true );

		$this->assertTrue( $plan['driven'], 'The single-term tag clause drives.' );
		$this->assertSame( 'EXISTS (SELECT 1 FROM wp_aucteeno_term_index tx WHERE tx.term_id IN (7, 8) AND tx.object_kind = 1 AND tx.object_id = a.object_id)', $plan['conditions'][0] );
		$this->assertSame( 'a.term_id = 3 AND a.object_kind = 1', $plan['conditions'][1] );
		$this->assertStringStartsWith( 'NOT EXISTS (', $plan['conditions'][2] );
	}

	public function test_BuildPlan_IncludeChildrenFalse_AddsDirectOnlyPredicate(): void {
		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( 7 ), 'include_children' => false ) ) );

		$plan = Term_Index_Query::build_plan( $filters, 2, 'i', 'item_id', true );

		$this->assertSame( array( 'i.term_id = 7 AND i.object_kind = 2 AND i.is_direct = 1' ), $plan['conditions'] );
	}
}
