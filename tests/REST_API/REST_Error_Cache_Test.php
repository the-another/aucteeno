<?php
/**
 * Tests for the cache headers of REST error responses.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\REST_API;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\REST_API\REST_Controller;

/**
 * Error responses of the plugin's routes are never cached.
 */
class REST_Error_Cache_Test extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_get_nocache_headers' )->justReturn(
			array(
				'Cache-Control' => 'no-cache',
				'Last-Modified' => false,
			)
		);
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run the filter.
	 *
	 * @param string $route  Request route.
	 * @param int    $status Response status.
	 * @return array Headers set on the response.
	 */
	private function filtered_headers( string $route, int $status ): array {
		$headers  = array();
		$request  = Mockery::mock( 'WP_REST_Request' );
		$response = Mockery::mock( 'WP_REST_Response' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$response->shouldReceive( 'get_status' )->andReturn( $status );
		$response->shouldReceive( 'header' )->andReturnUsing(
			static function ( $name, $value ) use ( &$headers ) {
				$headers[ $name ] = $value;
			}
		);

		$this->assertSame( $response, ( new REST_Controller() )->prevent_error_caching( $response, null, $request ) );

		return $headers;
	}

	/**
	 * Error responses carry no-cache headers.
	 */
	public function test_error_responses_are_not_cacheable(): void {
		Functions\expect( 'nocache_headers' )->once();
		Actions\expectDone( 'litespeed_control_set_nocache' )->once();

		$this->assertSame(
			array(
				'Cache-Control'             => 'no-cache',
				'X-LiteSpeed-Cache-Control' => 'no-cache',
			),
			$this->filtered_headers( '/aucteeno/v1/items', 403 )
		);
	}

	/**
	 * Responses left alone.
	 *
	 * @return array
	 */
	public static function untouched(): array {
		return array(
			'success'       => array( '/aucteeno/v1/items', 200 ),
			'other plugin'  => array( '/wp/v2/posts', 403 ),
			'longer prefix' => array( '/aucteeno/v10/items', 403 ),
		);
	}

	/**
	 * Success responses and other routes keep their headers.
	 *
	 * @param string $route  Request route.
	 * @param int    $status Response status.
	 */
	#[DataProvider( 'untouched' )]
	public function test_other_responses_are_left_alone( string $route, int $status ): void {
		Functions\expect( 'nocache_headers' )->never();
		Actions\expectDone( 'litespeed_control_set_nocache' )->never();

		$this->assertSame( array(), $this->filtered_headers( $route, $status ) );
	}
}
