<?php
/**
 * Nexus Term Service Class
 *
 * Creates and updates aucteeno-category / aucteeno-tag terms by Nexus identity.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag;
use WP_Error;

/**
 * Class Nexus_Term_Service
 *
 * Optional convenience for the sync plugin: the Nexus id (categories) or agid
 * (tags), not the slug, is the key, so a rename updates the existing term.
 * Assignment is left to core: `wp_set_object_terms( $id, $term_ids, $taxonomy )`
 * keeps the term index current through core term hooks. Nothing here touches
 * WooCommerce's product_cat or product_tag.
 */
class Nexus_Term_Service {

	/**
	 * Find a category term by its Nexus id.
	 *
	 * @param string|int $nexus_id Nexus category id.
	 * @return int Term ID, 0 when none.
	 */
	public static function find_category_id( $nexus_id ): int {
		return self::find_term_id( Taxonomy_Category::TAXONOMY, Taxonomy_Category::META_NEXUS_ID, (string) $nexus_id );
	}

	/**
	 * Find a tag term by its Nexus agid.
	 *
	 * @param string|int $agid Nexus tag agid.
	 * @return int Term ID, 0 when none.
	 */
	public static function find_tag_id( $agid ): int {
		return self::find_term_id( Taxonomy_Tag::TAXONOMY, Taxonomy_Tag::META_AGID, (string) $agid );
	}

	/**
	 * Create or update a category by Nexus id.
	 *
	 * Categories have two levels: a child's parent must itself be a root.
	 *
	 * @param string|int      $nexus_id        Nexus category id.
	 * @param string          $slug            Slug (Nexus `name`).
	 * @param string          $label           Display name (Nexus `label`).
	 * @param string|int|null $parent_nexus_id Nexus id of the parent category, null for a root.
	 * @return int|WP_Error Term ID.
	 */
	public static function upsert_category( $nexus_id, string $slug, string $label, $parent_nexus_id = null ) {
		$parent_id = 0;

		if ( null !== $parent_nexus_id && '' !== (string) $parent_nexus_id && '0' !== (string) $parent_nexus_id ) {
			$parent_id = self::find_category_id( $parent_nexus_id );
			if ( 0 === $parent_id ) {
				return new WP_Error( 'aucteeno_parent_category_missing', 'The parent category has not been created yet.' );
			}

			$parent_term = get_term( $parent_id, Taxonomy_Category::TAXONOMY );
			if ( $parent_term && ! is_wp_error( $parent_term ) && (int) $parent_term->parent > 0 ) {
				return new WP_Error( 'aucteeno_category_depth', 'Categories have two levels; the parent must be a root category.' );
			}
		}

		return self::upsert(
			Taxonomy_Category::TAXONOMY,
			Taxonomy_Category::META_NEXUS_ID,
			(string) $nexus_id,
			$slug,
			$label,
			$parent_id
		);
	}

	/**
	 * Create or update a tag by Nexus agid.
	 *
	 * @param string|int $agid  Nexus tag agid.
	 * @param string     $slug  Slug.
	 * @param string     $label Display name.
	 * @return int|WP_Error Term ID.
	 */
	public static function upsert_tag( $agid, string $slug, string $label ) {
		return self::upsert( Taxonomy_Tag::TAXONOMY, Taxonomy_Tag::META_AGID, (string) $agid, $slug, $label, 0 );
	}

	/**
	 * Find the terms carrying a Nexus identity, lowest term ID first.
	 *
	 * Two rows are enough to tell a clash from a hit.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $meta_key Identity meta key.
	 * @param string $identity Identity value.
	 * @return array<int> Up to two term IDs.
	 */
	private static function find_term_ids( string $taxonomy, string $meta_key, string $identity ): array {
		if ( '' === $identity ) {
			return array();
		}

		$term_ids = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 2,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed term meta lookup on a small taxonomy.
					array(
						'key'   => $meta_key,
						'value' => $identity,
					),
				),
			)
		);

		if ( is_wp_error( $term_ids ) || empty( $term_ids ) ) {
			return array();
		}

		return array_map( 'intval', array_values( $term_ids ) );
	}

	/**
	 * Find a term by its Nexus identity meta (the lowest term ID when several carry it).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $meta_key Identity meta key.
	 * @param string $identity Identity value.
	 * @return int Term ID, 0 when none.
	 */
	private static function find_term_id( string $taxonomy, string $meta_key, string $identity ): int {
		$term_ids = self::find_term_ids( $taxonomy, $meta_key, $identity );

		return empty( $term_ids ) ? 0 : $term_ids[0];
	}

	/**
	 * Create or update one term.
	 *
	 * @param string $taxonomy  Taxonomy slug.
	 * @param string $meta_key  Identity meta key.
	 * @param string $identity  Identity value.
	 * @param string $slug      Slug.
	 * @param string $label     Display name.
	 * @param int    $parent_id Parent term ID, 0 for none.
	 * @return int|WP_Error Term ID.
	 */
	private static function upsert( string $taxonomy, string $meta_key, string $identity, string $slug, string $label, int $parent_id ) {
		$args = array(
			'slug'   => sanitize_title( $slug ),
			'parent' => $parent_id,
		);

		$found = self::find_term_ids( $taxonomy, $meta_key, $identity );

		if ( count( $found ) > 1 ) {
			// Two terms claim one Nexus identity: refuse to guess which is real.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf( 'Terms %d and %d both carry %s=%s in %s; not syncing it.', $found[0], $found[1], $meta_key, $identity, $taxonomy ),
					array( 'source' => 'aucteeno-term-index' )
				);
			}

			return new WP_Error( 'aucteeno_duplicate_nexus_identity', 'More than one term carries this Nexus identity.' );
		}

		$term_id = $found[0] ?? 0;

		if ( $term_id > 0 ) {
			$args['name'] = $label;
			$result       = wp_update_term( $term_id, $taxonomy, $args );
		} else {
			$result = wp_insert_term( $label, $taxonomy, $args );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$term_id = (int) $result['term_id'];
		update_term_meta( $term_id, $meta_key, $identity );

		return $term_id;
	}
}
