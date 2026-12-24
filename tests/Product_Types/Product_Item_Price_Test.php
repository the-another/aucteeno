<?php
/**
 * Tests for Product_Item::get_price().
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Product_Types;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Product_Types\Product_Item;

class Product_Item_Price_Test extends TestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function price( string $status, float $asking, float $current ): string {
		Functions\when( 'wp_get_post_terms' )->justReturn( array( $status ) );

		$product = Mockery::mock( Product_Item::class )->makePartial();
		$product->shouldReceive( 'get_parent_id' )->andReturn( 5 );
		$product->shouldReceive( 'get_asking_bid' )->andReturn( $asking );
		$product->shouldReceive( 'get_current_bid' )->andReturn( $current );
		$product->shouldReceive( 'get_sold_price' )->andReturn( 0.0 );

		return $product->get_price();
	}

	public function test_open_lot_takes_the_higher_of_the_two_bids(): void {
		foreach ( array( 'running', 'upcoming' ) as $status ) {
			$this->assertSame( '260', $this->price( $status, 260.0, 250.0 ) );
			$this->assertSame( '250', $this->price( $status, 100.0, 250.0 ) );
			$this->assertSame( '100', $this->price( $status, 100.0, 0.0 ) );
			$this->assertSame( '', $this->price( $status, 0.0, 0.0 ) );
		}
	}

	public function test_expired_lot_shows_no_bid_as_its_price(): void {
		$this->assertSame( '', $this->price( 'expired', 260.0, 250.0 ) );
	}
}
