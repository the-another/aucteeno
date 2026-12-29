<?php
namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Product_Api_Scope;

class Product_Api_Scope_Test extends TestCase {
	use MockeryPHPUnitIntegration;

	/** @var int[] Products that are neither auctions nor items. */
	private array $regular = array( 7, 9 );

	/** @var int[] Variations of the regular products. */
	private array $variations = array();

	/** @var array[] Calls made to `wp_cache_add`. */
	private array $cached = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_terms' )->justReturn(
			array(
				(object) array( 'term_id' => 2, 'slug' => 'simple' ),
				(object) array( 'term_id' => 16, 'slug' => 'aucteeno-ext-auction' ),
				(object) array( 'term_id' => 17, 'slug' => 'aucteeno-ext-item' ),
			)
		);
		Functions\when( 'get_objects_in_term' )->alias(
			fn( $term_ids ) => array( 2 ) === array_values( $term_ids ) ? array_map( 'strval', $this->regular ) : array( '999' )
		);
		Functions\when( 'get_posts' )->alias( fn() => $this->variations );
		Functions\when( 'wp_cache_add' )->alias(
			function ( ...$args ) {
				$this->cached[] = $args;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function service(): Product_Api_Scope {
		return new Product_Api_Scope( \Mockery::mock( Hook_Manager::class ) );
	}

	private function request( string $route ): object {
		return new class( $route ) {
			public function __construct( private string $route ) {}
			public function get_route(): string {
				return $this->route;
			}
		};
	}

	private function query( array $vars ): object {
		return new class( $vars ) {
			public function __construct( public array $vars ) {}
			public function get( string $key ) {
				return $this->vars[ $key ] ?? '';
			}
			public function set( string $key, $value ): void {
				$this->vars[ $key ] = $value;
			}
		};
	}

	/** Run a product query while a request to the route is being answered. */
	private function scoped( string $route, array $vars ): array {
		$service = $this->service();
		$request = $this->request( $route );
		$query   = $this->query( $vars );
		$service->enter( null, array(), $request );
		// Only what is hooked at that moment would run.
		if ( false !== has_action( 'pre_get_posts', array( $service, 'restrict_query' ) ) ) {
			$service->restrict_query( $query );
		}
		$service->leave( null, array(), $request );

		return $query->vars;
	}

	/** @dataProvider listing_routes */
	public function test_a_listing_route_only_returns_regular_products( string $route ): void {
		$vars = $this->scoped( $route, array( 'post_type' => 'product' ) );

		$this->assertSame( array( 7, 9 ), $vars['post__in'] );
	}

	public static function listing_routes(): array {
		return array(
			array( '/wc/store/v1/products' ),
			array( '/wc/store/products' ),
			array( '/wc/store/v1/products/collection-data' ),
			array( '/wp/v2/product' ),
			array( '/WC/store/v1/Products/' ),
		);
	}

	public function test_no_regular_products_means_no_results(): void {
		$this->regular = array();

		$vars = $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'product' ) );

		$this->assertSame( array( 0 ), $vars['post__in'] );
	}

	public function test_asked_for_ids_are_narrowed_and_excluded_ids_are_removed(): void {
		$this->regular = array( 7, 9, 11 );

		$vars = $this->scoped(
			'/wc/store/v1/products',
			array( 'post_type' => 'product', 'post__in' => array( 11, 500, 7 ), 'post__not_in' => array( 7 ) )
		);

		$this->assertSame( array( 11 ), $vars['post__in'] );
	}

	public function test_a_sku_or_slug_lookup_also_finds_variations_of_regular_products(): void {
		$this->variations = array( 71 );

		$vars = $this->scoped( '/wc/store/v1/products', array( 'post_type' => array( 'product', 'product_variation' ) ) );

		$this->assertSame( array( 7, 9, 71 ), $vars['post__in'] );
	}

	public function test_other_queries_in_the_request_are_left_alone(): void {
		$this->assertArrayNotHasKey( 'post__in', $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'page' ) ) );
		$this->assertArrayNotHasKey( 'post__in', $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'product_variation' ) ) );
	}

	public function test_other_routes_are_left_alone(): void {
		foreach ( array( '/wc/store/v1/products/15', '/wc/store/v1/cart', '/wc/v3/products', '/aucteeno/v1/auctions' ) as $route ) {
			$this->assertArrayNotHasKey( 'post__in', $this->scoped( $route, array( 'post_type' => 'product' ) ), $route );
		}
	}

	public function test_someone_who_edits_products_sees_everything(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertArrayNotHasKey( 'post__in', $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'product' ) ) );
	}

	public function test_an_empty_filtered_type_list_turns_it_off(): void {
		Filters\expectApplied( 'aucteeno_product_api_excluded_types' )->andReturn( array() );

		$this->assertArrayNotHasKey( 'post__in', $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'product' ) ) );
	}

	public function test_the_query_hook_lives_only_as_long_as_the_request(): void {
		$service = $this->service();
		$request = $this->request( '/wc/store/v1/products' );
		Actions\expectAdded( 'pre_get_posts' )->once();
		Actions\expectRemoved( 'pre_get_posts' )->once();

		$service->enter( null, array(), $request );
		$this->assertSame( 'response', $service->leave( 'response', array(), $request ) );
	}

	public function test_store_listing_dates_itself_without_scanning(): void {
		$service = $this->service();

		$service->enter( null, array(), $this->request( '/wc/store/v1/products' ) );
		$service->enter( null, array(), $this->request( '/wp/v2/product' ) );

		$this->assertCount( 1, $this->cached );
		$this->assertSame( 'last_modified', $this->cached[0][0] );
		$this->assertStringEndsWith( ' GMT', $this->cached[0][1] );
		$this->assertSame( 'wc_products', $this->cached[0][2] );
	}

	public function test_a_product_only_search_is_narrowed(): void {
		$args = $this->service()->restrict_search( array( 'post_type' => array( 'product' ) ) );

		$this->assertSame( array( 7, 9 ), $args['post__in'] );
	}

	public function test_a_mixed_search_leaves_products_out(): void {
		$args = $this->service()->restrict_search( array( 'post_type' => array( 'post', 'page', 'product' ) ) );

		$this->assertSame( array( 'post', 'page' ), $args['post_type'] );
		$this->assertArrayNotHasKey( 'post__in', $args );
	}

	public function test_a_search_without_products_is_left_alone(): void {
		$args = array( 'post_type' => array( 'page' ) );

		$this->assertSame( $args, $this->service()->restrict_search( $args ) );
	}
}
