<?php
namespace The_Another\Plugin\Aucteeno\Tests\Services;

use The_Another\Plugin\Aucteeno\Services\Core_Search_Redirect;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Container;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

class Core_Search_Redirect_Test extends TestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$_GET = array();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_page_by_path' )->justReturn( (object) array( 'ID' => 40, 'post_status' => 'publish' ) );
		Functions\when( 'get_permalink' )->alias( fn( $id ) => 40 === $id ? 'https://example.com/search-auctions/' : 'https://example.com/a/' . $id . '.html' );
		Functions\when( 'get_option' )->alias( fn( $k ) => 'date_format' === $k ? 'F j, Y' : '/%postname%/' );
		Functions\when( 'trailingslashit' )->alias( fn( $v ) => rtrim( $v, '/' ) . '/' );
		Functions\when( 'add_query_arg' )->alias(
			function ( ...$a ) {
				$args = is_array( $a[0] ) ? $a[0] : array( $a[0] => $a[1] );
				$url  = is_array( $a[0] ) ? $a[1] : $a[2];
				foreach ( $args as $key => $value ) {
					$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value;
				}
				return $url;
			}
		);
	}

	protected function tearDown(): void {
		$_GET = array();
		// Drop the container, or its mock database would reach later tests.
		( new \ReflectionProperty( Container::class, 'instance' ) )->setValue( null, null );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function service(): Core_Search_Redirect {
		return new Core_Search_Redirect( \Mockery::mock( Hook_Manager::class ) );
	}

	public function test_search_feed_goes_to_the_search_page_feed(): void {
		// `/search/disc+mower/feed/rss2/`: the path keeps the `+`.
		$url = $this->service()->redirect_url( array( 's' => 'disc+mower', 'feed' => 'rss2' ) );

		$this->assertSame( 'https://example.com/search-auctions/feed/?keyword=disc%20mower', $url );
	}

	public function test_query_string_search_keeps_a_literal_plus_and_the_page_number(): void {
		$_GET['s'] = 'a+b';

		$url = $this->service()->redirect_url( array( 's' => 'a+b', 'paged' => '3' ) );

		$this->assertSame( 'https://example.com/search-auctions/?keyword=a%2Bb&paged=3', $url );
	}

	public function test_product_search_moves_too(): void {
		$url = $this->service()->redirect_url( array( 's' => 'drill', 'post_type' => 'product' ) );

		$this->assertSame( 'https://example.com/search-auctions/?keyword=drill', $url );
	}

	public function test_ordering_arguments_do_not_keep_core_search(): void {
		$url = $this->service()->redirect_url( array( 's' => 'drill', 'orderby' => 'date', 'order' => 'asc', 'sentence' => '1' ) );

		$this->assertSame( 'https://example.com/search-auctions/?keyword=drill', $url );
	}

	public function test_a_blank_term_moves_without_a_keyword(): void {
		$_GET['s'] = '<b></b>';
		Functions\when( 'wp_unslash' )->justReturn( '' );

		$this->assertSame( 'https://example.com/search-auctions/', $this->service()->redirect_url( array( 's' => ' ' ) ) );
		$this->assertSame( 'https://example.com/search-auctions/feed/', $this->service()->redirect_url( array( 's' => ' ', 'feed' => 'rss2' ) ) );
	}

	public function test_only_the_search_page_feed_is_recognised(): void {
		$service = $this->service();

		$this->assertTrue( $service->is_search_page_feed( array( 'pagename' => 'search-auctions', 'feed' => 'feed' ) ) );
		$this->assertFalse( $service->is_search_page_feed( array( 'pagename' => 'search-auctions' ) ) );
		$this->assertFalse( $service->is_search_page_feed( array( 'pagename' => 'about-us', 'feed' => 'feed' ) ) );
	}

	/**
	 * @dataProvider kept_requests
	 */
	public function test_other_requests_are_left_alone( array $query_vars ): void {
		$this->assertNull( $this->service()->redirect_url( $query_vars ) );
	}

	public static function kept_requests(): array {
		return array(
			'no search'         => array( array( 'pagename' => 'about-us' ) ),
			'empty term'        => array( array( 's' => '' ) ),
			'array term'        => array( array( 's' => array( 'x' ) ) ),
			'on a page'         => array( array( 's' => 'x', 'pagename' => 'search-auctions' ) ),
			'in a category'     => array( array( 's' => 'x', 'aucteeno-category' => 'tractors' ) ),
			'other post type'   => array( array( 's' => 'x', 'post_type' => 'post' ) ),
			'several types'     => array( array( 's' => 'x', 'post_type' => array( 'post', 'product' ) ) ),
			'rest request'      => array( array( 's' => 'x', 'rest_route' => '/wp/v2/posts' ) ),
		);
	}

	public function test_a_site_without_the_page_keeps_core_search(): void {
		Functions\when( 'get_page_by_path' )->justReturn( null );

		$this->assertNull( $this->service()->redirect_url( array( 's' => 'drill' ) ) );
	}

	public function test_an_empty_filtered_path_keeps_core_search(): void {
		Filters\expectApplied( 'aucteeno_search_results_page' )->andReturn( '' );
		Functions\expect( 'get_page_by_path' )->never();

		$this->assertNull( $this->service()->redirect_url( array( 's' => 'drill' ) ) );
	}

	public function test_feed_lists_the_auctions_the_listing_query_returns(): void {
		$database = \Mockery::mock();
		$database->shouldReceive( 'query_for_listing' )->once()
			->with( array( 'page' => 1, 'per_page' => 25, 'sort' => 'newest', 'search' => 'drill & co' ) )
			->andReturn(
				array(
					'items' => array(
						array(
							'id'                   => 7,
							'title'                => 'Seed &amp; Grain <Sale>',
							'permalink'            => 'https://example.com/a/7.html',
							'location_city'        => 'Regina',
							'location_subdivision' => 'CA:SK',
							'location_country'     => 'CA',
							'bidding_ends_at'      => 1800000000,
						),
					),
				)
			);
		Container::get_instance()->register( 'database_auctions', fn() => $database, true );
		Functions\when( 'get_the_title' )->justReturn( 'Search Auctions' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_post_time' )->justReturn( 'Mon, 28 Dec 2026 10:00:00 +0000' );
		Functions\when( 'wp_date' )->justReturn( 'January 15, 2027' );
		$xml = static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES | ENT_XML1 );
		Functions\when( 'esc_xml' )->alias( $xml );
		Functions\when( 'esc_url' )->alias( $xml );

		$feed = simplexml_load_string( $this->service()->feed_xml( 40, 'drill & co' ) );

		$this->assertNotFalse( $feed );
		$this->assertSame( 'Search Auctions: drill & co | Site', (string) $feed->channel->title );
		$this->assertSame( 'https://example.com/search-auctions/?keyword=drill%20%26%20co', (string) $feed->channel->link );
		$this->assertCount( 1, $feed->channel->item );
		$this->assertSame( 'Seed & Grain <Sale>', (string) $feed->channel->item->title );
		$this->assertSame( 'https://example.com/a/7.html', (string) $feed->channel->item->link );
		$this->assertSame( 'Regina, SK, CA. Bidding ends January 15, 2027', (string) $feed->channel->item->description );
	}
}
