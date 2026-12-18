<?php
/**
 * Security tests: who may change Nexus-mirrored terms and their identity meta.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Taxonomies;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Services\Nexus_Term_Service;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag;

/**
 * Class Nexus_Taxonomy_Security_Test
 */
class Nexus_Taxonomy_Security_Test extends TestCase {

	/**
	 * Capabilities per role, as WordPress, WooCommerce and Dokan grant them.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const ROLES = array(
		'customer'     => array( 'read' ),
		'contributor'  => array( 'read', 'edit_posts' ),
		'seller'       => array( 'read', 'edit_posts', 'manage_categories', 'edit_products', 'dokan_add_product' ),
		'shop_manager' => array( 'read', 'edit_posts', 'manage_categories', 'edit_products', 'manage_woocommerce' ),
		'administrator' => array( 'read', 'edit_posts', 'manage_categories', 'edit_products', 'manage_woocommerce' ),
	);

	/** @var array<string, array<string, mixed>> Registered taxonomy args by slug. */
	private array $args = array();

	/** @var array<int, array<string, mixed>> Registered term meta args. */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '_x' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'register_taxonomy' )->alias(
			function ( $taxonomy, $types, $args ) {
				$this->args[ $taxonomy ] = $args;
			}
		);
		Functions\when( 'register_term_meta' )->alias(
			function ( $taxonomy, $key, $args ) {
				$this->meta[ $key ] = $args;
			}
		);
		Taxonomy_Category::register();
		Taxonomy_Tag::register();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function roleCan( string $role, string $capability ): bool {
		return in_array( $capability, self::ROLES[ $role ], true );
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
	public function test_LowRolesCannotCreateEditOrDeleteTerms( string $taxonomy ): void {
		$caps = $this->args[ $taxonomy ]['capabilities'];

		foreach ( array( 'customer', 'contributor', 'seller' ) as $role ) {
			foreach ( array( 'manage_terms', 'edit_terms', 'delete_terms' ) as $term_cap ) {
				$this->assertFalse( $this->roleCan( $role, $caps[ $term_cap ] ), "{$role} must not hold {$term_cap}" );
			}
		}
	}

	/**
	 * @dataProvider taxonomies
	 */
	public function test_ShopManagerAndAdminCanManageTerms( string $taxonomy ): void {
		$caps = $this->args[ $taxonomy ]['capabilities'];

		foreach ( array( 'shop_manager', 'administrator' ) as $role ) {
			foreach ( array( 'manage_terms', 'edit_terms', 'delete_terms' ) as $term_cap ) {
				$this->assertTrue( $this->roleCan( $role, $caps[ $term_cap ] ) );
			}
		}
	}

	/**
	 * @dataProvider taxonomies
	 */
	public function test_AssigningStillWorksForAnyoneWhoCanEditProducts( string $taxonomy ): void {
		$assign = $this->args[ $taxonomy ]['capabilities']['assign_terms'];

		$this->assertSame( 'edit_products', $assign );
		$this->assertTrue( $this->roleCan( 'seller', $assign ) );
		$this->assertFalse( $this->roleCan( 'customer', $assign ) );
	}

	public function test_IdentityMeta_IsGuardedAndSanitized(): void {
		foreach ( array( 'aucteeno_nexus_id', 'aucteeno_agid' ) as $key ) {
			$this->assertSame( 'sanitize_text_field', $this->meta[ $key ]['sanitize_callback'] );
			$this->assertIsCallable( $this->meta[ $key ]['auth_callback'] );
		}

		Functions\when( 'user_can' )->alias( fn( $user_id, $cap ) => 1 === $user_id && 'manage_woocommerce' === $cap );

		$callback = $this->meta['aucteeno_nexus_id']['auth_callback'];
		$this->assertTrue( $callback( false, 'aucteeno_nexus_id', 5, 1 ) );
		$this->assertFalse( $callback( true, 'aucteeno_nexus_id', 5, 2 ), 'A seller cannot claim a Nexus id.' );
		$this->assertFalse( Taxonomy_Tag::can_edit_identity( true, 'aucteeno_agid', 5, 2 ) );
	}

	public function test_IdentityMeta_BothKeysAreRegisteredIdenticallyForRest(): void {
		$this->assertSame( $this->meta['aucteeno_agid']['type'], $this->meta['aucteeno_nexus_id']['type'] );
		$this->assertSame( 'string', $this->meta['aucteeno_nexus_id']['type'] );
		$this->assertTrue( $this->meta['aucteeno_nexus_id']['single'] );
		$this->assertTrue( $this->meta['aucteeno_nexus_id']['show_in_rest'] );
		$this->assertSame( $this->meta['aucteeno_agid']['auth_callback'][1], $this->meta['aucteeno_nexus_id']['auth_callback'][1] );
	}

	public function test_FindCategoryId_QueriesDeterministicallyAndReturnsTheLowestId(): void {
		$query = array();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_terms' )->alias(
			function ( $args ) use ( &$query ) {
				$query = $args;
				return array( '12', '40' );
			}
		);

		$this->assertSame( 12, Nexus_Term_Service::find_category_id( 'n-1' ) );
		$this->assertSame( 'term_id', $query['orderby'] );
		$this->assertSame( 'ASC', $query['order'] );
	}

	public function test_Upsert_WhenTwoTermsClaimTheSameIdentity_RefusesInsteadOfGuessing(): void {
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'sanitize_title' )->returnArg();
		Functions\when( 'get_terms' )->justReturn( array( 12, 40 ) );
		// Other tests may already have defined wc_get_logger (function_exists is order dependent), so stub it.
		Functions\when( 'wc_get_logger' )->justReturn(
			new class() {
				public function error( $message, $context = array() ): void {}
			}
		);
		Functions\expect( 'wp_update_term' )->never();
		Functions\expect( 'wp_insert_term' )->never();

		$result = Nexus_Term_Service::upsert_tag( 'agid-9', 'slug', 'Label' );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}
}
