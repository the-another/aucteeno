<?php
namespace The_Another\Plugin\Aucteeno\Tests\Services;

use The_Another\Plugin\Aucteeno\Services\Search_Feeds;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Container;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

class Search_Feeds_Test extends TestCase {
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

	private function service(): Search_Feeds {
		return new Search_Feeds( \Mockery::mock( Hook_Manager::class ) );
	}

	/**
	 * @dataProvider search_feeds
	 */
	public function test_a_search_feed_is_dated_without_a_scan( array $query_vars ): void {
		Filters\expectAdded( 'pre_get_lastpostmodified' )->once();

		$this->service()->date_search_feeds( (object) array( 'query_vars' => $query_vars ) );
	}

	public static function search_feeds(): array {
		return array(
			'core search'     => array( array( 's' => 'drill', 'feed' => 'rss2' ) ),
			'blank term'      => array( array( 's' => '', 'feed' => 'rss2' ) ),
			'the search page' => array( array( 'pagename' => 'search-auctions', 'feed' => 'feed' ) ),
		);
	}

	/**
	 * @dataProvider other_requests
	 */
	public function test_other_requests_keep_their_date( array $query_vars ): void {
		Filters\expectAdded( 'pre_get_lastpostmodified' )->never();

		$this->service()->date_search_feeds( (object) array( 'query_vars' => $query_vars ) );
	}

	public static function other_requests(): array {
		return array(
			'a search page' => array( array( 's' => 'drill' ) ),
			'the main feed' => array( array( 'feed' => 'rss2' ) ),
			'a page feed'   => array( array( 'pagename' => 'about-us', 'feed' => 'feed' ) ),
		);
	}

	public function test_only_the_search_page_feed_is_recognised(): void {
		$service = $this->service();

		$this->assertTrue( $service->is_search_page_feed( array( 'pagename' => 'search-auctions', 'feed' => 'feed' ) ) );
		$this->assertFalse( $service->is_search_page_feed( array( 'pagename' => 'search-auctions' ) ) );
		$this->assertFalse( $service->is_search_page_feed( array( 'pagename' => 'about-us', 'feed' => 'feed' ) ) );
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
