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
	 * Option recording which set of rules has been flushed.
	 */
	public const FLUSHED_OPTION = 'aucteeno_term_rewrite';

	/**
	 * Bump when a term rewrite slug changes, so the rules are flushed once.
	 */
	public const RULES_VERSION = '1';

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
	 * Flush the rewrite rules once: an update runs no activation hook.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrite_rules(): void {
		if ( self::RULES_VERSION === get_option( self::FLUSHED_OPTION ) ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::FLUSHED_OPTION, self::RULES_VERSION );
	}
}
