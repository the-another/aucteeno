<?php
/**
 * Unit tests for Term_Count_Provider (cache behaviour; the SQL runs in the database tests).
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Services\Term_Count_Provider;

/**
 * Class Term_Count_Provider_Test
 */
class Term_Count_Provider_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_GetCounts_ReturnsTheCachedValueWithoutQuerying(): void {
		Functions\when( 'get_transient' )->justReturn(
			array(
				'running'  => 4,
				'upcoming' => 9,
			)
		);

		$this->assertSame(
			array(
				'running'  => 4,
				'upcoming' => 9,
			),
			( new Term_Count_Provider() )->get_counts( 12, 2 )
		);
	}

	public function test_GetCounts_InvalidTerm_IsZeroWithoutQuerying(): void {
		$this->assertSame(
			array(
				'running'  => 0,
				'upcoming' => 0,
			),
			( new Term_Count_Provider() )->get_counts( 0, 2 )
		);
	}

	public function test_GetCounts_UnknownTerm_IsZeroAndNeverCached(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'get_term' )->justReturn( null );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\expect( 'set_transient' )->never();

		$provider = new Term_Count_Provider();

		$this->assertSame(
			array(
				'running'  => 0,
				'upcoming' => 0,
			),
			$provider->get_counts( 987654, 2 )
		);
		$this->assertSame( array(), $provider->get_counts_by_country( 987654, 2 ) );
	}

	public function test_GetCountsByCountry_ReturnsTheCachedValueWithoutQuerying(): void {
		Functions\when( 'get_transient' )->justReturn( array( 'US' => 3 ) );

		$this->assertSame( array( 'US' => 3 ), ( new Term_Count_Provider() )->get_counts_by_country( 12, 2 ) );
	}
}
