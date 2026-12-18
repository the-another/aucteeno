<?php
/**
 * Uninstall Class
 *
 * Handles plugin uninstallation tasks.
 *
 * @package Aucteeno
 * @since 1.0.0
 */

namespace The_Another\Plugin\Aucteeno\Installer;

use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Rebuilder;

/**
 * Class Uninstall
 *
 * Handles plugin uninstallation tasks.
 */
class Uninstall {

	/**
	 * Run uninstallation tasks.
	 *
	 * @since 1.0.0
	 */
	public static function run() {
		// The term index is derived data (rebuildable from term_relationships and
		// the HPS tables), so it goes with the plugin. The HPS tables hold the
		// plugin's own records and are left in place.
		Database_Term_Index::drop_table();

		delete_option( Term_Index_Rebuilder::STATE_OPTION );
	}
}
