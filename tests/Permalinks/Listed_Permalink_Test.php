<?php
/**
 * Tests for permalinks built from a listing's own slugs.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Permalinks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Permalinks\Auction_Item_Permalinks;

/**
 * Class Listed_Permalink_Test
 */
class Listed_Permalink_Test extends TestCase {

	/**
	 * How many products the filter built.
	 *
	 * @var int
	 */
	private $built = 0;

	/**
	 * Set up: get_permalink runs the plugin's own filter.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$permalinks = new Auction_Item_Permalinks( Mockery::mock( Hook_Manager::class ) );

		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'sanitize_title' )->returnArg();
		Functions\when( 'home_url' )->alias( static fn( $path ) => 'https://example.test/' . ltrim( $path, '/' ) );
		Functions\when( 'user_trailingslashit' )->alias( static fn( $path ) => $path . '/' );
		Functions\when( 'wc_get_product' )->alias(
			function () {
				++$this->built;
				return false;
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( $id ) use ( $permalinks ) {
				$post              = Mockery::mock( 'WP_Post' );
				$post->ID          = $id;
				$post->post_type   = 'product';
				$post->post_name   = 'lot-slug';
				$post->post_parent = 0;
				return $permalinks->filter_product_permalink( 'https://example.test/product/lot-slug/', $post );
			}
		);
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
	 * A listed lot needs no product object.
	 */
	public function test_a_lot_link_is_built_from_the_slugs(): void {
		$this->assertSame(
			'https://example.test/auction/sale/item/lot-slug/',
			Auction_Item_Permalinks::listed_permalink( 5, 'lot-slug', 9, 'sale' )
		);
		$this->assertSame( 0, $this->built );
	}

	/**
	 * A listed auction needs no product object.
	 */
	public function test_an_auction_link_is_built_from_the_slug(): void {
		$this->assertSame( 'https://example.test/auction/lot-slug/', Auction_Item_Permalinks::listed_permalink( 9, 'lot-slug' ) );
		$this->assertSame( 0, $this->built );
	}

	/**
	 * Without a published auction the usual rules apply.
	 */
	public function test_a_lot_of_an_unpublished_auction_takes_the_usual_path(): void {
		$this->assertSame( 'https://example.test/product/lot-slug/', Auction_Item_Permalinks::listed_permalink( 5, 'lot-slug', 9, '' ) );
		$this->assertSame( 1, $this->built );
	}

	/**
	 * A lot with no auction is not mistaken for an auction.
	 */
	public function test_an_orphan_lot_takes_the_usual_path(): void {
		$this->assertSame( 'https://example.test/product/lot-slug/', Auction_Item_Permalinks::listed_permalink( 5, 'lot-slug', 0, '' ) );
		$this->assertSame( 1, $this->built );
	}

	/**
	 * The slugs are forgotten once the link is built.
	 */
	public function test_later_links_are_worked_out_as_usual(): void {
		Auction_Item_Permalinks::listed_permalink( 5, 'lot-slug', 9, 'sale' );
		get_permalink( 5 );

		$this->assertSame( 1, $this->built );
	}
}
