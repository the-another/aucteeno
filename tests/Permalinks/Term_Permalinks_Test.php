<?php
/**
 * Tests for the Term_Permalinks class.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Permalinks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Permalinks\Term_Permalinks;

/**
 * Class Term_Permalinks_Test
 */
class Term_Permalinks_Test extends TestCase {

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Rules are flushed only while the stored set lacks a term rule.
	 */
	public function test_flushes_only_when_a_term_rule_is_missing(): void {
		$stored = array( 'old/?$' => 'index.php' );
		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\expect( 'flush_rewrite_rules' )->once()->with( false );
		$throttled = false;
		Functions\when( 'get_transient' )->alias(
			static function () use ( &$throttled ) {
				return $throttled;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function () use ( &$throttled ) {
				$throttled = true;
				return true;
			}
		);
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}

		$permalinks = new Term_Permalinks( Mockery::mock( Hook_Manager::class ) );
		$permalinks->maybe_flush_rewrite_rules();
		$permalinks->maybe_flush_rewrite_rules();

		$stored = array(
			'c/([^/]+)/?$' => 'index.php',
			't/([^/]+)/?$' => 'index.php',
		);
		$permalinks->maybe_flush_rewrite_rules();

		$stored = '';
		$permalinks->maybe_flush_rewrite_rules();

		$this->addToAssertionCount( 1 );
	}
}
