<?php
/**
 * Term Index Sync Class
 *
 * Keeps the category/tag term index in step with term assignments and the HPS rows.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Writer;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;

/**
 * Class Term_Index_Sync
 *
 * Index maintenance points:
 *
 * - `set_object_terms` / `deleted_term_relationships`: the product's rows are rewritten.
 * - `aucteeno_hps_row_synced`: an HPS insert/update (status, dates, owner,
 *   location) rewrites the product's rows, which also picks up terms assigned
 *   before the HPS row existed or restored from the trash.
 * - `aucteeno_hps_status_updated`: the reconciler's bulk status change is mirrored.
 * - `aucteeno_hps_row_deleted`: trash and permanent delete drop the rows.
 * - `delete_term`: the term's rows are dropped; the per-product rewrites core
 *   triggers through `deleted_term_relationships` fix the ancestor rows.
 * - `edited_term` with a changed parent: the affected products are rewritten in
 *   Action Scheduler batches.
 */
class Term_Index_Sync {

	/**
	 * Action Scheduler hook for resyncing the products of a re-parented category.
	 *
	 * @var string
	 */
	public const RESYNC_TERM_ACTION = 'aucteeno_term_index_resync_term';

	/**
	 * Products rewritten per Action Scheduler run of a term resync.
	 *
	 * @var int
	 */
	private const RESYNC_BATCH = 500;

	/**
	 * Action Scheduler group.
	 *
	 * @var string
	 */
	private const ACTION_GROUP = 'aucteeno-term-index';

	/**
	 * Parent of terms about to be edited, keyed by term ID.
	 *
	 * @var array<int, int>
	 */
	private static array $parents_before_edit = array();

	/**
	 * Hook manager instance.
	 *
	 * @var Hook_Manager
	 */
	private Hook_Manager $hook_manager;

	/**
	 * Constructor.
	 *
	 * @param Hook_Manager $hook_manager Hook manager instance.
	 */
	public function __construct( Hook_Manager $hook_manager ) {
		$this->hook_manager = $hook_manager;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->hook_manager->register_action( 'set_object_terms', array( $this, 'on_set_object_terms' ), 10, 4 );
		$this->hook_manager->register_action( 'deleted_term_relationships', array( $this, 'on_deleted_term_relationships' ), 10, 3 );
		$this->hook_manager->register_action( 'aucteeno_hps_row_synced', array( $this, 'on_hps_row_synced' ), 10, 2 );
		$this->hook_manager->register_action( 'aucteeno_hps_row_deleted', array( $this, 'on_hps_row_deleted' ), 10, 2 );
		$this->hook_manager->register_action( 'aucteeno_hps_status_updated', array( $this, 'on_hps_status_updated' ), 10, 3 );
		$this->hook_manager->register_action( 'delete_term', array( $this, 'on_delete_term' ), 10, 3 );
		$this->hook_manager->register_action( 'edit_terms', array( $this, 'on_edit_terms' ), 10, 2 );
		$this->hook_manager->register_action( 'edited_term', array( $this, 'on_edited_term' ), 10, 3 );
		$this->hook_manager->register_action( self::RESYNC_TERM_ACTION, array( $this, 'run_term_resync' ), 10, 2 );
	}

	/**
	 * Whether a taxonomy is covered by the index.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	private function is_indexed( string $taxonomy ): bool {
		return array_key_exists( $taxonomy, Database_Term_Index::get_indexed_taxonomies() );
	}

	/**
	 * Rewrite a product's rows after terms were assigned.
	 *
	 * @param int    $object_id Product ID.
	 * @param mixed  $terms     Terms passed to wp_set_object_terms (unused).
	 * @param mixed  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy slug.
	 * @return void
	 */
	public function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		unset( $terms, $tt_ids );

		if ( $this->is_indexed( (string) $taxonomy ) ) {
			Term_Index_Writer::resync_object( (int) $object_id );
		}
	}

	/**
	 * Rewrite a product's rows after terms were unassigned.
	 *
	 * @param int    $object_id Product ID.
	 * @param mixed  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy slug.
	 * @return void
	 */
	public function on_deleted_term_relationships( $object_id, $tt_ids, $taxonomy ): void {
		unset( $tt_ids );

		if ( $this->is_indexed( (string) $taxonomy ) ) {
			Term_Index_Writer::resync_object( (int) $object_id );
		}
	}

	/**
	 * Rewrite a product's rows after its HPS row was inserted or updated.
	 *
	 * @param int $object_kind Database_Term_Index::KIND_* constant (unused: resolved from the HPS row).
	 * @param int $object_id   Product ID.
	 * @return void
	 */
	public function on_hps_row_synced( $object_kind, $object_id ): void {
		unset( $object_kind );

		Term_Index_Writer::resync_object( (int) $object_id );
	}

	/**
	 * Drop a product's rows after its HPS row was removed.
	 *
	 * @param int $object_kind Database_Term_Index::KIND_* constant (unused).
	 * @param int $object_id   Product ID.
	 * @return void
	 */
	public function on_hps_row_deleted( $object_kind, $object_id ): void {
		unset( $object_kind );

		Term_Index_Writer::delete_object( (int) $object_id );
	}

	/**
	 * Mirror a bulk HPS status change.
	 *
	 * @param int        $object_kind Database_Term_Index::KIND_* constant.
	 * @param array<int> $object_ids  Product IDs.
	 * @param int        $new_status  New bidding status.
	 * @return void
	 */
	public function on_hps_status_updated( $object_kind, $object_ids, $new_status ): void {
		Term_Index_Writer::update_status( (int) $object_kind, (array) $object_ids, (int) $new_status );
	}

	/**
	 * Drop a deleted term's rows.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID (unused).
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function on_delete_term( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );

		if ( $this->is_indexed( (string) $taxonomy ) ) {
			Term_Index_Writer::delete_term_rows( (int) $term_id );
		}
	}

	/**
	 * Remember a category's parent before it is edited.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function on_edit_terms( $term_id, $taxonomy ): void {
		if ( Taxonomy_Category::TAXONOMY !== $taxonomy ) {
			return;
		}

		$term = get_term( (int) $term_id, Taxonomy_Category::TAXONOMY );

		self::$parents_before_edit[ (int) $term_id ] = ( $term && ! is_wp_error( $term ) ) ? (int) $term->parent : 0;
	}

	/**
	 * Resync a category's products when it was moved to another parent.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID (unused).
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function on_edited_term( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );

		if ( Taxonomy_Category::TAXONOMY !== $taxonomy || ! isset( self::$parents_before_edit[ (int) $term_id ] ) ) {
			return;
		}

		$before = self::$parents_before_edit[ (int) $term_id ];
		unset( self::$parents_before_edit[ (int) $term_id ] );

		$term = get_term( (int) $term_id, Taxonomy_Category::TAXONOMY );
		if ( ! $term || is_wp_error( $term ) || (int) $term->parent === $before ) {
			return;
		}

		self::schedule_term_resync( (int) $term_id, 0 );
	}

	/**
	 * Queue a resync of everything under a category.
	 *
	 * @param int $term_id        Category term ID.
	 * @param int $after_object_id Resume after this product ID.
	 * @return void
	 */
	public static function schedule_term_resync( int $term_id, int $after_object_id ): void {
		// Pending-only (a running action counts as scheduled), so a reparent loop queues one job per cursor.
		$args    = array( $term_id, $after_object_id );
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::RESYNC_TERM_ACTION,
				'args'     => $args,
				'group'    => self::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);

		if ( ! empty( $pending ) ) {
			return;
		}

		as_enqueue_async_action(
			self::RESYNC_TERM_ACTION,
			array( $term_id, $after_object_id ),
			self::ACTION_GROUP
		);
	}

	/**
	 * Action Scheduler callback: rewrite one batch of a category's products.
	 *
	 * Products come from `term_relationships` (the source of truth), the category
	 * itself and its children, keyset-paged on product ID.
	 *
	 * @param int $term_id         Category term ID.
	 * @param int $after_object_id Resume after this product ID.
	 * @return void
	 */
	public function run_term_resync( $term_id, $after_object_id = 0 ): void {
		global $wpdb;

		$term_id         = (int) $term_id;
		$after_object_id = (int) $after_object_id;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$object_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT tr.object_id
				FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE tt.taxonomy = %s AND ( tt.term_id = %d OR tt.parent = %d ) AND tr.object_id > %d
				ORDER BY tr.object_id ASC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
				Taxonomy_Category::TAXONOMY,
				$term_id,
				$term_id,
				$after_object_id,
				self::RESYNC_BATCH
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( (array) $object_ids as $object_id ) {
			Term_Index_Writer::resync_object( (int) $object_id );
		}

		if ( count( (array) $object_ids ) >= self::RESYNC_BATCH ) {
			self::schedule_term_resync( $term_id, (int) end( $object_ids ) );
		}
	}
}
