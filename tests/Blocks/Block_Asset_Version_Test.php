<?php
/**
 * Block asset version Tests
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Blocks;

use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Blocks;

/**
 * Tests that block stylesheets carry the plugin version.
 *
 * @package Aucteeno
 */
class Block_Asset_Version_Test extends TestCase {

	/**
	 * An Aucteeno block takes the plugin version, so an update changes the stylesheet URL.
	 *
	 * @return void
	 */
	public function test_aucteeno_block_takes_plugin_version(): void {
		if ( ! defined( 'AUCTEENO_VERSION' ) ) {
			define( 'AUCTEENO_VERSION', '9.9.9' );
		}

		$metadata = Blocks::version_block_assets( array( 'name' => 'aucteeno/search' ) );

		$this->assertSame( AUCTEENO_VERSION, $metadata['version'] );
	}

	/**
	 * Other blocks are left alone.
	 *
	 * @return void
	 */
	public function test_other_blocks_are_untouched(): void {
		$metadata = array( 'name' => 'core/paragraph' );

		$this->assertSame( $metadata, Blocks::version_block_assets( $metadata ) );
	}
}
