<?php
/**
 * Term Write Guard Class
 *
 * Stops low-privilege users creating aucteeno-category / aucteeno-tag terms.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Category;
use The_Another\Plugin\Aucteeno\Taxonomies\Taxonomy_Tag;
use WP_Error;

/**
 * Class Term_Write_Guard
 *
 * Core's REST terms controller checks `assign_terms` (not `edit_terms`) when creating a
 * term in a non-hierarchical taxonomy, and `wp_set_post_terms()` creates terms from typed
 * names for anyone who can assign. So the taxonomy capabilities alone do not stop a Dokan
 * seller creating tags. `pre_insert_term` sits under every creation path (REST, admin,
 * product tag box, programmatic), so the check lives there.
 *
 * Programmatic writes by the sync plugin carry no user (cron, WP-CLI) or an administrator,
 * and pass. Anything else that must write terms while a low user is logged in can opt in
 * through the `aucteeno_allow_term_write` filter.
 */
class Term_Write_Guard {

	/**
	 * Hook manager instance.
	 *
	 * @var Hook_Manager
	 */
	private Hook_Manager $hook_manager;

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
		$this->hook_manager->register_filter( 'pre_insert_term', array( $this, 'guard_insert' ), 10, 2 );
	}

	/**
	 * Refuse term creation in the Nexus taxonomies for users who may not manage them.
	 *
	 * @param mixed  $term     Term name (or an earlier WP_Error).
	 * @param string $taxonomy Taxonomy slug.
	 * @return mixed The term, or a WP_Error.
	 */
	public function guard_insert( $term, $taxonomy ) {
		if ( ! in_array( $taxonomy, array( Taxonomy_Category::TAXONOMY, Taxonomy_Tag::TAXONOMY ), true ) ) {
			return $term;
		}

		$user_id = (int) get_current_user_id();

		$allowed = 0 === $user_id
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| user_can( $user_id, 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.

		/**
		 * Filters whether the current request may create a Nexus category or tag term.
		 *
		 * @param bool   $allowed  Whether creation is allowed.
		 * @param string $taxonomy Taxonomy slug.
		 * @param int    $user_id  Current user ID (0 when none).
		 */
		if ( apply_filters( 'aucteeno_allow_term_write', $allowed, $taxonomy, $user_id ) ) {
			return $term;
		}

		return new WP_Error( 'aucteeno_term_forbidden', __( 'You are not allowed to create these terms; they are managed by Nexus.', 'aucteeno' ), array( 'status' => 403 ) );
	}
}
