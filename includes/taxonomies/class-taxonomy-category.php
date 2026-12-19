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
	 * URL prefix of the term archives: `/c/{term}/`.
	 *
	 * @var string
	 */
	public const REWRITE_SLUG = 'c';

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
			'rewrite'           => array(
				'slug'       => self::REWRITE_SLUG,
				'with_front' => false,
			),
			'show_in_rest'      => true,
			// Dokan vendors hold manage_categories and edit_posts; the terms mirror Nexus,
			// so only shop managers and admins may change them. Assigning stays open to
			// anyone who can edit products. The sync plugin writes terms programmatically.
			'capabilities'      => array(
				'manage_terms' => 'manage_woocommerce',
				'edit_terms'   => 'manage_woocommerce',
				'delete_terms' => 'manage_woocommerce',
				'assign_terms' => 'edit_products',
			),
		);

		register_taxonomy( self::TAXONOMY, array( 'product' ), $args );

		// Registered exactly like the tag identity meta: string, single, show_in_rest,
		// writable over REST by manage_woocommerce users only. Nothing here blanks it.
		register_term_meta(
			self::TAXONOMY,
			self::META_NEXUS_ID,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( self::class, 'can_edit_identity' ),
			)
		);
	}

	/**
	 * Only shop managers and admins may write the Nexus identity meta, so a low
	 * credential cannot claim another term's Nexus id.
	 *
	 * @param bool   $allowed  Whether the user may edit the meta.
	 * @param string $meta_key Meta key (unused).
	 * @param int    $object_id Term ID (unused).
	 * @param int    $user_id   User ID.
	 * @return bool
	 */
	public static function can_edit_identity( $allowed, $meta_key = '', $object_id = 0, $user_id = 0 ): bool {
		unset( $allowed, $meta_key, $object_id );

		return user_can( (int) $user_id, 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}
}
