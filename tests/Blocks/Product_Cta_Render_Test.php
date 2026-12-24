<?php
namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;

class Product_Cta_Render_Test extends TestCase {

	/**
	 * The WC_Product mock to be returned by wc_get_product.
	 *
	 * @var \WC_Product|false
	 */
	private $current_product = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		if ( ! defined( 'AUCTEENO_PLUGIN_DIR' ) ) {
			define( 'AUCTEENO_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
		}

		// Re-stub functions that bootstrap stubbed globally; after each tearDown()
		// Patchwork restores them and they throw MissingFunctionExpectations without re-stub.
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_singular' )->justReturn( false );

		// WP escaping / URL helpers — not defined by bootstrap or Brain\Monkey helpers.
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'get_block_wrapper_attributes' )->alias(
			static function ( $a = array() ) {
				return 'class="' . ( $a['class'] ?? '' ) . '"';
			}
		);

		// wc_get_product: re-stub per test via $this->current_product.
		$self = $this;
		Functions\when( 'wc_get_product' )->alias(
			static function ( $id ) use ( $self ) {
				return $self->current_product;
			}
		);
	}

	protected function tearDown(): void {
		$this->current_product = false;
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_render( array $attributes, $product, array $block_context = array() ): string {
		$this->current_product = $product;
		$block                 = (object) array( 'context' => $block_context );

		ob_start();
		try {
			include dirname( __DIR__, 2 ) . '/blocks/product-cta/render.php';
		} finally {
			$html = ob_get_clean();
		}
		return $html ?? '';
	}

	public function test_renders_bidding_button_through_renderer(): void {
		$product = Mockery::mock( \WC_Product::class );
		$product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-item' );
		$product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
		$product->shouldReceive( 'get_id' )->andReturn( 1 );

		$html = $this->run_render(
			array(
				'showBiddingButton' => true,
				'biddingButtonText' => 'Bid Now',
				'biddingButtonIcon' => 'none',
				'layout'            => 'horizontal',
				'buttonAlignment'   => 'center',
			),
			$product,
			array( 'aucteeno/item' => array( 'id' => 1 ) )
		);

		$this->assertStringContainsString( 'is-layout-horizontal', $html );
		$this->assertStringContainsString( 'wp-block-aucteeno-product-cta__buttons', $html );
		$this->assertStringContainsString( 'wp-block-aucteeno-product-cta__button is-bidding', $html );
		$this->assertStringContainsString( 'Bid Now', $html );
	}

	public function test_returns_empty_when_bidding_hidden_and_filter_empty(): void {
		$product = Mockery::mock( \WC_Product::class );
		$product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-item' );
		$product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
		$product->shouldReceive( 'get_id' )->andReturn( 1 );

		$html = $this->run_render(
			array(
				'showBiddingButton'  => false,
				'showWishlistButton' => false,
				'biddingButtonText'  => 'Bid Now',
				'biddingButtonIcon'  => 'none',
				'layout'             => 'horizontal',
				'buttonAlignment'    => 'center',
			),
			$product,
			array( 'aucteeno/item' => array( 'id' => 1 ) )
		);

		$this->assertSame( '', $html );
	}

    public function test_bidding_form_has_no_tracking_attributes_by_default(): void {
        $product = Mockery::mock( \WC_Product::class );
        $product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-auction' );
        $product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
        $product->shouldReceive( 'get_id' )->andReturn( 1 );

        $html = $this->run_render(
            array( 'showBiddingButton' => true, 'showWishlistButton' => false ),
            $product,
            array( 'aucteeno/item' => array( 'id' => 1 ) )
        );

        $this->assertStringContainsString( 'wp-block-aucteeno-product-cta__form', $html, 'the bidding form still renders' );
        $this->assertStringNotContainsString( 'data-aucteeno-outbound', $html );
        $this->assertStringNotContainsString( 'data-link-kind', $html );
    }

    public function test_bidding_form_carries_outbound_tracking_attributes(): void {
        \Brain\Monkey\Filters\expectApplied( 'aucteeno_analytics_events_enabled' )->andReturn( true );
        $product = Mockery::mock( \WC_Product::class );
        $product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-auction' );
        $product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
        $product->shouldReceive( 'get_id' )->andReturn( 1 );

        $html = $this->run_render(
            array( 'showBiddingButton' => true, 'showWishlistButton' => false ),
            $product,
            array( 'aucteeno/item' => array( 'id' => 1 ) )
        );

        $this->assertMatchesRegularExpression( '/<form [^>]*data-aucteeno-outbound="1"/', $html );
        $this->assertStringContainsString( 'data-link-kind="auction"', $html );
        $this->assertStringNotContainsString( 'data-item-id', $html, 'empty ids are not rendered' );
    }

    public function test_tracking_filter_fills_listing_ids(): void {
        $product = Mockery::mock( \WC_Product::class );
        $product->shouldReceive( 'get_type' )->andReturn( 'aucteeno-ext-item' );
        $product->shouldReceive( 'get_product_url' )->andReturn( 'https://example.com/p/1' );
        $product->shouldReceive( 'get_id' )->andReturn( 1 );

        \Brain\Monkey\Filters\expectApplied( 'aucteeno_analytics_events_enabled' )->andReturn( true );
        \Brain\Monkey\Filters\expectApplied( 'aucteeno_product_cta_tracking_data' )
            ->once()
            ->andReturnUsing(
                static function ( array $data ) {
                    $data['seller_id']   = 'S1';
                    $data['seller_name'] = 'Purple "Wave"';
                    $data['auction_id']  = 'C1';
                    $data['item_id']     = 'I1';
                    return $data;
                }
            );

        $html = $this->run_render(
            array( 'showBiddingButton' => true, 'showWishlistButton' => false ),
            $product,
            array( 'aucteeno/item' => array( 'id' => 1 ) )
        );

        $this->assertStringContainsString( 'data-link-kind="lot"', $html );
        $this->assertStringContainsString( 'data-seller-id="S1"', $html );
        $this->assertStringContainsString( 'data-auction-id="C1"', $html );
        $this->assertStringContainsString( 'data-item-id="I1"', $html );
    }
}
