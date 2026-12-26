<?php
/**
 * Listing seam tests: aucteeno_pre_listing_query, hydrate_listing, aucteeno_lot_price.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Database\Database_Items;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Class Listing_Seam_Test
 */
class Listing_Seam_Test extends TestCase {

	/**
	 * SQL strings passed to prepare().
	 *
	 * @var string[]
	 */
	private array $prepared = array();

	/**
	 * Values passed to each prepare() call.
	 *
	 * @var array
	 */
	private array $values = array();

	/**
	 * Rows returned by get_results().
	 *
	 * @var array
	 */
	private array $rows = array();

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->prepared = array();
		$this->values   = array();
		$this->rows     = array();

		Functions\stubs(
			array(
				'wp_parse_args'         => static fn( $args, $defaults ) => array_merge( $defaults, $args ),
				'wp_json_encode'        => 'json_encode',
				'wp_cache_get'          => false,
				'wp_cache_set'          => true,
				'get_permalink'         => static fn( $id ) => "https://example.org/?p={$id}",
				'get_post_meta'         => '',
				'update_meta_cache'     => true,
				'_prime_post_caches'    => null,
				'get_post_thumbnail_id' => 0,
				'get_terms'             => array(),
				'is_wp_error'           => false,
			)
		);

		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->prefix   = 'wp_';
		$wpdb->posts    = 'wp_posts';
		$wpdb->postmeta = 'wp_postmeta';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $sql, ...$values ) {
				$this->prepared[] = $sql;
				$this->values[]   = $values[0] ?? null;
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( 0 );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( $text ) => $text );
		// Eager_Loader runs its own queries; only the listing query gets rows.
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			fn( $sql ) => str_contains( (string) $sql, 'p.post_title' ) ? $this->rows : array()
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		$this->addToAssertionCount( Mockery::getContainer()->mockery_getExpectationCount() );
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A listing row as the SELECT returns it.
	 *
	 * @param string $key Id column.
	 * @param int    $id  Product id.
	 * @return array
	 */
	private function row( string $key, int $id ): array {
		return array(
			$key                   => (string) $id,
			'auction_id'           => 'auction_id' === $key ? (string) $id : '5',
			'user_id'              => '2',
			'bidding_status'       => '10',
			'bidding_starts_at'    => '100',
			'bidding_ends_at'      => '200',
			'lot_no'               => '1',
			'lot_sort_key'         => '1',
			'location_country'     => '',
			'location_subdivision' => '',
			'location_city'        => '',
			'post_title'           => "Product {$id}",
			'post_name'            => "product-{$id}",
			'auction_post_name'    => 'sale',
		);
	}

	/**
	 * Both listing classes with their kind and id column.
	 *
	 * @return array
	 */
	public static function kinds(): array {
		return array(
			'items'    => array( Database_Items::class, 'items', 'item_id' ),
			'auctions' => array( Database_Auctions::class, 'auctions', 'auction_id' ),
		);
	}

	/**
	 * A null answer leaves the query to SQL.
	 *
	 * @dataProvider kinds
	 * @param string $listing_class Class.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_null_runs_sql( string $listing_class ): void {
		Filters\expectApplied( 'aucteeno_pre_listing_query' )->once()->andReturn( null );

		$result = ( new $listing_class() )->query_for_listing( array( 'sort' => 'newest' ) );

		$this->assertNotEmpty( $this->prepared );
		$this->assertStringContainsString( 'ORDER BY', implode( "\n", $this->prepared ) );
		$this->assertSame( 0, $result['total'] );
	}

	/**
	 * The filter receives the kind and the parsed arguments.
	 *
	 * @param string $listing_class Class.
	 * @param string $kind          Expected kind.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_kind_passed( string $listing_class, string $kind ): void {
		Filters\expectApplied( 'aucteeno_pre_listing_query' )
			->once()
			->with( null, $kind, Mockery::on( static fn( $args ) => 'deere' === $args['search'] && 12 === $args['per_page'] ) )
			->andReturn(
				array(
					'ids'   => array(),
					'total' => 0,
				)
			);

		( new $listing_class() )->query_for_listing( array( 'search' => 'deere' ) );
	}

	/**
	 * Ids come back in the order given, with the filter's total.
	 *
	 * @param string $listing_class Class.
	 * @param string $kind          Kind.
	 * @param string $key           Id column.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_ids_are_hydrated_in_order( string $listing_class, string $kind, string $key ): void {
		$this->rows = array( $this->row( $key, 7 ), $this->row( $key, 41 ) );
		Filters\expectApplied( 'aucteeno_pre_listing_query' )->andReturn(
			array(
				'ids'   => array( 41, 7 ),
				'total' => 2,
			)
		);
		Filters\expectApplied( 'aucteeno_product_context_data' )->twice()->andReturnFirstArg();
		Filters\expectApplied( 'aucteeno_products_context_data' )->once()->with( Mockery::type( 'array' ), array( 41, 7 ) )->andReturnFirstArg();

		$result = ( new $listing_class() )->query_for_listing( array( 'per_page' => 25 ) );

		$this->assertSame( array( 41, 7 ), array_column( $result['items'], 'id' ) );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 1, $result['pages'] );
		$this->assertSame( 2, $result['total'] );

		$sql = implode( "\n", $this->prepared );
		$this->assertStringContainsString( "p.post_status = 'publish'", $sql );
		$this->assertStringNotContainsString( 'bidding_status =', $sql );
		$this->assertContains( array( 41, 7 ), $this->values );
	}

	/**
	 * An id without a published post is left out; total is not changed.
	 *
	 * @param string $listing_class Class.
	 * @param string $kind          Kind.
	 * @param string $key           Id column.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_unpublished_id_is_left_out( string $listing_class, string $kind, string $key ): void {
		$this->rows = array( $this->row( $key, 7 ) );

		$result = ( new $listing_class() )->hydrate_listing( array( 41, 7 ), 1, 25, 2 );

		$this->assertSame( array( 7 ), array_column( $result['items'], 'id' ) );
		$this->assertSame( 2, $result['total'] );
	}

	/**
	 * 51 results at 25 a page is 3 pages.
	 *
	 * @param string $listing_class Class.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_page_count( string $listing_class ): void {
		$result = ( new $listing_class() )->hydrate_listing( array(), 3, 25, 51 );

		$this->assertSame( 3, $result['pages'] );
		$this->assertSame( 3, $result['page'] );
	}

	/**
	 * No ids means no query.
	 *
	 * @param string $listing_class Class.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_empty_ids_run_no_query( string $listing_class ): void {
		$result = ( new $listing_class() )->hydrate_listing( array(), 1, 25, 0 );

		$this->assertSame(
			array(
				'items' => array(),
				'page'  => 1,
				'pages' => 1,
				'total' => 0,
			),
			$result
		);
		$this->assertSame( array(), $this->prepared );
	}

	/**
	 * Explicit product ids are never answered by the filter.
	 *
	 * @param string $listing_class Class.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_filter_skipped_with_product_ids( string $listing_class ): void {
		Filters\expectApplied( 'aucteeno_pre_listing_query' )->never();

		( new $listing_class() )->query_for_listing( array( 'product_ids' => array( 41 ) ) );

		$this->assertNotEmpty( $this->prepared );
	}

	/**
	 * The price rule.
	 */
	public function test_lot_price(): void {
		$sold = '';
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$sold ) {
				return array(
					'_aucteeno_sold_price'  => $sold,
					'_aucteeno_current_bid' => '300',
					'_aucteeno_asking_bid'  => '400',
				)[ $key ];
			}
		);

		$this->assertSame( 400.0, aucteeno_lot_price( 41, 10 ) );
		$this->assertSame( 300.0, aucteeno_lot_price( 41, 30 ) );
		$sold = '350';
		$this->assertSame( 350.0, aucteeno_lot_price( 41, 10 ) );
	}
}
