<?php
/**
 * Tests for REST_Controller::project_search_row() — format=search_row projection.
 *
 * @package Aucteeno
 * @since 1.0.0
 */

namespace The_Another\Plugin\Aucteeno\Tests\REST_API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use The_Another\Plugin\Aucteeno\REST_API\REST_Controller;

/**
 * Test class for format=search_row projection in REST_Controller.
 *
 * Tests are written against the private project_search_row() helper via
 * ReflectionMethod. The helper now consumes HPS-shaped rows
 * (id, title, image_url, bidding_ends_at, permalink) directly.
 */
class REST_Controller_Search_Test extends TestCase {

	private REST_Controller $controller;
	private ReflectionMethod $method;

	protected function setUp(): void {
		parent::setUp();
		Monkey\tearDown();
		Mockery::close();
		Monkey\setUp();
		// Default to no attachment so the projection falls back to the row's image_url.
		// Individual tests can override with their own Functions\when() expectation.
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( 'd/m/Y' );
		Functions\when( 'wp_date' )->alias( fn( $format, $time ) => gmdate( $format, $time ) );
		$this->controller = new REST_Controller();
		$this->method     = new ReflectionMethod( REST_Controller::class, 'project_search_row' );
		$this->method->setAccessible( true );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_projects_hps_row_to_compact_shape(): void {
		$row = array(
			'id'              => 42,
			'title'           => 'Test Auction',
			'permalink'       => 'https://example.com/auction/test/',
			'image_url'       => 'https://example.com/wp-content/uploads/thumb.jpg',
			'image_id'        => 7,
			'bidding_ends_at' => 1800000000,
			'bidding_status'  => 10,
		);

		$result = $this->method->invoke( $this->controller, $row );

		$keys = array_keys( $result );
		sort( $keys );
		$this->assertSame( array( 'ends_at', 'ends_date', 'id', 'image_url', 'location', 'permalink', 'seller_logo', 'seller_name', 'title' ), $keys );

		$this->assertSame( 42, $result['id'] );
		$this->assertSame( 'Test Auction', $result['title'] );
		$this->assertSame( 'https://example.com/wp-content/uploads/thumb.jpg', $result['image_url'] );
		$this->assertSame( 1800000000, $result['ends_at'] );
		$this->assertSame( 'https://example.com/auction/test/', $result['permalink'] );
	}

	/**
	 * Project one row of a seller with the given user meta.
	 *
	 * @param array $meta User meta by key.
	 * @return array The search row.
	 */
	private function row_of_seller( array $meta ): array {
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key ) => 5 === $id ? ( $meta[ $key ] ?? '' ) : '' );
		Functions\when( 'wp_get_attachment_image_url' )->alias( fn( $id, $size ) => "https://x.test/{$id}-{$size}.png" );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wc_placeholder_img_src' )->justReturn( '' );

		return $this->method->invoke( $this->controller, array( 'id' => 1, 'user_id' => 5, 'bidding_ends_at' => 1824681600 ) );
	}

	public function test_names_the_seller_with_their_own_logo(): void {
		$row = $this->row_of_seller(
			array(
				'dokan_profile_settings' => array(
					'store_name' => 'Millers &amp; Co',
					'gravatar'   => 9,
				),
			)
		);

		$this->assertSame( 'Millers & Co', $row['seller_name'] );
		$this->assertSame( 'https://x.test/9-thumbnail.png', $row['seller_logo'] );
		$this->assertSame( '28/10/2027', $row['ends_date'] );
	}

	public function test_takes_a_synced_logo_from_the_dokan_avatar_filter(): void {
		Functions\when( 'dokan' )->justReturn( (object) array( 'vendor' => new class() {
			public function get( int $id ): object {
				return (object) array( 'id' => $id );
			}
		} ) );
		\Brain\Monkey\Filters\expectApplied( 'dokan_get_avatar_url' )->once()->with( '', Mockery::type( 'object' ) )->andReturn( 'https://x.test/nexus.png' );

		$row = $this->row_of_seller( array( 'dokan_store_name' => 'Millers' ) );

		$this->assertSame( 'Millers', $row['seller_name'] );
		$this->assertSame( 'https://x.test/nexus.png', $row['seller_logo'] );
	}

	public function test_a_user_without_a_store_name_is_not_named(): void {
		$row = $this->row_of_seller( array( 'dokan_profile_settings' => array( 'gravatar' => 9 ) ) );

		$this->assertSame( '', $row['seller_name'] );
		$this->assertSame( '', $row['seller_logo'] );
	}

	public function test_primes_sellers_and_logos_once_for_all_rows(): void {
		Functions\expect( 'cache_users' )->once()->with( array( 5, 6 ) );
		Functions\expect( '_prime_post_caches' )->once()->with( array( 9 ), false, true );
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key ) => 5 === $id && 'dokan_profile_settings' === $key ? array( 'gravatar' => 9 ) : '' );
		Functions\when( 'wc_placeholder_img_src' )->justReturn( '' );
		$rows = new ReflectionMethod( REST_Controller::class, 'project_search_rows' );
		$rows->setAccessible( true );

		$result = $rows->invoke( $this->controller, array( array( 'user_id' => 5 ), array( 'user_id' => '6' ), array( 'user_id' => 5 ) ) );

		$this->assertCount( 3, $result );
	}

	public function test_falls_back_to_wc_placeholder_when_image_url_empty(): void {
		$row = array(
			'id'              => 99,
			'title'           => 'No Image Item',
			'permalink'       => 'https://example.com/item/no-image/',
			'image_url'       => '',
			'bidding_ends_at' => 1900000000,
		);

		Functions\when( 'wc_placeholder_img_src' )
			->justReturn( 'https://example.com/woocommerce-placeholder.png' );

		$result = $this->method->invoke( $this->controller, $row );

		$this->assertSame( 'https://example.com/woocommerce-placeholder.png', $result['image_url'] );
	}

	public function test_falls_back_to_wc_placeholder_when_image_url_missing(): void {
		$row = array(
			'id'              => 100,
			'title'           => 'Missing Image Field',
			'permalink'       => 'https://example.com/item/no-key/',
			'bidding_ends_at' => 0,
		);

		Functions\when( 'wc_placeholder_img_src' )
			->justReturn( 'https://example.com/wc-placeholder.png' );

		$result = $this->method->invoke( $this->controller, $row );

		$this->assertSame( 'https://example.com/wc-placeholder.png', $result['image_url'] );
	}

	public function test_handles_auction_rows_identically(): void {
		$auction_row = array(
			'id'              => 201,
			'title'           => 'Spring Farm Auction',
			'permalink'       => 'https://example.com/auction/spring-farm/',
			'image_url'       => 'https://example.com/wp-content/uploads/farm.jpg',
			'bidding_ends_at' => 1750000000,
			'location_city'   => 'Iowa, US',
		);

		$result = $this->method->invoke( $this->controller, $auction_row );

		$keys = array_keys( $result );
		sort( $keys );
		$this->assertSame( array( 'ends_at', 'ends_date', 'id', 'image_url', 'location', 'permalink', 'seller_logo', 'seller_name', 'title' ), $keys );

		$this->assertSame( 201, $result['id'] );
		$this->assertSame( 'Spring Farm Auction', $result['title'] );
		$this->assertSame( 'https://example.com/wp-content/uploads/farm.jpg', $result['image_url'] );
		$this->assertSame( 1750000000, $result['ends_at'] );
	}

	public function test_handles_zero_id_row(): void {
		$row = array(
			'id'              => 0,
			'title'           => 'Ghost Row',
			'permalink'       => '',
			'image_url'       => '',
			'bidding_ends_at' => 0,
		);

		Functions\when( 'wc_placeholder_img_src' )
			->justReturn( 'https://example.com/placeholder.png' );

		$result = $this->method->invoke( $this->controller, $row );

		$this->assertSame( 0, $result['id'] );
		$this->assertSame( 'https://example.com/placeholder.png', $result['image_url'] );
	}

	public function test_decodes_html_entities_in_title_and_location(): void {
		$row = array(
			'title'         => 'Tools &amp; Parts &#8211; Bob&#039;s &quot;Lot&quot;',
			'image_url'     => 'https://example.com/thumb.jpg',
			'location_city' => 'Val-d&apos;Or &amp; Area',
		);

		$result = $this->method->invoke( $this->controller, $row );

		$this->assertSame( "Tools & Parts \u{2013} Bob's \"Lot\"", $result['title'] );
		$this->assertSame( "Val-d'Or & Area", $result['location'] );
	}
}
