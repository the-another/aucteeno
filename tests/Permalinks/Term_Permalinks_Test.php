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
	 * Rules are flushed once per version.
	 */
	public function test_rules_are_flushed_once(): void {
		$stored = false;
		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);
		Functions\expect( 'flush_rewrite_rules' )->once()->with( false );

		$permalinks = new Term_Permalinks( Mockery::mock( Hook_Manager::class ) );
		$permalinks->maybe_flush_rewrite_rules();
		$permalinks->maybe_flush_rewrite_rules();

		$this->assertSame( Term_Permalinks::RULES_VERSION, $stored );
	}
}
