<?php
/**
 * Rebuild chaining under real Action Scheduler semantics (no database).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Rebuilder;

/**
 * Class Term_Index_Rebuilder_Chain_Test
 */
class Term_Index_Rebuilder_Chain_Test extends TestCase {

	/** @var int Pending actions. */
	private int $pending = 0;

	/** @var bool Whether an action is running right now. */
	private bool $running = false;

	/** @var array<string, mixed> Option store. */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->pending = 0;
		$this->running = false;
		$this->options = array();

		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		// Real semantics: a running action counts as "scheduled".
		Functions\when( 'as_has_scheduled_action' )->alias( fn() => $this->pending > 0 || $this->running );
		Functions\when( 'as_get_scheduled_actions' )->alias(
			function ( $args ) {
				return 'pending' === ( $args['status'] ?? '' ) && $this->pending > 0 ? array( 1 ) : array();
			}
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function () {
				++$this->pending;
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A rebuilder whose batches are scripted: each call moves through the given phases.
	 *
	 * @param array<int, string> $phases Phase after each batch.
	 */
	private function rebuilder( array $phases ): Term_Index_Rebuilder {
		return new class( new Hook_Manager(), $phases ) extends Term_Index_Rebuilder {
			private array $phases;

			public function __construct( Hook_Manager $hook_manager, array $phases ) {
				parent::__construct( $hook_manager );
				$this->phases = $phases;
			}

			public function process_batch(): ?array {
				return array(
					'phase'      => array_shift( $this->phases ),
					'after_id'   => 0,
					'batch'      => 1,
					'processed'  => 1,
					'rows'       => 0,
					'started_at' => 0,
				);
			}
		};
	}

	public function test_RunBatch_QueuesTheNextBatchWhileItselfIsRunning(): void {
		$rebuilder = $this->rebuilder( array( 'items', 'auctions', 'done' ) );

		$rebuilder->start( 5, true );
		$this->assertSame( 1, $this->pending );

		$guard = 0;
		$runs  = 0;
		while ( $this->pending > 0 && ++$guard < 10 ) {
			--$this->pending;
			$this->running = true;
			$rebuilder->run_batch();
			$this->running = false;
			++$runs;
		}

		$this->assertSame( 3, $runs, 'Every batch queued its successor until the rebuild was done.' );
		$this->assertSame( 0, $this->pending );
	}

	public function test_Start_DoesNotQueueASecondActionWhileOneIsPending(): void {
		$rebuilder = $this->rebuilder( array( 'done' ) );

		$rebuilder->start( 5, true );
		$rebuilder->start( 5, false );

		$this->assertSame( 1, $this->pending );
	}
}
