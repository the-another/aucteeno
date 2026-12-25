<?php
/**
 * Tests for the Aucteeno Search block server-side render.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Container;

class Search_Render_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		if ( ! defined( 'AUCTEENO_PLUGIN_DIR' ) ) {
			define( 'AUCTEENO_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
		}

		// Re-stub functions that bootstrap stubs globally; Patchwork restores them
		// after each tearDown() and they throw MissingFunctionExpectations otherwise.
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'esc_attr_e' )->echoArg();
		Functions\when( 'number_format_i18n' )->alias(
			static function ( $n ) {
				return number_format( (float) $n );
			}
		);
		Functions\when( 'rest_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-json/' . $path;
			}
		);
		Functions\when( 'wp_create_nonce' )->justReturn( 'test-nonce' );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		// Serialize every wrapper attribute so tests can assert on presence/absence.
		Functions\when( 'get_block_wrapper_attributes' )->alias(
			static function ( $a = array() ) {
				$out = array();
				foreach ( $a as $key => $value ) {
					$out[] = $key . '="' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ) . '"';
				}
				return implode( ' ', $out );
			}
		);

		$count_provider = Mockery::mock( 'Search_Count_Provider' );
		$count_provider->shouldReceive( 'get_running_upcoming_items_count' )->andReturn( 5289 );

		$block_service = Mockery::mock( 'Search_Block_Service' );
		$block_service->shouldReceive( 'get_page_options' )->andReturn(
			array(
				'perPage' => 25,
				'orderBy' => 'ending_soon',
				'pageUrl' => 'https://example.com/item-search/',
			)
		);

		$container = Container::get_instance();
		$container->set( 'search_count_provider', $count_provider );
		$container->set( 'search_block_service', $block_service );
	}

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Include the block's render.php with the given attributes and capture its output.
	 *
	 * @param array $attributes Block attributes.
	 * @return string Rendered HTML.
	 */
	private function run_render( array $attributes ): string {
		$content = '';
		$block   = (object) array( 'context' => array() );

		ob_start();
		try {
			include dirname( __DIR__, 2 ) . '/blocks/search/render.php';
		} finally {
			$html = ob_get_clean();
		}
		return $html ?? '';
	}

	public function test_defaults_to_disabled_when_the_attribute_is_absent(): void {
		// A block saved before this option existed carries no `disableLiveResults` in its
		// markup, so WordPress fills in block.json's default. render.php must reach the same
		// conclusion on its own — it is also invoked in contexts that bypass that injection
		// (REST preview, WP-CLI warmups).
		$html = $this->run_render( array( 'defaultType' => 'items' ) );

		$this->assertStringContainsString( 'data-disable-live-results="1"', $html );
		$this->assertStringNotContainsString( 'data-rest-nonce', $html );
	}

	public function test_emits_rest_root_and_nonce_when_live_results_explicitly_enabled(): void {
		$html = $this->run_render(
			array(
				'defaultType'        => 'items',
				'disableLiveResults' => false,
			)
		);

		$this->assertStringContainsString( 'data-rest-root=', $html );
		$this->assertStringContainsString( 'data-rest-nonce="test-nonce"', $html );
		$this->assertStringNotContainsString( 'data-disable-live-results', $html );
	}

	public function test_omits_rest_root_and_nonce_when_live_results_disabled(): void {
		$html = $this->run_render(
			array(
				'defaultType'        => 'items',
				'disableLiveResults' => true,
			)
		);

		$this->assertStringContainsString( 'data-disable-live-results="1"', $html );
		$this->assertStringNotContainsString( 'data-rest-nonce', $html );
		$this->assertStringNotContainsString( 'data-rest-root', $html );
	}

	public function test_still_emits_results_page_urls_when_live_results_disabled(): void {
		$html = $this->run_render(
			array(
				'defaultType'        => 'items',
				'disableLiveResults' => true,
			)
		);

		// The redirect target depends on these; they must survive the toggle.
		$this->assertStringContainsString( 'data-items-page-url="https://example.com/item-search/"', $html );
		$this->assertStringContainsString( 'data-auctions-page-url="https://example.com/item-search/"', $html );
	}

	public function test_analytics_flag_is_off_by_default(): void {
		$html = $this->run_render( array( 'defaultType' => 'items' ) );

		$this->assertStringNotContainsString( 'data-analytics', $html );
	}

	public function test_analytics_flag_emitted_when_the_filter_enables_it(): void {
		\Brain\Monkey\Filters\expectApplied( 'aucteeno_analytics_events_enabled' )->andReturn( true );

		$html = $this->run_render( array( 'defaultType' => 'items' ) );

		$this->assertStringContainsString( 'data-analytics="1"', $html );
	}

	/**
	 * Anonymous pages carry no nonce.
	 */
	public function test_no_nonce_for_anonymous_visitors_so_pages_can_be_cached(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$html = $this->run_render( array( 'disableLiveResults' => false ) );

		$this->assertStringContainsString( 'data-rest-root=', $html );
		$this->assertStringNotContainsString( 'data-rest-nonce', $html );
	}

	/**
	 * No fields by default.
	 */
	public function test_no_filter_fields_by_default(): void {
		$html = $this->run_render( array() );

		$this->assertStringNotContainsString( 'data-filter-fields', $html );
	}

	/**
	 * Decode the fields attribute as a browser would.
	 *
	 * @param string $html Rendered block.
	 * @return array Fields.
	 */
	private function fields_in( string $html ): array {
		$this->assertSame( 1, preg_match( '/data-filter-fields="([^"]*)"/', $html, $match ) );
		return json_decode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ), true );
	}

	/**
	 * Valid fields are passed on.
	 */
	public function test_passes_the_valid_fields_and_turns_live_results_on(): void {
		\Brain\Monkey\Filters\expectApplied( 'aucteeno_search_filter_fields' )->andReturn(
			array(
				array(
					'key'     => 'gs_cat',
					'type'    => 'select',
					'label'   => 'Category',
					'types'   => array( 'items', 'bogus' ),
					'options' => array(
						array(
							'value' => 5,
							'label' => 'Trucks &amp; &quot;Trailers&quot; <b>',
						),
						array( 'value' => '6' ),
					),
				),
				array(
					'type'     => 'daterange',
					'label'    => 'Closing',
					'types'    => array( 'items', 'auctions' ),
					'from_key' => 'gs_ends_from',
					'to_key'   => 'gs_ends_to',
				),
				// Invalid: unknown type, reserved key, no options, no types, no label, not a field.
				array(
					'key'   => 'a',
					'type'  => 'radio',
					'label' => 'A',
					'types' => array( 'items' ),
				),
				array(
					'key'   => 'search',
					'type'  => 'number',
					'label' => 'B',
					'types' => array( 'items' ),
				),
				array(
					'key'   => 'c',
					'type'  => 'select',
					'label' => 'C',
					'types' => array( 'items' ),
				),
				array(
					'key'   => 'd',
					'type'  => 'number',
					'label' => 'D',
					'types' => array(),
				),
				array(
					'key'   => 'e',
					'type'  => 'number',
					'types' => array( 'items' ),
				),
				'nope',
			)
		);

		$html = $this->run_render( array( 'disableLiveResults' => true ) );

		$this->assertSame(
			array(
				array(
					'type'    => 'select',
					'label'   => 'Category',
					'types'   => array( 'items' ),
					'key'     => 'gs_cat',
					'options' => array(
						array(
							'value' => '5',
							'label' => 'Trucks & "Trailers" <b>',
						),
					),
				),
				array(
					'type'     => 'daterange',
					'label'    => 'Closing',
					'types'    => array( 'items', 'auctions' ),
					'from_key' => 'gs_ends_from',
					'to_key'   => 'gs_ends_to',
				),
			),
			$this->fields_in( $html )
		);
		$this->assertStringContainsString( 'data-rest-root=', $html );
		$this->assertStringNotContainsString( 'data-disable-live-results', $html );
	}
	public function test_passes_the_empty_label_and_ordering_flag_of_a_select(): void {
		\Brain\Monkey\Filters\expectApplied( 'aucteeno_search_filter_fields' )->andReturn(
			array(
				array(
					'type'        => 'select',
					'key'         => 'order_by',
					'label'       => 'Order by',
					'types'       => array( 'items' ),
					'empty_label' => 'Closing &amp; longest',
					'ordering'    => true,
					'options'     => array( array( 'value' => 'soonest', 'label' => 'Soonest' ) ),
				),
				array(
					'type'        => 'select',
					'key'         => 'b',
					'label'       => 'B',
					'types'       => array( 'items' ),
					'empty_label' => '',
					'ordering'    => 'yes',
					'options'     => array( array( 'value' => 'x', 'label' => 'X' ) ),
				),
			)
		);

		$fields = $this->fields_in( $this->run_render( array() ) );

		self::assertSame( 'Closing & longest', $fields[0]['empty_label'] );
		self::assertTrue( $fields[0]['ordering'] );
		self::assertArrayNotHasKey( 'empty_label', $fields[1] );
		self::assertArrayNotHasKey( 'ordering', $fields[1] );
	}

	public function test_passes_searchable_and_depth_for_selects(): void {
		\Brain\Monkey\Filters\expectApplied( 'aucteeno_search_filter_fields' )->andReturn(
			array(
				array(
					'type'       => 'select',
					'key'        => 'category',
					'label'      => 'Category',
					'types'      => array( 'items' ),
					'searchable' => true,
					'options'    => array(
						array( 'value' => 'farm', 'label' => 'Farm', 'depth' => 0 ),
						array( 'value' => 'balers', 'label' => 'Balers', 'depth' => 1 ),
					),
				),
				array(
					'type'       => 'select',
					'key'        => 'other',
					'label'      => 'Other',
					'types'      => array( 'items' ),
					'searchable' => 'yes',
					'options'    => array( array( 'value' => 'a', 'label' => 'A', 'depth' => 'x' ) ),
				),
			)
		);

		$fields = $this->fields_in( $this->run_render( array() ) );

		self::assertTrue( $fields[0]['searchable'] );
		self::assertArrayNotHasKey( 'depth', $fields[0]['options'][0] );
		self::assertSame( 1, $fields[0]['options'][1]['depth'] );
		self::assertArrayNotHasKey( 'searchable', $fields[1] );
		self::assertArrayNotHasKey( 'depth', $fields[1]['options'][0] );
	}

}
