<?php
/**
 * Tests for the extra listing arguments of the REST list handlers.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Rest;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Container;
use The_Another\Plugin\Aucteeno\REST_API\REST_Controller;
use WP_REST_Request;

/**
 * Both list handlers pass context, extra and the filter to the listing query.
 */
class Listing_Args_Test extends TestCase {

	/**
	 * Arguments given to query_for_listing, by kind.
	 *
	 * @var array
	 */
	private array $args = array();

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'paginate_links' )->justReturn( '' );

		foreach ( array( 'items', 'auctions' ) as $kind ) {
			$database = Mockery::mock();
			$database->shouldReceive( 'query_for_listing' )->andReturnUsing(
				function ( $args ) use ( $kind ) {
					$this->args[ $kind ] = $args;
					return array(
						'items' => array(),
						'page'  => 1,
						'pages' => 1,
						'total' => 0,
					);
				}
			);
			Container::get_instance()->set( 'database_' . $kind, $database );
		}
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Call a list handler.
	 *
	 * @param string $kind   'items' or 'auctions'.
	 * @param array  $params Request parameters.
	 * @return array Arguments given to query_for_listing.
	 */
	private function call( string $kind, array $params ): array {
		$request = new WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request[ $key ] = $value;
		}
		( new REST_Controller() )->{'get_' . $kind}( $request );
		return $this->args[ $kind ];
	}

	/**
	 * Both handlers.
	 */
	public static function kinds(): array {
		return array(
			'items'    => array( 'items' ),
			'auctions' => array( 'auctions' ),
		);
	}

	/**
	 * Search row is suggest.
	 *
	 * @param string $kind 'items' or 'auctions'.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_search_row_is_suggest( string $kind ): void {
		$this->assertSame( 'suggest', $this->call( $kind, array( 'format' => 'search_row' ) )['context'] );
	}

	/**
	 * Html is listing.
	 *
	 * @param string $kind 'items' or 'auctions'.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_html_is_listing( string $kind ): void {
		$this->assertSame( 'listing', $this->call( $kind, array( 'format' => 'html' ) )['context'] );
	}

	/**
	 * Extra keys copied.
	 *
	 * @param string $kind 'items' or 'auctions'.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_extra_keys_copied( string $kind ): void {
		Filters\expectApplied( 'aucteeno_listing_extra_query_keys' )->andReturn( array( 'gs_max_price' ) );

		foreach ( array( 'html', 'search_row' ) as $format ) {
			$args = $this->call(
				$kind,
				array(
					'format'       => $format,
					'gs_max_price' => '500',
					'evil'         => '1',
				)
			);
			$this->assertSame( array( 'gs_max_price' => '500' ), $args['extra'] );
		}
	}

	/**
	 * A list item cut by the length limit is dropped.
	 */
	public function test_cut_list_item_is_dropped(): void {
		Filters\expectApplied( 'aucteeno_listing_extra_query_keys' )->andReturn( array( 'partial', 'whole', 'single', 'short' ) );
		$head = str_repeat( 'a', 195 );

		$args = $this->call(
			'items',
			array(
				'partial' => $head . ',trailers',
				'whole'   => $head . ',abcd,x',
				'single'  => str_repeat( 'b', 250 ),
				'short'   => 'a,b,',
			)
		);

		$this->assertSame(
			array(
				'partial' => $head,
				'whole'   => $head . ',abcd',
				'single'  => str_repeat( 'b', 200 ),
				'short'   => 'a,b,',
			),
			$args['extra']
		);
	}

	/**
	 * Filter applied.
	 *
	 * @param string $kind 'items' or 'auctions'.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'kinds' )]
	public function test_filter_applied( string $kind ): void {
		Filters\expectApplied( 'aucteeno_listing_query_args' )
			->once()
			->with( Mockery::type( 'array' ), $kind, 'rest' )
			->andReturnUsing( static fn( $args ) => array_merge( $args, array( 'search' => 'changed' ) ) );

		$this->assertSame( 'changed', $this->call( $kind, array() )['search'] );
	}
}
