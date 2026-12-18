<?php
/**
 * Tests for Term_Write_Guard.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Term_Write_Guard;

/**
 * Class Term_Write_Guard_Test
 */
class Term_Write_Guard_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		// Users: 1 admin, 2 Dokan seller.
		Functions\when( 'user_can' )->alias( fn( $user_id, $cap ) => 1 === $user_id && 'manage_woocommerce' === $cap );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function guard(): Term_Write_Guard {
		return new Term_Write_Guard( new Hook_Manager() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function taxonomies(): array {
		return array(
			'category' => array( 'aucteeno-category' ),
			'tag'      => array( 'aucteeno-tag' ),
		);
	}

	/**
	 * @dataProvider taxonomies
	 */
	public function test_Seller_CannotCreateTermsEvenViaTheAssignPath( string $taxonomy ): void {
		Functions\when( 'get_current_user_id' )->justReturn( 2 );
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $value );

		$result = $this->guard()->guard_insert( 'squatted', $taxonomy );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	/**
	 * @dataProvider taxonomies
	 */
	public function test_Administrator_CanCreateTerms( string $taxonomy ): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $value );

		$this->assertSame( 'ok', $this->guard()->guard_insert( 'ok', $taxonomy ) );
	}

	public function test_NoUser_SyncRunningFromCronOrCli_CanCreateTerms(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $value );

		$this->assertSame( 'ok', $this->guard()->guard_insert( 'ok', 'aucteeno-tag' ) );
	}

	public function test_CronWithALowUserLoggedIn_CanCreateTerms(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 2 );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => $value );

		$this->assertSame( 'ok', $this->guard()->guard_insert( 'ok', 'aucteeno-tag' ) );
	}

	public function test_OtherTaxonomies_AreNotTouched(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 2 );

		$this->assertSame( 'Shoes', $this->guard()->guard_insert( 'Shoes', 'product_tag' ) );
	}

	public function test_Filter_CanOptALowUserIn(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 2 );
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => true );

		$this->assertSame( 'ok', $this->guard()->guard_insert( 'ok', 'aucteeno-tag' ) );
	}

	public function test_Init_HooksPreInsertTerm(): void {
		$hooks = array();
		$mock  = $this->createMock( Hook_Manager::class );
		$mock->method( 'register_filter' )->willReturnCallback(
			function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
			}
		);

		( new Term_Write_Guard( $mock ) )->init();

		$this->assertSame( array( 'pre_insert_term' ), $hooks );
	}
}
