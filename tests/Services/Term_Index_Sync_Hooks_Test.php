<?php
/**
 * Unit tests for Term_Index_Sync hook wiring and the HPS hooks that feed it (no database).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Sync;

/**
 * Class Term_Index_Sync_Hooks_Test
 */
class Term_Index_Sync_Hooks_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * A wpdb double that records every SQL string.
	 */
	private function wpdb_spy(): object {
		$wpdb = new class() {
			public string $prefix             = 'wp_';
			public string $term_relationships = 'wp_term_relationships';
			public string $term_taxonomy      = 'wp_term_taxonomy';
			public array $sql                 = array();

			public function prepare( string $query, ...$args ): string {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				return vsprintf( str_replace( array( '%s' ), array( "'%s'" ), $query ), $args );
			}

			public function query( string $sql ) {
				$this->sql[] = $sql;
				return 0;
			}

			public function get_var( string $sql ) {
				$this->sql[] = $sql;
				return null;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	public function test_Init_RegistersEveryMaintenanceHook(): void {
		$hooks = array();
		$mock  = $this->createMock( Hook_Manager::class );
		$mock->method( 'register_action' )->willReturnCallback(
			function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
			}
		);

		( new Term_Index_Sync( $mock ) )->init();

		foreach ( array( 'set_object_terms', 'deleted_term_relationships', 'aucteeno_hps_row_synced', 'aucteeno_hps_row_deleted', 'aucteeno_hps_status_updated', 'delete_term', 'edited_term' ) as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
	}

	public function test_SetObjectTerms_OtherTaxonomy_TouchesNothing(): void {
		$wpdb = $this->wpdb_spy();

		( new Term_Index_Sync( new Hook_Manager() ) )->on_set_object_terms( 5, array(), array(), 'product_cat' );
		( new Term_Index_Sync( new Hook_Manager() ) )->on_deleted_term_relationships( 5, array(), 'product_tag' );
		( new Term_Index_Sync( new Hook_Manager() ) )->on_delete_term( 5, 5, 'product_cat' );

		$this->assertSame( array(), $wpdb->sql, 'WooCommerce taxonomies are never indexed or written.' );
	}

	public function test_DeleteTerm_IndexedTaxonomy_DeletesByTermInChunks(): void {
		$wpdb = $this->wpdb_spy();

		( new Term_Index_Sync( new Hook_Manager() ) )->on_delete_term( 12, 99, 'aucteeno-tag' );

		$this->assertCount( 1, $wpdb->sql );
		$this->assertStringContainsString( 'DELETE FROM wp_aucteeno_term_index WHERE term_id = 12 LIMIT', $wpdb->sql[0] );
	}

	public function test_HpsStatusUpdated_BuildsOneScopedUpdate(): void {
		$wpdb = $this->wpdb_spy();

		( new Term_Index_Sync( new Hook_Manager() ) )->on_hps_status_updated( 2, array( 4, 5 ), 30 );

		$this->assertSame( array( 'UPDATE wp_aucteeno_term_index SET bidding_status = 30 WHERE object_kind = 2 AND object_id IN (4, 5)' ), $wpdb->sql );
	}

	public function test_HpsRowDeleted_DeletesByObject(): void {
		$wpdb = $this->wpdb_spy();

		( new Term_Index_Sync( new Hook_Manager() ) )->on_hps_row_deleted( 2, 77 );

		$this->assertSame( array( 'DELETE FROM wp_aucteeno_term_index WHERE object_id = 77' ), $wpdb->sql );
	}

	public function test_CategoryReparent_SchedulesAResyncJob(): void {
		$sync = new Term_Index_Sync( new Hook_Manager() );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( (object) array( 'parent' => 3 ) );
		$sync->on_edit_terms( 21, 'aucteeno-category' );

		Functions\when( 'get_term' )->justReturn( (object) array( 'parent' => 4 ) );
		Functions\when( 'as_get_scheduled_actions' )->justReturn( array() );
		Functions\expect( 'as_enqueue_async_action' )->once()->with( Term_Index_Sync::RESYNC_TERM_ACTION, array( 21, 0 ), 'aucteeno-term-index' );
		$sync->on_edited_term( 21, 121, 'aucteeno-category' );
		$this->addToAssertionCount( 1 );
	}

	public function test_CategoryEditedWithoutParentChange_SchedulesNothing(): void {
		$sync = new Term_Index_Sync( new Hook_Manager() );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( (object) array( 'parent' => 3 ) );
		$sync->on_edit_terms( 21, 'aucteeno-category' );

		Functions\expect( 'as_enqueue_async_action' )->never();
		$sync->on_edited_term( 21, 121, 'aucteeno-category' );

		$this->addToAssertionCount( 1 );
	}
}
