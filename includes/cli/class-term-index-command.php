<?php
/**
 * Term Index WP-CLI Command
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\CLI;

use The_Another\Plugin\Aucteeno\Services\Term_Index_Rebuilder;
use WP_CLI;

/**
 * Manage the category/tag term index.
 */
class Term_Index_Command {

	/**
	 * Rebuild the term index from term_relationships and the HPS tables.
	 *
	 * Runs in batches through Action Scheduler and resumes an interrupted
	 * rebuild unless --restart is given.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<n>]
	 * : Products per batch.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--restart]
	 * : Discard stored progress and start over.
	 *
	 * [--now]
	 * : Run every batch in this process instead of queueing them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aucteeno term-index rebuild --batch=500
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function rebuild( $args, $assoc_args ): void {
		unset( $args );

		$batch   = max( 1, (int) ( $assoc_args['batch'] ?? Term_Index_Rebuilder::DEFAULT_BATCH ) );
		$restart = isset( $assoc_args['restart'] );

		$rebuilder = \The_Another\Plugin\Aucteeno\Container::get_instance()->get( 'term_index_rebuilder' );
		$state     = $rebuilder->start( $batch, $restart );

		if ( ! isset( $assoc_args['now'] ) ) {
			WP_CLI::success(
				sprintf(
					'Term index rebuild queued (phase: %s, after id: %d, batch: %d). Follow it with `wp aucteeno term-index status`.',
					$state['phase'],
					$state['after_id'],
					$state['batch']
				)
			);
			return;
		}

		do {
			$state = $rebuilder->process_batch();
			if ( null !== $state ) {
				WP_CLI::log( sprintf( 'phase=%s after_id=%d rows=%d', $state['phase'], $state['after_id'], $state['rows'] ) );
			}
		} while ( null !== $state && 'done' !== $state['phase'] );

		WP_CLI::success( 'Term index rebuilt.' );
	}

	/**
	 * Show the state of the last rebuild.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args, $assoc_args );

		$state = Term_Index_Rebuilder::get_state();

		if ( null === $state ) {
			WP_CLI::log( 'No rebuild has been run.' );
			return;
		}

		WP_CLI::log(
			sprintf(
				'phase=%s after_id=%d batches=%d rows=%d batch_size=%d started=%s',
				$state['phase'],
				$state['after_id'],
				$state['processed'],
				$state['rows'],
				$state['batch'],
				gmdate( 'Y-m-d H:i:s', $state['started_at'] )
			)
		);
	}
}
