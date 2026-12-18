<?php
/**
 * Term Index Rebuilder Class
 *
 * Rebuilds the term index from term_relationships and the HPS tables, in batches.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Database\Database_Items;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Writer;
use The_Another\Plugin\Aucteeno\Hook_Manager;

/**
 * Class Term_Index_Rebuilder
 *
 * A rebuild walks the HPS tables by product ID (items, then auctions), rewriting
 * the index rows of one ID window per Action Scheduler run through the same
 * `Term_Index_Writer::resync_range()` that live maintenance uses, then removes
 * rows of products that no longer have an HPS row. Progress is kept in an
 * option, so an interrupted rebuild resumes where it stopped.
 */
class Term_Index_Rebuilder {

	/**
	 * Action Scheduler hook.
	 *
	 * @var string
	 */
	public const ACTION_HOOK = 'aucteeno_term_index_rebuild_batch';

	/**
	 * Option holding the rebuild state.
	 *
	 * @var string
	 */
	public const STATE_OPTION = 'aucteeno_term_index_rebuild_state';

	/**
	 * Action Scheduler group.
	 *
	 * @var string
	 */
	private const ACTION_GROUP = 'aucteeno-term-index';

	/**
	 * Default products per batch.
	 *
	 * @var int
	 */
	public const DEFAULT_BATCH = 500;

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
	 * Register the Action Scheduler callback.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->hook_manager->register_action( self::ACTION_HOOK, array( $this, 'run_batch' ) );
	}

	/**
	 * Get the stored state.
	 *
	 * @return array{phase: string, after_id: int, batch: int, processed: int, rows: int, started_at: int}|null State, or null when no rebuild is stored.
	 */
	public static function get_state(): ?array {
		$state = get_option( self::STATE_OPTION, null );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Start a rebuild, or resume an unfinished one.
	 *
	 * @param int  $batch   Products per batch.
	 * @param bool $restart Discard stored progress and start over.
	 * @return array{phase: string, after_id: int, batch: int, processed: int, rows: int, started_at: int} The state the rebuild runs from.
	 */
	public function start( int $batch = self::DEFAULT_BATCH, bool $restart = false ): array {
		$state = self::get_state();

		if ( $restart || null === $state || 'done' === $state['phase'] ) {
			$state = array(
				'phase'      => 'items',
				'after_id'   => 0,
				'batch'      => max( 1, $batch ),
				'processed'  => 0,
				'rows'       => 0,
				'started_at' => time(),
			);
		} else {
			$state['batch'] = max( 1, $batch );
		}

		update_option( self::STATE_OPTION, $state, false );
		$this->enqueue_next();

		return $state;
	}

	/**
	 * Queue the next batch unless one is already *pending*.
	 *
	 * `as_has_scheduled_action()` also counts the action that is running right now,
	 * so a batch chaining its successor through it would never queue anything. Only
	 * pending actions are looked at here.
	 *
	 * @return void
	 */
	public function enqueue_next(): void {
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::ACTION_HOOK,
				'group'    => self::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);

		if ( empty( $pending ) ) {
			as_enqueue_async_action( self::ACTION_HOOK, array(), self::ACTION_GROUP );
		}
	}

	/**
	 * Action Scheduler callback: run one batch and queue the next.
	 *
	 * @return void
	 */
	public function run_batch(): void {
		$state = $this->process_batch();

		if ( null !== $state && 'done' !== $state['phase'] ) {
			$this->enqueue_next();
		}
	}

	/**
	 * Run one batch against the stored state.
	 *
	 * @return array{phase: string, after_id: int, batch: int, processed: int, rows: int, started_at: int}|null State after the batch, or null when no rebuild is stored.
	 */
	public function process_batch(): ?array {
		global $wpdb;

		$state = self::get_state();
		if ( null === $state || 'done' === $state['phase'] ) {
			return $state;
		}

		if ( 'cleanup' === $state['phase'] ) {
			Term_Index_Writer::delete_orphans( Database_Term_Index::KIND_ITEM );
			Term_Index_Writer::delete_orphans( Database_Term_Index::KIND_AUCTION );
			$state['phase'] = 'done';
			update_option( self::STATE_OPTION, $state, false );

			return $state;
		}

		$is_items = 'items' === $state['phase'];
		$table    = $is_items ? Database_Items::get_table_name() : Database_Auctions::get_table_name();
		$column   = $is_items ? 'item_id' : 'auction_id';
		$kind     = $is_items ? Database_Term_Index::KIND_ITEM : Database_Term_Index::KIND_AUCTION;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$last_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX({$column}) FROM (
					SELECT {$column} FROM {$table} WHERE {$column} > %d ORDER BY {$column} ASC LIMIT %d
				) AS batch_ids",
				$state['after_id'],
				$state['batch']
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $last_id ) {
			// This table is done: move on.
			$state['phase']    = $is_items ? 'auctions' : 'cleanup';
			$state['after_id'] = 0;
		} else {
			$state['rows']      += Term_Index_Writer::resync_range( $kind, $state['after_id'] + 1, $last_id );
			$state['processed'] += 1;
			$state['after_id']   = $last_id;
		}

		update_option( self::STATE_OPTION, $state, false );

		return $state;
	}
}
