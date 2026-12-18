<?php
/**
 * Base class for the opt-in term index database tests.
 *
 * Runs only when AUCTEENO_TEST_MYSQL ("host:port:user:password:database") is set;
 * the schema is created from the plugin's own get_schema() methods, so these tests
 * exercise the real SQL.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Support;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Database\Database_Items;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\Services\Term_Index_Sync;

/**
 * Class Term_Index_Db_Test_Case
 */
abstract class Term_Index_Db_Test_Case extends TestCase {

	protected const CATEGORY = 'aucteeno-category';
	protected const TAG      = 'aucteeno-tag';

	protected Mysqli_Wpdb $db;

	protected Term_Index_Sync $sync;

	/**
	 * Option store for the rebuilder state.
	 *
	 * @var array<string, mixed>
	 */
	protected array $options = array();

	protected function setUp(): void {
		parent::setUp();

		$dsn = getenv( 'AUCTEENO_TEST_MYSQL' );
		if ( ! $dsn ) {
			$this->markTestSkipped( 'Set AUCTEENO_TEST_MYSQL=host:port:user:password:database to run the term index database tests.' );
		}

		Monkey\setUp();

		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'as_get_scheduled_actions' )->justReturn( array( 1 ) );
		Functions\when( 'as_enqueue_async_action' )->justReturn( 1 );

		$GLOBALS['wpdb'] = $this->db = new Mysqli_Wpdb( $dsn );

		$this->createSchema();
		$this->sync = new Term_Index_Sync( new Hook_Manager() );
	}

	protected function tearDown(): void {
		if ( isset( $this->db ) ) {
			Monkey\tearDown();
		}
		parent::tearDown();
	}

	private function createSchema(): void {
		$tables = array( 'wp_posts', 'wp_terms', 'wp_term_taxonomy', 'wp_term_relationships', 'wp_aucteeno_items', 'wp_aucteeno_auctions', 'wp_aucteeno_term_index' );
		$this->db->raw( 'DROP TABLE IF EXISTS ' . implode( ', ', $tables ) );

		$this->db->raw(
			'CREATE TABLE wp_posts (ID bigint unsigned NOT NULL AUTO_INCREMENT, post_title text, post_status varchar(20) NOT NULL DEFAULT "publish", post_type varchar(20) NOT NULL DEFAULT "product", PRIMARY KEY (ID));
			CREATE TABLE wp_terms (term_id bigint unsigned NOT NULL, slug varchar(200) NOT NULL DEFAULT "", PRIMARY KEY (term_id));
			CREATE TABLE wp_term_taxonomy (term_taxonomy_id bigint unsigned NOT NULL, term_id bigint unsigned NOT NULL, taxonomy varchar(32) NOT NULL, parent bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (term_taxonomy_id), UNIQUE KEY term_id_taxonomy (term_id, taxonomy));
			CREATE TABLE wp_term_relationships (object_id bigint unsigned NOT NULL, term_taxonomy_id bigint unsigned NOT NULL, PRIMARY KEY (object_id, term_taxonomy_id), KEY term_taxonomy_id (term_taxonomy_id));'
		);

		$this->db->raw( str_replace( 'PRIMARY KEY  (', 'PRIMARY KEY (', Database_Items::get_schema() ) );
		$this->db->raw( str_replace( 'PRIMARY KEY  (', 'PRIMARY KEY (', Database_Auctions::get_schema() ) );
		$this->db->raw( str_replace( 'PRIMARY KEY  (', 'PRIMARY KEY (', Database_Term_Index::get_schema() ) );

		// The product_type terms the Query_Orderer joins on.
		$this->addTerm( 9001, 'product_type', 0, 'aucteeno-ext-item' );
		$this->addTerm( 9002, 'product_type', 0, 'aucteeno-ext-auction' );
	}

	/**
	 * Insert a term. The term_taxonomy_id is term_id + 100000, so the two are never confused.
	 */
	protected function addTerm( int $term_id, string $taxonomy, int $parent = 0, string $slug = '' ): void {
		$slug = '' !== $slug ? $slug : "term-{$term_id}";
		$this->db->query( $this->db->prepare( 'INSERT INTO wp_terms (term_id, slug) VALUES (%d, %s)', $term_id, $slug ) );
		$this->db->query(
			$this->db->prepare(
				'INSERT INTO wp_term_taxonomy (term_taxonomy_id, term_id, taxonomy, parent) VALUES (%d, %d, %s, %d)',
				$term_id + 100000,
				$term_id,
				$taxonomy,
				$parent
			)
		);
	}

	/**
	 * Insert an item (kind 2) or auction (kind 1) HPS row and the product_type relationship, then fire the HPS hook.
	 *
	 * @param array<string, mixed> $columns Overrides for the HPS columns.
	 */
	protected function addProduct( int $kind, int $id, array $columns = array(), bool $fire_hook = true ): void {
		$columns += array(
			'bidding_status'       => 10,
			'bidding_starts_at'    => 1000,
			'bidding_ends_at'      => 4000000000,
			'user_id'              => 7,
			'location_country'     => 'US',
			'location_subdivision' => 'US:TX',
			'lot_sort_key'         => $id,
			'auction_id'           => 1,
		);

		$this->db->query( $this->db->prepare( 'INSERT INTO wp_posts (ID, post_title) VALUES (%d, %s)', $id, "Product {$id}" ) );
		$this->db->query( $this->db->prepare( 'INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (%d, %d)', $id, ( 2 === $kind ? 9001 : 9002 ) + 100000 ) );

		if ( 2 === $kind ) {
			$this->db->query(
				$this->db->prepare(
					'INSERT INTO wp_aucteeno_items (item_id, auction_id, user_id, bidding_status, bidding_starts_at, bidding_ends_at, lot_sort_key, location_country, location_subdivision) VALUES (%d, %d, %d, %d, %d, %d, %d, %s, %s)',
					$id,
					$columns['auction_id'],
					$columns['user_id'],
					$columns['bidding_status'],
					$columns['bidding_starts_at'],
					$columns['bidding_ends_at'],
					$columns['lot_sort_key'],
					$columns['location_country'],
					$columns['location_subdivision']
				)
			);
		} else {
			$this->db->query(
				$this->db->prepare(
					'INSERT INTO wp_aucteeno_auctions (auction_id, user_id, bidding_status, bidding_starts_at, bidding_ends_at, location_country, location_subdivision) VALUES (%d, %d, %d, %d, %d, %s, %s)',
					$id,
					$columns['user_id'],
					$columns['bidding_status'],
					$columns['bidding_starts_at'],
					$columns['bidding_ends_at'],
					$columns['location_country'],
					$columns['location_subdivision']
				)
			);
		}

		if ( $fire_hook ) {
			$this->sync->on_hps_row_synced( $kind, $id );
		}
	}

	/**
	 * Replace a product's terms in a taxonomy, as wp_set_object_terms would, then fire the hook.
	 *
	 * @param array<int> $term_ids Term IDs.
	 */
	protected function setTerms( int $object_id, string $taxonomy, array $term_ids ): void {
		$this->db->query(
			$this->db->prepare(
				"DELETE tr FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s",
				$object_id,
				$taxonomy
			)
		);
		foreach ( $term_ids as $term_id ) {
			$this->db->query( $this->db->prepare( 'INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (%d, %d)', $object_id, $term_id + 100000 ) );
		}
		$this->sync->on_set_object_terms( $object_id, $term_ids, array(), $taxonomy );
	}

	/**
	 * The index rows of a product, as "term:direct" strings sorted by term.
	 *
	 * @return array<int, string>
	 */
	protected function rowsOf( int $object_id ): array {
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT term_id, is_direct FROM wp_aucteeno_term_index WHERE object_id = %d ORDER BY term_id', $object_id ) );

		return array_map( fn( $row ) => $row['term_id'] . ':' . $row['is_direct'], $rows );
	}

	/**
	 * Every index row, normalised for comparison.
	 *
	 * @return array<int, array<string, string>>
	 */
	protected function snapshot(): array {
		return $this->db->get_results( 'SELECT * FROM wp_aucteeno_term_index ORDER BY term_id, object_kind, object_id' );
	}
}
