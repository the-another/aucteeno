<?php
/**
 * Category Taxonomy Class
 *
 * Registers the hierarchical Nexus category taxonomy for products.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Taxonomies;

/**
 * Class Taxonomy_Category
 *
 * Mirrors Nexus categories (two levels: root, child) next to WooCommerce's
 * product_cat, which it never touches. A term's Nexus identity lives in the
 * `aucteeno_nexus_id` term meta, so a rename in Nexus updates the existing term.
 */
class Taxonomy_Category {

	/**
	 * Taxonomy slug.
	 *
	 * @var string
	 */
	public const TAXONOMY = 'aucteeno-category';

	/**
	 * Term meta key holding the Nexus category id.
	 *
	 * @var string
	 */
	public const META_NEXUS_ID = 'aucteeno_nexus_id';

	/**
	 * Register the taxonomy and its term meta.
	 *
	 * @return void
	 */
	public static function register(): void {
		$labels = array(
			'name'              => _x( 'Categories', 'taxonomy general name', 'aucteeno' ),
			'singular_name'     => _x( 'Category', 'taxonomy singular name', 'aucteeno' ),
			'search_items'      => __( 'Search Categories', 'aucteeno' ),
			'all_items'         => __( 'All Categories', 'aucteeno' ),
			'parent_item'       => __( 'Parent Category', 'aucteeno' ),
			'parent_item_colon' => __( 'Parent Category:', 'aucteeno' ),
			'edit_item'         => __( 'Edit Category', 'aucteeno' ),
			'update_item'       => __( 'Update Category', 'aucteeno' ),
			'add_new_item'      => __( 'Add New Category', 'aucteeno' ),
			'new_item_name'     => __( 'New Category Name', 'aucteeno' ),
			'menu_name'         => __( 'Aucteeno Categories', 'aucteeno' ),
		);

		$args = array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_admin_column' => false,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => self::TAXONOMY ),
			'show_in_rest'      => true,
		);

		register_taxonomy( self::TAXONOMY, array( 'product' ), $args );

		register_term_meta(
			self::TAXONOMY,
			self::META_NEXUS_ID,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
	}
}
