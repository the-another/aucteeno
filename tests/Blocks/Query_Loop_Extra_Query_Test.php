<?php
/**
 * Tests for the extra listing arguments of the Query Loop block.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Container;

/**
 * The block passes registered request parameters to the listing query.
 */
class Query_Loop_Extra_Query_Test extends TestCase {

	/**
	 * Arguments given to query_for_listing.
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

		Functions\stubs(
			array(
				'__'             => null,
				'esc_html'       => null,
				'esc_attr'       => null,
				'esc_url_raw'    => null,
				'wp_unslash'     => null,
				'wp_json_encode' => static fn( $data ) => json_encode( $data ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			)
		);
		Functions\when( 'get_query_var' )->justReturn( '' );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'remove_query_arg' )->returnArg( 2 );
		Functions\when( 'add_query_arg' )->justReturn( '/search-items/?keyword=x&expired=1' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html_e' )->echoArg();
		Functions\when( 'home_url' )->returnArg();
		Functions\when( 'rest_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_unique_id' )->justReturn( '1' );
		Functions\when( 'get_block_wrapper_attributes' )->alias(
			static fn( $attrs ) => "data-wp-context='" . $attrs['data-wp-context'] . "'"
		);

		$database = Mockery::mock();
		$database->shouldReceive( 'query_for_listing' )->once()->andReturnUsing(
			function ( $args ) {
				$this->args = $args;
				return array(
					'items' => array(),
					'pages' => 1,
					'total' => 0,
				);
			}
		);
		$message = Mockery::mock();
		$message->shouldReceive( 'get_message' )->andReturn( 'none' );

		Container::get_instance()->set( 'database_items', $database );
		Container::get_instance()->set( 'query_loop_empty_message', $message );

		$_GET = array(
			'gs_max_price' => '500',
			'evil'         => '1',
		);
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		$_GET = array();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Render the block and return its interactivity context.
	 *
	 * @param array $block_context Block context.
	 * @return array
	 */
	private function render( array $block_context = array() ): array {
		preg_match( "/data-wp-context='([^']*)'/", $this->render_html( $block_context ), $matches );
		return json_decode( $matches[1], true );
	}

	/**
	 * Render the block and return its markup.
	 *
	 * @param array $block_context Block context.
	 * @return string
	 */
	private function render_html( array $block_context = array() ): string {
		$attributes = array( 'queryType' => 'items' );
		$block      = (object) array(
			'context'      => $block_context,
			'inner_blocks' => array(),
		);

		ob_start();
		include dirname( __DIR__, 2 ) . '/blocks/query-loop/render.php';
		return ob_get_clean();
	}

	/**
	 * A keyword on a taxonomy archive filters its lots; it is not a site search.
	 */
	public function test_a_keyword_on_an_archive_keeps_the_listing(): void {
		Functions\when( 'is_search' )->justReturn( true );
		Functions\when( 'is_tax' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( null );
		$_GET = array( 's' => 'drill' );

		$this->render_html();

		$this->assertSame( 'drill', $this->args['search'] );
	}

	/**
	 * A search with nothing live offers the expired listings.
	 */
	public function test_empty_search_offers_expired(): void {
		$_GET = array( 'keyword' => 'x' );

		$html = $this->render_html();

		$this->assertStringContainsString( 'expired=1', $html );
		$this->assertFalse( $this->args['include_expired'] );
	}

	/**
	 * Taking the offer includes expired listings and offers nothing further.
	 */
	public function test_expired_request_includes_expired(): void {
		$_GET = array(
			'keyword' => 'x',
			'expired' => '1',
		);

		$html = $this->render_html();

		$this->assertTrue( $this->args['include_expired'] );
		$this->assertStringNotContainsString( 'expired-offer', $html );
	}

	/**
	 * A listing nobody searched or filtered makes no offer.
	 */
	public function test_unsearched_empty_listing_offers_nothing(): void {
		$_GET = array();

		$this->assertStringNotContainsString( 'expired-offer', $this->render_html() );
	}

	/**
	 * Anonymous pages carry no nonce.
	 */
	public function test_context_has_no_nonce_for_anonymous_visitors(): void {
		$this->assertSame( '', $this->render()['restNonce'] );
	}

	/**
	 * Signed-in visitors get a nonce.
	 */
	public function test_context_has_a_nonce_for_signed_in_visitors(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$this->assertSame( 'nonce', $this->render()['restNonce'] );
	}

	/**
	 * Render context carries extra.
	 */
	public function test_render_context_carries_extra(): void {
		Filters\expectApplied( 'aucteeno_listing_extra_query_keys' )->andReturn( array( 'gs_max_price' ) );
		Filters\expectApplied( 'aucteeno_listing_query_args' )->once()->with( Mockery::type( 'array' ), 'items', 'render' )->andReturnFirstArg();

		$context = $this->render();

		$this->assertSame( array( 'gs_max_price' => '500' ), $context['extraQuery'] );
		$this->assertSame( array( 'gs_max_price' => '500' ), $this->args['extra'] );
		$this->assertSame( 'listing', $this->args['context'] );
	}

	/**
	 * No keys no change.
	 */
	public function test_no_keys_no_change(): void {
		$context = $this->render();

		$this->assertArrayNotHasKey( 'extraQuery', $context );
		$this->assertArrayNotHasKey( 'extra', $this->args );
	}

	/**
	 * Listener change reaches the query.
	 */
	public function test_listener_change_reaches_the_query(): void {
		Filters\expectApplied( 'aucteeno_listing_query_args' )->andReturnUsing(
			static fn( $args ) => array_merge( $args, array( 'search' => 'changed' ) )
		);

		$this->render();

		$this->assertSame( 'changed', $this->args['search'] );
	}

	/**
	 * Values are capped and scalar.
	 */
	public function test_values_are_capped_and_scalar(): void {
		Filters\expectApplied( 'aucteeno_listing_extra_query_keys' )->andReturn( array( 'gs_cat', 'gs_tag' ) );
		$_GET = array(
			'gs_cat' => str_repeat( 'é', 300 ),
			'gs_tag' => array( '1' ),
		);

		$this->render();

		$this->assertSame( array( 'gs_cat' => str_repeat( 'é', 200 ) ), $this->args['extra'] );
	}

	/**
	 * Product ids carry no extra.
	 */
	public function test_product_ids_carry_no_extra(): void {
		Filters\expectApplied( 'aucteeno_listing_extra_query_keys' )->andReturn( array( 'gs_max_price' ) );

		$context = $this->render( array( 'productIds' => array( 7 ) ) );

		$this->assertArrayNotHasKey( 'extraQuery', $context );
		$this->assertArrayNotHasKey( 'extra', $this->args );
	}
}
