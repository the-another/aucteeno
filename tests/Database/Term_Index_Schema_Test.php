<?php
/**
 * Unit tests for the term index schema, versioning and uninstaller.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Installer\Uninstall;

/**
 * Class Term_Index_Schema_Test
 */
class Term_Index_Schema_Test extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function wpdb_spy(): object {
		$wpdb         = new class() {
			public string $prefix = 'wp_';
			public array $queries = array();

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}

			public function query( string $sql ) {
				$this->queries[] = $sql;
				return 0;
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	public function test_Schema_HasTheDbDeltaShapeAndTheDesignedKeys(): void {
		$this->wpdb_spy();

		$sql = Database_Term_Index::get_schema();

		$this->assertStringStartsWith( 'CREATE TABLE wp_aucteeno_term_index (', $sql );
		$this->assertStringContainsString( 'PRIMARY KEY  (term_id, object_kind, object_id)', $sql, 'dbDelta needs two spaces after PRIMARY KEY.' );
		foreach ( array( 'idx_object', 'idx_term_running', 'idx_term_upcoming', 'idx_term_active', 'idx_term_location' ) as $key ) {
			$this->assertStringContainsString( "KEY {$key} (", $sql );
		}
		$this->assertStringContainsString( 'KEY idx_term_running (term_id, object_kind, bidding_status, bidding_ends_at, lot_sort_key, object_id)', $sql );
	}

	public function test_DbVersion_IsBumpedPastTheHpsOnlyVersionSoExistingSitesCreateTheTable(): void {
		$this->assertTrue( version_compare( '1.0.0', ( new \ReflectionClassConstant( Database::class, 'CURRENT_DB_VERSION' ) )->getValue(), '<' ), 'The table ships with a version bump so existing sites upgrade.' );
	}

	public function test_Uninstall_DropsTheTermIndexAndForgetsRebuildState(): void {
		$wpdb    = $this->wpdb_spy();
		$deleted = array();
		Functions\when( 'delete_option' )->alias(
			function ( $name ) use ( &$deleted ) {
				$deleted[] = $name;
			}
		);

		Uninstall::run();

		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_aucteeno_term_index' ), $wpdb->queries );
		$this->assertSame( array( 'aucteeno_term_index_rebuild_state' ), $deleted );
	}
}
