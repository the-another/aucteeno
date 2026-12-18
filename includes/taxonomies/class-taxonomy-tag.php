<?php
/**
 * Tag Taxonomy Class
 *
 * Registers the flat Nexus tag taxonomy for products.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Taxonomies;

/**
 * Class Taxonomy_Tag
 *
 * Mirrors Nexus tags next to WooCommerce's product_tag, which it never touches.
 * A term's Nexus identity lives in the `aucteeno_agid` term meta.
 */
class Taxonomy_Tag {

	/**
	 * Taxonomy slug.
	 *
	 * @var string
	 */
	public const TAXONOMY = 'aucteeno-tag';

	/**
	 * Term meta key holding the Nexus tag agid.
	 *
	 * @var string
	 */
	public const META_AGID = 'aucteeno_agid';

	/**
	 * Register the taxonomy and its term meta.
	 *
	 * @return void
	 */
	public static function register(): void {
		$labels = array(
			'name'          => _x( 'Tags', 'taxonomy general name', 'aucteeno' ),
			'singular_name' => _x( 'Tag', 'taxonomy singular name', 'aucteeno' ),
			'search_items'  => __( 'Search Tags', 'aucteeno' ),
			'all_items'     => __( 'All Tags', 'aucteeno' ),
			'edit_item'     => __( 'Edit Tag', 'aucteeno' ),
			'update_item'   => __( 'Update Tag', 'aucteeno' ),
			'add_new_item'  => __( 'Add New Tag', 'aucteeno' ),
			'new_item_name' => __( 'New Tag Name', 'aucteeno' ),
			'menu_name'     => __( 'Aucteeno Tags', 'aucteeno' ),
		);

		$args = array(
			'hierarchical'      => false,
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
			self::META_AGID,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
	}
}
