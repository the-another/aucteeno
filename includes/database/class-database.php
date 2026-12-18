<?php
/**
 * Database Management Class
 *
 * Handles database table creation and migrations using WordPress dbDelta.
 *
 * @package Aucteeno
 * @since 1.0.0
 */

namespace The_Another\Plugin\Aucteeno\Database;

/**
 * Class Database
 *
 * Manages database tables using WordPress dbDelta function.
 */
class Database {

	/**
	 * Database version option name.
	 *
	 * @var string
	 */
	private const string DB_VERSION_OPTION = 'aucteeno_db_version';

	/**
	 * Option used as a migration lock.
	 *
	 * @var string
	 */
	private const string MIGRATE_LOCK_OPTION = 'aucteeno_db_migrating';

	/**
	 * Seconds after which a migration lock is considered stale.
	 *
	 * @var int
	 */
	private const int MIGRATE_LOCK_TTL = 300;

	/**
	 * Current database version.
	 *
	 * @var string
	 */
	private const string CURRENT_DB_VERSION = '1.1.0';

	/**
	 * Get database version.
	 *
	 * @return string Database version.
	 */
	public static function get_db_version(): string {
		return get_option( self::DB_VERSION_OPTION, '0.0.0' );
	}

	/**
	 * Update database version.
	 *
	 * @param string $version Version to set.
	 * @return void
	 */
	public static function update_db_version( string $version ): void {
		update_option( self::DB_VERSION_OPTION, $version );
	}

	/**
	 * Check if database needs update.
	 *
	 * @return bool True if update needed.
	 */
	public static function needs_update(): bool {
		return version_compare( self::get_db_version(), self::CURRENT_DB_VERSION, '<' );
	}

	/**
	 * Create or update all tables.
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Create auctions table.
		Database_Auctions::create_table();

		// Create items table.
		Database_Items::create_table();

		// Create category/tag term index table (1.1.0).
		Database_Term_Index::create_table();

		// Update database version.
		self::update_db_version( self::CURRENT_DB_VERSION );
	}

	/**
	 * Run migrations if needed.
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		if ( ! self::needs_update() ) {
			return;
		}

		// add_option() is atomic (unique option_name), so concurrent first requests
		// cannot all run dbDelta; a stale lock from a crashed run expires.
		$locked_at = (int) get_option( self::MIGRATE_LOCK_OPTION, 0 );
		if ( $locked_at > 0 && ( time() - $locked_at ) > self::MIGRATE_LOCK_TTL ) {
			delete_option( self::MIGRATE_LOCK_OPTION );
		}

		if ( ! add_option( self::MIGRATE_LOCK_OPTION, time(), '', false ) ) {
			return;
		}

		try {
			self::create_tables();
		} finally {
			delete_option( self::MIGRATE_LOCK_OPTION );
		}
	}
}
