<?php
/**
 * Term index maintenance tests (real MySQL, opt-in via AUCTEENO_TEST_MYSQL).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Writer;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Term_Count_Provider;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Rebuilder;
use The_Another\Plugin\Aucteeno\Tests\Support\Term_Index_Db_Test_Case;
use Brain\Monkey\Functions;

/**
 * Class Term_Index_Maintenance_Test
 */
class Term_Index_Maintenance_Test extends Term_Index_Db_Test_Case {

	protected function setUp(): void {
		parent::setUp();

		// Root category 10 with children 11 and 12; second root 20 with child 21; tags 30 and 31.
		$this->addTerm( 10, self::CATEGORY );
		$this->addTerm( 11, self::CATEGORY, 10 );
		$this->addTerm( 12, self::CATEGORY, 10 );
		$this->addTerm( 20, self::CATEGORY );
		$this->addTerm( 21, self::CATEGORY, 20 );
		$this->addTerm( 30, self::TAG );
		$this->addTerm( 31, self::TAG );
	}

	public function test_Assign_ChildCategory_WritesDirectRowAndAncestorRow(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
	}

	public function test_Assign_RootCategoryQuery_CoversChildrenThroughAncestorRows(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->addProduct( 2, 102 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 101, self::CATEGORY, array( 12 ) );
		$this->setTerms( 102, self::CATEGORY, array( 21 ) );

		$ids = $this->db->get_col( 'SELECT object_id FROM wp_aucteeno_term_index WHERE term_id = 10 AND object_kind = 2 ORDER BY object_id' );

		$this->assertSame( array( '100', '101' ), $ids );
	}

	public function test_Assign_ProductInChildAndRoot_KeepsRootAsDirect(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 10, 11 ) );

		$this->assertSame( array( '10:1', '11:1' ), $this->rowsOf( 100 ) );
	}

	public function test_Assign_TagsAndCategories_AreIndexedIndependentlyPerTaxonomy(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30, 31 ) );

		$this->assertSame( array( '10:0', '11:1', '30:1', '31:1' ), $this->rowsOf( 100 ) );
		$kinds = $this->db->get_col( 'SELECT DISTINCT taxonomy_kind FROM wp_aucteeno_term_index WHERE term_id IN (30, 31)' );
		$this->assertSame( array( '2' ), $kinds );
	}

	public function test_Assign_AuctionAndItem_AreIndexedWithTheirKind(): void {
		$this->addProduct( 1, 50 );
		$this->addProduct( 2, 100 );
		$this->setTerms( 50, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );

		$kinds = $this->db->get_results( 'SELECT object_id, object_kind FROM wp_aucteeno_term_index WHERE term_id = 11 ORDER BY object_id' );
		$this->assertSame( array( '50', '1' ), array_values( $kinds[0] ) );
		$this->assertSame( array( '100', '2' ), array_values( $kinds[1] ) );
	}

	public function test_Reassign_ToAnotherChild_MovesRowsAndKeepsSingleRootRow(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::CATEGORY, array( 12 ) );

		$this->assertSame( array( '10:0', '12:1' ), $this->rowsOf( 100 ) );
	}

	public function test_Reassign_ToAnotherRoot_DropsOldAncestor(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::CATEGORY, array( 21 ) );

		$this->assertSame( array( '20:0', '21:1' ), $this->rowsOf( 100 ) );
	}

	public function test_Unassign_AllTerms_RemovesRows(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30 ) );

		$this->setTerms( 100, self::CATEGORY, array() );
		$this->assertSame( array( '30:1' ), $this->rowsOf( 100 ) );

		$this->db->query( 'DELETE FROM wp_term_relationships WHERE object_id = 100 AND term_taxonomy_id = 100030' );
		$this->sync->on_deleted_term_relationships( 100, array( 100030 ), self::TAG );
		$this->assertSame( array(), $this->rowsOf( 100 ) );
	}

	public function test_OtherTaxonomy_IsIgnored(): void {
		$this->addTerm( 40, 'aucteeno-location' );
		$this->addProduct( 2, 100 );
		$this->db->query( 'INSERT INTO wp_term_relationships VALUES (100, 100040)' );
		$this->sync->on_set_object_terms( 100, array( 40 ), array(), 'aucteeno-location' );

		$this->assertSame( array(), $this->rowsOf( 100 ) );
	}

	public function test_TermsAssignedBeforeHpsRow_AreIndexedWhenTheHpsRowArrives(): void {
		$this->addProduct( 2, 100, array(), false );
		$this->db->query( 'DELETE FROM wp_aucteeno_items WHERE item_id = 100' );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->assertSame( array(), $this->rowsOf( 100 ), 'No HPS row yet, so no index rows.' );

		$this->db->query( 'INSERT INTO wp_aucteeno_items (item_id, auction_id, user_id, bidding_status) VALUES (100, 1, 7, 10)' );
		$this->sync->on_hps_row_synced( 2, 100 );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
	}

	public function test_HpsRowChange_UpdatesDenormalizedColumnsOnEveryRow(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30 ) );

		$this->db->query( 'UPDATE wp_aucteeno_items SET bidding_status = 20, bidding_starts_at = 5000, bidding_ends_at = 6000, user_id = 9, location_country = "CA", location_subdivision = "CA:ON" WHERE item_id = 100' );
		$this->sync->on_hps_row_synced( 2, 100 );

		$rows = $this->db->get_results( 'SELECT bidding_status, bidding_starts_at, bidding_ends_at, user_id, location_country, location_subdivision FROM wp_aucteeno_term_index WHERE object_id = 100' );
		$this->assertCount( 3, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame(
				array(
					'bidding_status'       => '20',
					'bidding_starts_at'    => '5000',
					'bidding_ends_at'      => '6000',
					'user_id'              => '9',
					'location_country'     => 'CA',
					'location_subdivision' => 'CA:ON',
				),
				$row
			);
		}
	}

	public function test_ReconcilerStatusBatch_UpdatesOnlyTheNamedProductsOfThatKind(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->addProduct( 1, 50 );
		foreach ( array( 100, 101, 50 ) as $id ) {
			$this->setTerms( $id, self::CATEGORY, array( 11 ) );
		}

		$this->sync->on_hps_status_updated( 2, array( 100 ), 30 );

		$statuses = $this->db->get_results( 'SELECT object_id, bidding_status FROM wp_aucteeno_term_index WHERE term_id = 11 ORDER BY object_id' );
		$this->assertSame( array( '50' => '10', '100' => '30', '101' => '10' ), array_column( $statuses, 'bidding_status', 'object_id' ) );
		$ancestor = $this->db->get_var( 'SELECT bidding_status FROM wp_aucteeno_term_index WHERE term_id = 10 AND object_id = 100' );
		$this->assertSame( '30', $ancestor, 'Ancestor rows follow the status change too.' );
	}

	public function test_TrashOrDelete_RemovesAllRowsOfTheProduct(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30 ) );
		$this->setTerms( 101, self::CATEGORY, array( 11 ) );

		$this->sync->on_hps_row_deleted( 2, 100 );

		$this->assertSame( array(), $this->rowsOf( 100 ) );
		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 101 ) );
	}

	public function test_Trash_FollowingRealHookOrder_LeavesNoRowsEvenThoughSaveRecreatesTheHpsRow(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 100, self::TAG, array( 30 ) );

		// wp_trash_post: HPS_Sync_Handler::delete_on_trash fires first (HPS + index rows removed) ...
		$this->db->query( 'DELETE FROM wp_aucteeno_items WHERE item_id = 100' );
		$this->sync->on_hps_row_deleted( 2, 100 );
		$this->assertSame( array(), $this->rowsOf( 100 ) );

		// ... then WordPress sets post_status = trash through wp_update_post, and save_post
		// makes sync_on_save re-create the HPS row of the trashed product.
		$this->db->query( 'UPDATE wp_posts SET post_status = "trash" WHERE ID = 100' );
		$this->db->query( 'INSERT INTO wp_aucteeno_items (item_id, auction_id, user_id, bidding_status) VALUES (100, 1, 7, 10)' );
		$this->sync->on_hps_row_synced( 2, 100 );

		$this->assertSame( array(), $this->rowsOf( 100 ), 'A trashed product never holds index rows.' );

		// Terms touched while it sits in the trash do not bring them back either.
		$this->setTerms( 100, self::CATEGORY, array( 12 ) );
		$this->assertSame( array(), $this->rowsOf( 100 ) );
	}

	public function test_PostStatus_OnlyPublishedProductsAreIndexedAndPublishingRestoresRows(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->db->query( 'UPDATE wp_posts SET post_status = "draft" WHERE ID = 101' );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 101, self::CATEGORY, array( 11 ) );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
		$this->assertSame( array(), $this->rowsOf( 101 ), 'A draft is not indexed.' );

		$this->db->query( 'UPDATE wp_posts SET post_status = "publish" WHERE ID = 101' );
		$this->sync->on_hps_row_synced( 2, 101 );
		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 101 ) );
	}

	public function test_Rebuild_SkipsUnpublishedProducts(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 101, self::CATEGORY, array( 11 ) );
		$this->db->query( 'UPDATE wp_posts SET post_status = "trash" WHERE ID = 101' );

		$rebuilder = new Term_Index_Rebuilder( new Hook_Manager() );
		$rebuilder->start( 10, true );
		do {
			$state = $rebuilder->process_batch();
		} while ( 'done' !== $state['phase'] );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
		$this->assertSame( array(), $this->rowsOf( 101 ) );
	}

	public function test_Untrash_RestoresRowsFromTermRelationships(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->sync->on_hps_row_deleted( 2, 100 );

		$this->sync->on_hps_row_synced( 2, 100 );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
	}

	public function test_TermDelete_RemovesTheTermsRowsAndFixesAncestorsOnReassignment(): void {
		$this->addProduct( 2, 100 );
		$this->addProduct( 2, 101 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );
		$this->setTerms( 101, self::CATEGORY, array( 11, 12 ) );

		// Core's wp_delete_term removes the relationship per object (firing the hook), then fires delete_term.
		$this->db->query( 'DELETE FROM wp_term_relationships WHERE term_taxonomy_id = 100011' );
		foreach ( array( 100, 101 ) as $object_id ) {
			$this->sync->on_deleted_term_relationships( $object_id, array( 100011 ), self::CATEGORY );
		}
		$this->db->query( 'DELETE FROM wp_term_taxonomy WHERE term_id = 11' );
		$this->sync->on_delete_term( 11, 100011, self::CATEGORY );

		$this->assertSame( array(), $this->rowsOf( 100 ), 'Product 100 had only the deleted child; its root row goes too.' );
		$this->assertSame( array( '10:0', '12:1' ), $this->rowsOf( 101 ) );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_aucteeno_term_index WHERE term_id = 11' ) );
	}

	public function test_TermDelete_SafetyNet_RemovesRowsEvenWithoutPerObjectHooks(): void {
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::TAG, array( 30 ) );

		$this->sync->on_delete_term( 30, 100030, self::TAG );

		$this->assertSame( array(), $this->rowsOf( 100 ) );
	}

	public function test_Counts_RunningUpcomingAndPerCountry_ComeFromTheIndex(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$this->addProduct( 2, 100, array( 'bidding_status' => 10, 'location_country' => 'US' ) );
		$this->addProduct( 2, 101, array( 'bidding_status' => 10, 'location_country' => 'CA' ) );
		$this->addProduct( 2, 102, array( 'bidding_status' => 20, 'bidding_starts_at' => 4000000000, 'bidding_ends_at' => 4000001000, 'location_country' => 'US' ) );
		$this->addProduct( 2, 103, array( 'bidding_status' => 30, 'bidding_ends_at' => 1500 ) );
		$this->addProduct( 2, 104, array( 'bidding_status' => 10, 'bidding_starts_at' => 1, 'bidding_ends_at' => 5 ) );
		foreach ( array( 100, 101, 102, 103, 104 ) as $id ) {
			$this->setTerms( $id, self::CATEGORY, array( 11 ) );
		}

		Functions\when( 'get_term' )->justReturn( (object) array( 'term_id' => 10 ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		$provider = new Term_Count_Provider();

		$this->assertSame( array( 'running' => 2, 'upcoming' => 1 ), $provider->get_counts( 10, Database_Term_Index::KIND_ITEM ), 'The root counts its child.' );
		$this->assertSame( array( 'running' => 2, 'upcoming' => 1 ), $provider->get_counts( 11, Database_Term_Index::KIND_ITEM ) );
		$this->assertSame( array( 'running' => 0, 'upcoming' => 0 ), $provider->get_counts( 12, Database_Term_Index::KIND_ITEM ) );
		// Per-country counts are status-based (10 and 20), like the location counts.
		$this->assertSame( array( 'CA' => 1, 'US' => 3 ), $provider->get_counts_by_country( 10, Database_Term_Index::KIND_ITEM ) );
	}

	public function test_Rebuild_ProducesExactlyTheRowsLiveMaintenanceProduced(): void {
		// A mixed dataset maintained live.
		for ( $id = 100; $id < 160; $id++ ) {
			$kind = 0 === $id % 5 ? 1 : 2;
			$this->addProduct(
				$kind,
				$id,
				array(
					'bidding_status'   => array( 10, 20, 30 )[ $id % 3 ],
					'location_country' => array( 'US', 'CA', 'GB' )[ $id % 3 ],
					'user_id'          => $id % 4,
				)
			);
			$this->setTerms( $id, self::CATEGORY, 0 === $id % 2 ? array( 11 ) : array( 12, 21 ) );
			if ( 0 === $id % 3 ) {
				$this->setTerms( $id, self::TAG, array( 30, 31 ) );
			}
		}
		// Some churn: a reassignment, an unassignment, a delete.
		$this->setTerms( 101, self::CATEGORY, array( 21 ) );
		$this->setTerms( 103, self::TAG, array() );
		$this->sync->on_hps_row_deleted( 2, 107 );
		$this->db->query( 'DELETE FROM wp_aucteeno_items WHERE item_id = 107' );

		$live = $this->snapshot();
		$this->assertNotEmpty( $live );

		// Wipe the index and plant a stale row for a product that no longer exists.
		$this->db->query( 'TRUNCATE TABLE wp_aucteeno_term_index' );
		$this->db->query( 'INSERT INTO wp_aucteeno_term_index (object_id, object_kind, term_id, taxonomy_kind) VALUES (999, 2, 11, 1)' );

		$rebuilder = new Term_Index_Rebuilder( new Hook_Manager() );
		$rebuilder->start( 7, true );
		$guard = 0;
		do {
			$state = $rebuilder->process_batch();
		} while ( 'done' !== $state['phase'] && ++$guard < 100 );

		$this->assertSame( 'done', $state['phase'] );
		$this->assertSame( $live, $this->snapshot() );
	}

	public function test_Rebuild_IsResumableFromTheStoredCursor(): void {
		for ( $id = 100; $id < 120; $id++ ) {
			$this->addProduct( 2, $id );
			$this->setTerms( $id, self::CATEGORY, array( 11 ) );
		}
		$live = $this->snapshot();
		$this->db->query( 'TRUNCATE TABLE wp_aucteeno_term_index' );

		$rebuilder = new Term_Index_Rebuilder( new Hook_Manager() );
		$rebuilder->start( 5, true );
		$rebuilder->process_batch();
		$rebuilder->process_batch();
		$cursor = Term_Index_Rebuilder::get_state()['after_id'];
		$this->assertSame( 109, $cursor );

		// A fresh rebuilder (a new request) picks the stored state up without restarting.
		$resumed = new Term_Index_Rebuilder( new Hook_Manager() );
		$state   = $resumed->start( 5, false );
		$this->assertSame( 109, $state['after_id'] );
		do {
			$state = $resumed->process_batch();
		} while ( 'done' !== $state['phase'] );

		$this->assertSame( $live, $this->snapshot() );
	}

	public function test_ResyncRange_WithMoreThanFiveAncestorLevels_StopsAtTheCap(): void {
		// A malformed parent loop (10 <-> 11) must not spin forever.
		$this->db->query( 'UPDATE wp_term_taxonomy SET parent = 11 WHERE term_id = 10' );
		$this->addProduct( 2, 100 );
		$this->setTerms( 100, self::CATEGORY, array( 11 ) );

		$this->assertSame( array( '10:0', '11:1' ), $this->rowsOf( 100 ) );
	}

	public function test_Schema_PrimaryKeyRejectsDuplicateRows(): void {
		$this->expectException( \RuntimeException::class );
		$this->db->query( 'INSERT INTO wp_aucteeno_term_index (object_id, object_kind, term_id, taxonomy_kind) VALUES (1, 2, 11, 1)' );
		$this->db->query( 'INSERT INTO wp_aucteeno_term_index (object_id, object_kind, term_id, taxonomy_kind) VALUES (1, 2, 11, 1)' );
	}
}
