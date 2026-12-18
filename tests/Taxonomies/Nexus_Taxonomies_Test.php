<?php
/**
 * Tests for the aucteeno-category and aucteeno-tag taxonomies.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Taxonomies;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag;

/**
 * Class Nexus_Taxonomies_Test
 */
class Nexus_Taxonomies_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '_x' )->returnArg();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_Category_Register_IsHierarchicalOnProductWithNexusIdMeta(): void {
		$registered = array();
		Functions\when( 'register_taxonomy' )->alias(
			function ( $taxonomy, $object_type, $args ) use ( &$registered ) {
				$registered = compact( 'taxonomy', 'object_type', 'args' );
			}
		);
		$meta = array();
		Functions\when( 'register_term_meta' )->alias(
			function ( $taxonomy, $key ) use ( &$meta ) {
				$meta[] = array( $taxonomy, $key );
			}
		);

		Taxonomy_Category::register();

		$this->assertSame( 'aucteeno-category', $registered['taxonomy'] );
		$this->assertSame( array( 'product' ), $registered['object_type'] );
		$this->assertTrue( $registered['args']['hierarchical'] );
		$this->assertSame( array( array( 'aucteeno-category', 'aucteeno_nexus_id' ) ), $meta );
	}

	public function test_Tag_Register_IsFlatOnProductWithAgidMeta(): void {
		$registered = array();
		Functions\when( 'register_taxonomy' )->alias(
			function ( $taxonomy, $object_type, $args ) use ( &$registered ) {
				$registered = compact( 'taxonomy', 'object_type', 'args' );
			}
		);
		$meta = array();
		Functions\when( 'register_term_meta' )->alias(
			function ( $taxonomy, $key ) use ( &$meta ) {
				$meta[] = array( $taxonomy, $key );
			}
		);

		Taxonomy_Tag::register();

		$this->assertSame( 'aucteeno-tag', $registered['taxonomy'] );
		$this->assertSame( array( 'product' ), $registered['object_type'] );
		$this->assertFalse( $registered['args']['hierarchical'] );
		$this->assertSame( array( array( 'aucteeno-tag', 'aucteeno_agid' ) ), $meta );
	}

	public function test_Register_NeverTouchesWooCommerceTaxonomies(): void {
		$taxonomies = array();
		Functions\when( 'register_taxonomy' )->alias(
			function ( $taxonomy ) use ( &$taxonomies ) {
				$taxonomies[] = $taxonomy;
			}
		);
		Functions\when( 'register_term_meta' )->justReturn( true );

		Taxonomy_Category::register();
		Taxonomy_Tag::register();

		$this->assertNotContains( 'product_cat', $taxonomies );
		$this->assertNotContains( 'product_tag', $taxonomies );
	}
}
