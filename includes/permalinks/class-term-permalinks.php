<?php
/**
 * Term Permalinks Class
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Permalinks;

use The_Another\Plugin\Aucteeno\Hook_Manager;

/**
 * Class Term_Permalinks
 *
 * The category and tag archives live at `/c/{term}/` and `/t/{term}/`: plain
 * WordPress rewrites, pagination and feeds included. This class only refreshes
 * the stored rules after an upgrade.
 */
class Term_Permalinks {

	/**
	 * Stored rewrite rules that must exist for `/c/{slug}/` and `/t/{slug}/`.
	 */
	private const REQUIRED_RULES = array( 'c/([^/]+)/?$', 't/([^/]+)/?$' );

	/**
	 * Transient limiting how often the flush runs.
	 */
	private const THROTTLE = 'aucteeno_term_rules_flush';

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
		$this->hook_manager->register_action( 'wp_loaded', array( $this, 'maybe_flush_rewrite_rules' ) );
	}

	/**
	 * Flush when the stored rules lack the term rules: an update runs no
	 * activation hook, and an old container can write the old set back during a
	 * rolling deploy. An empty set is left to WordPress, which rebuilds it.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrite_rules(): void {
		$rules = get_option( 'rewrite_rules' );

		if ( ! is_array( $rules ) || array() === $rules ) {
			return;
		}

		foreach ( self::REQUIRED_RULES as $rule ) {
			if ( ! isset( $rules[ $rule ] ) ) {
				// Never per request, should a filter keep renaming the rules.
				if ( ! get_transient( self::THROTTLE ) ) {
					set_transient( self::THROTTLE, 1, 5 * MINUTE_IN_SECONDS );
					flush_rewrite_rules( false );
				}
				return;
			}
		}
	}
}
