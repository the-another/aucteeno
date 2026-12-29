<?php
/**
 * Product API Scope Class
 *
 * Auctions and items are products, so the public product APIs search the whole
 * catalog, which on a large one takes many seconds and holds a database
 * connection throughout. For visitors this limits those APIs to the other
 * products, picked by ID: a "not these types" condition would still make the
 * database check every row.
 *
 * @package Aucteeno
 * @since TBD
 */

declare(strict_types=1);

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Product_Types\Product_Auction;
use The_Another\Plugin\Aucteeno\Product_Types\Product_Item;

/**
 * Class Product_Api_Scope
 */
class Product_Api_Scope {

	/**
	 * Routes that list products through `WP_Query`. Single product routes look
	 * up by key and stay as they are.
	 *
	 * @var string
	 */
	private const LISTING_ROUTES = '#^/(wc/store(/v1)?/products(/collection-data)?|wp/v2/product)/?$#i';

	/**
	 * The listing route that dates its response with a scan of every product.
	 *
	 * @var string
	 */
	private const STORE_LISTING = '#^/wc/store(/v1)?/products/?$#i';

	/**
	 * Hook manager instance.
	 *
	 * @var Hook_Manager
	 */
	private Hook_Manager $hook_manager;

	/**
	 * Requests being answered with the scope on, by object ID.
	 *
	 * @var array<int, true>
	 */
	private array $active = array();

	/**
	 * Allowed product IDs, kept while a request is being answered.
	 *
	 * @var int[]|null
	 */
	private ?array $ids = null;

	/**
	 * Constructor.
	 *
	 * @param Hook_Manager $hook_manager Hook manager instance.
	 */
	public function __construct( Hook_Manager $hook_manager ) {
		$this->hook_manager = $hook_manager;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->hook_manager->register_filter( 'rest_request_before_callbacks', array( $this, 'enter' ), 10, 3 );
		$this->hook_manager->register_filter( 'rest_request_after_callbacks', array( $this, 'leave' ), 10, 3 );
		$this->hook_manager->register_filter( 'rest_post_search_query', array( $this, 'restrict_search' ) );
	}

	/**
	 * Turn the scope on for a product listing request.
	 *
	 * @param mixed  $response Response so far.
	 * @param array  $handler  Route handler.
	 * @param object $request  REST request.
	 * @return mixed The response, unchanged.
	 */
	public function enter( $response, $handler, $request ) {
		$route = (string) $request->get_route();
		if ( ! preg_match( self::LISTING_ROUTES, $route ) || ! $this->applies() ) {
			return $response;
		}

		if ( ! $this->active ) {
			add_action( 'pre_get_posts', array( $this, 'restrict_query' ), 999 );
		}
		$this->active[ spl_object_id( $request ) ] = true;

		if ( preg_match( self::STORE_LISTING, $route ) ) {
			// WooCommerce dates the list with `MAX(post_modified_gmt)` over every
			// product unless this is cached. `add` keeps a date it already has.
			wp_cache_add( 'last_modified', gmdate( 'D, d M Y H:i:s' ) . ' GMT', 'wc_products' );
		}

		return $response;
	}

	/**
	 * Turn the scope off again.
	 *
	 * @param mixed  $response Response.
	 * @param array  $handler  Route handler.
	 * @param object $request  REST request.
	 * @return mixed The response, unchanged.
	 */
	public function leave( $response, $handler, $request ) {
		$key = spl_object_id( $request );
		if ( isset( $this->active[ $key ] ) ) {
			unset( $this->active[ $key ] );
			if ( ! $this->active ) {
				remove_action( 'pre_get_posts', array( $this, 'restrict_query' ), 999 );
				$this->ids = null;
			}
		}

		return $response;
	}

	/**
	 * Limit a product query to the allowed IDs.
	 *
	 * @param \WP_Query $query Query about to run.
	 * @return void
	 */
	public function restrict_query( $query ): void {
		$types = (array) $query->get( 'post_type' );
		if ( ! in_array( 'product', $types, true ) ) {
			return;
		}

		$ids = $this->allowed_ids();
		// SKU and slug lookups ask for variations too.
		if ( $ids && in_array( 'product_variation', $types, true ) ) {
			$ids = array_merge( $ids, $this->variation_ids( $ids ) );
		}

		$query->set( 'post__in', $this->narrow( $ids, $query->get( 'post__in' ), $query->get( 'post__not_in' ) ) );
	}

	/**
	 * Keep auctions and items out of `/wp/v2/search`.
	 *
	 * One query covers every post type there, so a mixed search drops products
	 * altogether; a product-only search is narrowed to the allowed IDs.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function restrict_search( array $args ): array {
		$types = array_values( (array) ( $args['post_type'] ?? array() ) );
		if ( ! in_array( 'product', $types, true ) || ! $this->applies() ) {
			return $args;
		}

		if ( array( 'product' ) !== $types ) {
			$args['post_type'] = array_values( array_diff( $types, array( 'product' ) ) );

			return $args;
		}

		$args['post__in'] = $this->narrow( $this->allowed_ids(), $args['post__in'] ?? array(), $args['post__not_in'] ?? array() );
		$this->ids        = null;

		return $args;
	}

	/**
	 * Narrow a query's IDs to the allowed ones.
	 *
	 * @param int[] $allowed Allowed IDs.
	 * @param mixed $wanted  IDs the query asked for, if any.
	 * @param mixed $unwanted IDs the query left out, if any.
	 * @return int[] Never empty: `WP_Query` ignores an empty `post__in`.
	 */
	private function narrow( array $allowed, $wanted, $unwanted ): array {
		if ( $wanted ) {
			$allowed = array_intersect( array_map( 'intval', (array) $wanted ), $allowed );
		}
		// `WP_Query` ignores `post__not_in` once `post__in` is set.
		if ( $unwanted ) {
			$allowed = array_diff( $allowed, array_map( 'intval', (array) $unwanted ) );
		}

		return $allowed ? array_values( $allowed ) : array( 0 );
	}

	/**
	 * Whether the current visitor gets the scoped APIs.
	 *
	 * @return bool
	 */
	private function applies(): bool {
		return $this->excluded_types() && ! current_user_can( 'edit_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
	}

	/**
	 * Product types kept out of the public product APIs.
	 *
	 * @return string[]
	 */
	private function excluded_types(): array {
		/**
		 * Filters the product types kept out of the public product APIs. Empty
		 * keeps every product.
		 *
		 * @since TBD
		 * @param string[] $types Product type slugs.
		 */
		return (array) apply_filters(
			'aucteeno_product_api_excluded_types',
			array( Product_Auction::PRODUCT_TYPE, Product_Item::PRODUCT_TYPE )
		);
	}

	/**
	 * IDs of the products of every other type, read through the type index.
	 *
	 * @return int[]
	 */
	private function allowed_ids(): array {
		if ( null !== $this->ids ) {
			return $this->ids;
		}

		$excluded = $this->excluded_types();
		$terms    = get_terms(
			array(
				'taxonomy'   => 'product_type',
				'hide_empty' => false,
			)
		);
		$term_ids = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			if ( ! in_array( $term->slug, $excluded, true ) ) {
				$term_ids[] = (int) $term->term_id;
			}
		}

		$ids       = $term_ids ? get_objects_in_term( $term_ids, 'product_type' ) : array();
		$this->ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );

		return $this->ids;
	}

	/**
	 * IDs of the published variations of the given products.
	 *
	 * @param int[] $parents Product IDs.
	 * @return int[]
	 */
	private function variation_ids( array $parents ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'       => 'product_variation',
					'post_status'     => 'publish',
					'post_parent__in' => $parents,
					'fields'          => 'ids',
					'posts_per_page'  => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging.posts_per_page_posts_per_page -- IDs of regular products only.
					'no_found_rows'   => true,
				)
			)
		);
	}
}
