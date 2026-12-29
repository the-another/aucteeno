<?php
namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Product_Search_Scope;

class Product_Search_Scope_Test extends TestCase {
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

	private function service(): Product_Search_Scope {
		return new Product_Search_Scope( \Mockery::mock( Hook_Manager::class ) );
	}

	private function request( string $route, array $params = array() ): object {
		return new class( $route, $params ) {
			public function __construct( private string $route, public array $params ) {}
			public function get_param( string $key ) {
				return $this->params[ $key ] ?? null;
			}
			public function set_param( string $key, $value ): void {
				$this->params[ $key ] = $value;
			}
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
		Filters\expectApplied( 'aucteeno_search_excluded_product_types' )->andReturn( array() );

		$this->assertArrayNotHasKey( 'post__in', $this->scoped( '/wc/store/v1/products', array( 'post_type' => 'product' ) ) );
	}

	public function test_the_query_hook_lives_only_as_long_as_the_request(): void {
		$service = $this->service();
		$request = $this->request( '/wc/store/v1/products' );
		Actions\expectAdded( 'pre_get_posts' )->twice();
		Actions\expectRemoved( 'pre_get_posts' )->twice();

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

	/** WooCommerce caches filter counts under the query vars it builds from the request. */
	public function test_filter_counts_carry_the_restriction_in_the_request(): void {
		$this->regular = array( 7, 9, 11 );
		$request       = $this->request( '/wc/store/v1/products/collection-data', array( 'include' => array( 9, 500 ), 'exclude' => array() ) );

		$this->service()->enter( null, array(), $request );

		$this->assertSame( array( 9 ), $request->params['include'] );
	}

	public function test_the_list_leaves_the_request_as_it_is(): void {
		$request = $this->request( '/wc/store/v1/products' );

		$this->service()->enter( null, array(), $request );

		$this->assertSame( array(), $request->params );
	}

	public function test_products_related_to_an_item_are_not_looked_up(): void {
		Functions\when( 'get_the_terms' )->justReturn( array( (object) array( 'slug' => 'aucteeno-ext-item' ) ) );
		$request = $this->request( '/wc/store/v1/products', array( 'related' => 55 ) );

		$this->service()->enter( null, array(), $request );

		$this->assertNull( $request->params['related'] );
		$this->assertSame( array( 0 ), $request->params['include'] );
	}

	public function test_products_related_to_a_regular_product_are_still_looked_up(): void {
		Functions\when( 'get_the_terms' )->justReturn( array( (object) array( 'slug' => 'simple' ) ) );
		$request = $this->request( '/wc/store/v1/products', array( 'related' => 7 ) );

		$this->service()->enter( null, array(), $request );

		$this->assertSame( 7, $request->params['related'] );
	}

	public function test_a_product_query_is_told_which_types_are_left_out(): void {
		$service = $this->service();
		$query   = $this->query( array( 'post_type' => 'product' ) );

		$service->mark_query( $query );

		$this->assertSame( array( 'aucteeno-ext-auction', 'aucteeno-ext-item' ), $query->vars['aucteeno_excluded_types'] );
	}


	/** A front-end query, as `pre_get_posts` sees it. */
	private function search_query( array $vars, bool $main = true, bool $search = true ): object {
		return new class( $vars, $main, $search ) {
			public function __construct( public array $vars, private bool $main, private bool $search ) {}
			public function get( string $key ) {
				return $this->vars[ $key ] ?? '';
			}
			public function set( string $key, $value ): void {
				$this->vars[ $key ] = $value;
			}
			public function is_main_query(): bool {
				return $this->main;
			}
			public function is_search(): bool {
				return $this->search;
			}
			public function is_singular(): bool {
				return false;
			}
			public bool $product_taxonomy = false;
			public function is_tax( $taxonomies = '' ): bool {
				return $this->product_taxonomy;
			}
		};
	}

	private function front_end(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_object_taxonomies' )->justReturn( array( 'product_cat' ) );
		Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post', 'page' => 'page', 'product' => 'product' ) );
	}

	public function test_a_product_search_page_lists_only_other_products(): void {
		$this->front_end();
		$this->regular = array( 7, 9 );
		$query         = $this->search_query( array( 'post_type' => 'product' ) );

		$this->service()->restrict_main_search( $query );

		$this->assertSame( array( 7, 9 ), $query->vars['post__in'] );
	}

	/**
	 * @dataProvider unnarrowed_types
	 */
	public function test_a_search_of_every_type_leaves_products_out( $post_type ): void {
		$this->front_end();
		$query = $this->search_query( array( 'post_type' => $post_type ) );

		$this->service()->restrict_main_search( $query );

		$this->assertSame( array( 'post', 'page' ), $query->vars['post_type'] );
	}

	public static function unnarrowed_types(): array {
		return array( array( '' ), array( 'any' ), array( array( 'post', 'page', 'product' ) ) );
	}

	public function test_other_front_end_queries_are_left_alone(): void {
		$this->front_end();
		foreach ( array(
			$this->search_query( array( 'post_type' => 'product' ), false ),
			$this->search_query( array( 'post_type' => 'product' ), true, false ),
			$this->search_query( array( 'post_type' => 'post' ) ),
		) as $query ) {
			$before = $query->vars;

			$this->service()->restrict_main_search( $query );

			$this->assertSame( $before, $query->vars );
		}
	}

	public function test_an_admin_screen_search_is_left_alone(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		$query = $this->search_query( array( 'post_type' => 'product' ) );

		$this->service()->restrict_main_search( $query );

		$this->assertSame( array( 'post_type' => 'product' ), $query->vars );
	}

	public function test_a_search_page_tells_the_orderer_which_types_are_left_out(): void {
		$this->front_end();
		$query = $this->search_query( array( 'post_type' => 'product' ) );

		$this->service()->mark_main_search( $query );

		$this->assertSame( array( 'aucteeno-ext-auction', 'aucteeno-ext-item' ), $query->vars['aucteeno_excluded_types'] );
	}


	/** `?post_type[]=product&post_type[]=product` keeps both, and an empty list would let a taxonomy bring products back. */
	public function test_a_repeated_product_type_is_narrowed_too(): void {
		$this->front_end();
		$this->regular = array( 7 );
		$query         = $this->search_query( array( 'post_type' => array( 'product', 'product' ) ) );

		$this->service()->restrict_main_search( $query );

		$this->assertSame( array( 7 ), $query->vars['post__in'] );
	}

	public function test_a_search_inside_a_product_category_finds_other_products(): void {
		$this->front_end();
		$this->regular           = array( 7 );
		$query                   = $this->search_query( array( 'post_type' => '' ) );
		$query->product_taxonomy = true;

		$this->service()->restrict_main_search( $query );

		$this->assertSame( array( 7 ), $query->vars['post__in'] );
	}


	public function test_listings_of_left_out_types_are_replaced_on_a_search_page(): void {
		$this->assertTrue( $this->service()->replaces_listing( 'items' ) );
		$this->assertTrue( $this->service()->replaces_listing( 'auctions' ) );

		Filters\expectApplied( 'aucteeno_search_excluded_product_types' )->andReturn( array() );

		$this->assertFalse( $this->service()->replaces_listing( 'items' ) );
	}

	private function results_of( array $posts, int $pages = 1 ): string {
		$GLOBALS['wp_query'] = (object) array(
			'posts'         => $posts,
			'max_num_pages' => $pages,
		);
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'get_permalink' )->alias( fn( $post ) => 'https://example.com/' . $post->ID );
		Functions\when( 'get_the_title' )->alias( fn( $post ) => $post->post_title );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'paginate_links' )->alias( fn( $args ) => '<a>page ' . $args['total'] . '</a>' );

		$html = $this->service()->search_results_html();
		unset( $GLOBALS['wp_query'] );

		return $html;
	}

	public function test_search_results_are_linked_and_paged(): void {
		$html = $this->results_of( array( (object) array( 'ID' => 3, 'post_title' => 'About us' ) ), 2 );

		$this->assertStringContainsString( '<a href="https://example.com/3">About us</a>', $html );
		$this->assertStringContainsString( 'page 2', $html );
	}

	public function test_an_empty_search_says_so(): void {
		$this->assertStringContainsString( 'No results found.', $this->results_of( array() ) );
	}

}
