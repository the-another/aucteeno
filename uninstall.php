<?php
/**
 * Fired when the plugin is deleted from the WordPress admin.
 *
 * @package Aucteeno
 * @since TBD
 */

use The_Another\Plugin\Aucteeno\Installer\Uninstall;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload.php';

Uninstall::run();
