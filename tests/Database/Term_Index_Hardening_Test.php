<?php
/**
 * Input hardening tests for Term_Index_Query, the resync scheduler and the migration lock.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Query;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Sync;

/**
 * Class Term_Index_Hardening_Test
 */
class Term_Index_Hardening_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_ResolveFilters_NegativeOrNonNumericTermId_IsNeverFlippedPositive(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( -5 ) ),
				array( 'taxonomy' => 'aucteeno-tag', 'field' => 'term_id', 'terms' => array( 'abc' ), 'operator' => 'NOT IN' ),
			)
		);

		$this->assertTrue( $filters[0]['impossible'], '-5 is unknown, not term 5.' );
		$this->assertSame( array(), $filters[0]['term_ids'] );
		$this->assertCount( 1, $filters, 'A NOT IN of nothing known is dropped.' );
	}

	public function test_ResolveFilters_ArrayTaxonomy_DoesNotRaiseATypeError(): void {
		$filters = Term_Index_Query::resolve_filters( array( array( 'taxonomy' => array( 'aucteeno-category' ), 'terms' => array( 1 ) ) ) );

		$this->assertSame( array(), $filters );
	}

	public function test_ResolveFilters_ArrayFieldOrOperator_DoesNotWarnAndFallsBackToDefaults(): void {
		$filters = Term_Index_Query::resolve_filters(
			array(
				array( 'taxonomy' => 'aucteeno-category', 'field' => array( 'slug' ), 'operator' => array( 'NOT IN' ), 'terms' => array( 7, array( 8 ) ) ),
			)
		);

		$this->assertSame( array( 7 ), $filters[0]['term_ids'], 'field falls back to term_id; the nested term is skipped.' );
		$this->assertSame( 'IN', $filters[0]['operator'] );
	}

	public function test_ScheduleTermResync_SkipsWhenAnIdenticalActionIsPending(): void {
		Functions\when( 'as_get_scheduled_actions' )->justReturn( array( 7 ) );
		Functions\expect( 'as_enqueue_async_action' )->never();
		Term_Index_Sync::schedule_term_resync( 21, 0 );

		$this->addToAssertionCount( 1 );
	}

	public function test_ScheduleTermResync_QueuesWhenNothingIsPending(): void {
		Functions\when( 'as_get_scheduled_actions' )->justReturn( array() );
		Functions\expect( 'as_enqueue_async_action' )->once();

		Term_Index_Sync::schedule_term_resync( 21, 0 );

		$this->addToAssertionCount( 1 );
	}

	public function test_MaybeMigrate_WhenAnotherRequestHoldsTheLock_DoesNotRunDbDelta(): void {
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'aucteeno_db_migrating' === $key ? time() : '0.0.0'
		);
		Functions\when( 'add_option' )->justReturn( false );
		Functions\expect( 'dbDelta' )->never();
		Functions\expect( 'delete_option' )->never();

		Database::maybe_migrate();

		$this->addToAssertionCount( 1 );
	}

	public function test_MaybeMigrate_StaleLock_IsClearedBeforeTakingTheLock(): void {
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'aucteeno_db_migrating' === $key ? time() - 3600 : '0.0.0'
		);
		Functions\expect( 'delete_option' )->once()->with( 'aucteeno_db_migrating' );
		Functions\when( 'add_option' )->justReturn( false );

		Database::maybe_migrate();

		$this->addToAssertionCount( 1 );
	}
}
