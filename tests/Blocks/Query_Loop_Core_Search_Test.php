<?php
/**
 * The Query Loop block on a WordPress search page.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Container;

/**
 * A core search page lists what the search found, not auctions or items.
 */
class Query_Loop_Core_Search_Test extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_search' )->justReturn( true );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( '' );
		Functions\when( 'get_block_wrapper_attributes' )->alias( fn( $attrs ) => 'class="' . $attrs['class'] . '"' );
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( Container::class, 'instance' ) )->setValue( null, null );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_no_listing_is_queried_and_the_search_results_are_shown(): void {
		$this->assertSame( '<div class="has-global-padding is-layout-constrained"><ul>found</ul></div>', $this->render( array(), 1 ) );
	}

	/** A featured list with nothing featured must not repeat the results, or list lots. */
	public function test_an_empty_id_list_renders_nothing(): void {
		$this->assertSame( '', $this->render( array( 'productIds' => array() ), 0 ) );
	}

	private function render( array $context, int $results ): string {
		$scope = Mockery::mock();
		$scope->shouldReceive( 'replaces_listing' )->once()->with( 'items' )->andReturn( true );
		$scope->shouldReceive( 'search_results_html' )->times( $results )->andReturn( '<ul>found</ul>' );
		$database = Mockery::mock();
		$database->shouldReceive( 'query_for_listing' )->never();
		Container::get_instance()->set( 'product_search_scope', $scope );
		Container::get_instance()->set( 'database_items', $database );

		$attributes = array( 'queryType' => 'items' );
		$block      = (object) array(
			'context'      => $context,
			'inner_blocks' => array(),
		);

		ob_start();
		include dirname( __DIR__, 2 ) . '/blocks/query-loop/render.php';

		return ob_get_clean();
	}
}
