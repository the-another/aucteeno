<?php
/**
 * Tests for how ended lot and auction pages read.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Blocks\Ended_Listing_Message;
use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Helpers\Block_Data_Helper;
use The_Another\Plugin\Aucteeno\Helpers\Ended_Listing;
use The_Another\Plugin\Aucteeno\Hook_Manager;

class Ended_Listing_Message_Test extends TestCase {

	private const TITLE = '<h1 class="wp-block-post-title">Tractor</h1>';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		foreach ( array( 'AUCTEENO_PLUGIN_URL' => 'https://example.org/', 'AUCTEENO_VERSION' => '0' ) as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 7 );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'dokan_get_store_url' )->alias( static fn( $id ) => 'https://example.org/store/' . $id . '/' );
	}

	protected function tearDown(): void {
		$this->set_cache( array() );
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Fill Block_Data_Helper's request cache, so no database is needed.
	 *
	 * @param array $cache Item data keyed by post ID.
	 */
	private function set_cache( array $cache ): void {
		( new \ReflectionProperty( Block_Data_Helper::class, 'cache' ) )->setValue( null, $cache );
	}

	private function lot( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'                => 7,
				'auction_id'        => 3,
				'user_id'           => 66,
				'bidding_status'    => 10,
				'bidding_starts_at' => time() - 7200,
				'bidding_ends_at'   => time() + 3600,
				'sold_price'        => 0.0,
			),
			$overrides
		);
	}

	private function render( array $item_data, bool $has_current = true, array $attrs = array( 'level' => 1 ), int $post_id = 7 ): string {
		$this->set_cache( array( $item_data['id'] => $item_data ) );

		$auctions = Mockery::mock( Database_Auctions::class );
		$auctions->shouldReceive( 'has_current' )->with( 66 )->andReturn( $has_current );

		return ( new Ended_Listing_Message( Mockery::mock( Hook_Manager::class ), $auctions ) )->append_to_title(
			self::TITLE,
			array( 'attrs' => $attrs ),
			(object) array( 'context' => array( 'postId' => $post_id ) )
		);
	}

	public static function states(): array {
		$past   = time() - 60;
		$future = time() + 3600;

		return array(
			'open'                          => array( 0, $future, 10, '' ),
			'upcoming'                      => array( 0, $future, 20, '' ),
			'no end time known'             => array( 0, 0, 10, '' ),
			'end passed, status not caught up' => array( 0, $past, 10, 'expired' ),
			'status expired'                => array( 0, $future, 30, 'expired' ),
			'sold after the end'            => array( 325, $past, 30, 'sold' ),
			'sold before the end'           => array( 325, $future, 10, 'sold' ),
		);
	}

	#[DataProvider( 'states' )]
	public function test_state( float $sold_price, int $ends_at, int $status, string $expected ): void {
		$this->assertSame(
			$expected,
			Ended_Listing::state( $this->lot( array( 'sold_price' => $sold_price, 'bidding_ends_at' => $ends_at, 'bidding_status' => $status ) ) )
		);
	}

	public function test_sold_lot_says_sold_and_links_to_the_auctioneer(): void {
		$html = $this->render( $this->lot( array( 'sold_price' => 325.0 ) ) );

		$this->assertStringStartsWith( self::TITLE, $html );
		$this->assertStringContainsString( '>Sold</strong>', $html );
		$this->assertStringContainsString( 'Bidding on this lot has closed.', $html );
		$this->assertStringContainsString( 'href="https://example.org/store/66/"', $html );
	}

	public function test_unsold_auction_says_expired(): void {
		$auction = $this->lot( array( 'bidding_ends_at' => time() - 60 ) );
		unset( $auction['auction_id'] );

		$html = $this->render( $auction );

		$this->assertStringContainsString( '>Expired</strong>', $html );
		$this->assertStringContainsString( 'Bidding on this auction has closed.', $html );
	}

	public function test_no_link_when_the_auctioneer_has_nothing_open(): void {
		$html = $this->render( $this->lot( array( 'sold_price' => 325.0 ) ), false );

		$this->assertStringContainsString( 'has closed.', $html );
		$this->assertStringNotContainsString( '<a ', $html );
	}

	public function test_open_listing_is_untouched(): void {
		$this->assertSame( self::TITLE, $this->render( $this->lot() ) );
	}

	public function test_cards_are_untouched(): void {
		$sold = $this->lot( array( 'sold_price' => 325.0 ) );

		$this->assertSame( self::TITLE, $this->render( $sold, true, array( 'isLink' => true ) ), 'a linked title is a card' );
		$this->assertSame( self::TITLE, $this->render( array_merge( $sold, array( 'id' => 8 ) ), true, array(), 8 ), 'another listing on this page' );

		Functions\when( 'is_singular' )->justReturn( false );
		$this->assertSame( self::TITLE, $this->render( $sold ), 'a listing page' );
	}

	public function test_location_label_no_longer_offers_a_sale(): void {
		$this->set_cache( array( 7 => $this->lot( array( 'sold_price' => 325.0 ) ) ) );
		$this->assertSame( 'Offered at auction in', Ended_Listing::location_label( 'For Sale by Auction in', 7 ) );
		$this->assertSame( 'Location', Ended_Listing::location_label( 'Location', 7 ) );

		$this->set_cache( array( 7 => $this->lot() ) );
		$this->assertSame( 'For Sale by Auction in', Ended_Listing::location_label( 'For Sale by Auction in', 7 ) );
	}

	public function test_a_future_closing_time_is_hidden_only_when_bidding_already_ended(): void {
		$sold = $this->lot( array( 'sold_price' => 325.0 ) );
		$this->set_cache( array( 7 => $sold ) );
		$this->assertTrue( Ended_Listing::ended_early( $sold ) );

		$this->set_cache( array( 7 => $this->lot() ) );
		$this->assertFalse( Ended_Listing::ended_early( $this->lot() ) );
	}

	public function test_bidding_button_reads_as_closed(): void {
		$this->set_cache( array( 7 => $this->lot( array( 'sold_price' => 325.0 ) ) ) );

		if ( ! defined( 'AUCTEENO_PLUGIN_DIR' ) ) {
			define( 'AUCTEENO_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
		}
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( '' );

		$product = Mockery::mock( \WC_Product::class );
		$product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-item' );
		$product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
		$product->shouldReceive( 'get_id' )->andReturn( 7 );
		Functions\when( 'wc_get_product' )->justReturn( $product );

		$attributes = array( 'biddingButtonText' => 'View Bidding Page' );
		$block      = (object) array( 'context' => array( 'aucteeno/item' => array( 'id' => 7 ) ) );
		ob_start();
		include dirname( __DIR__, 2 ) . '/blocks/product-cta/render.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'View closed listing', $html );
		$this->assertStringNotContainsString( 'View Bidding Page', $html );
	}
}
