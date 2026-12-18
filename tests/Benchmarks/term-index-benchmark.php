<?php
/**
 * Term index benchmark: "running lots in category X, ordered by ends_at, page 1".
 *
 * Usage: AUCTEENO_TEST_MYSQL=host:port:user:pass:db php tests/Benchmarks/term-index-benchmark.php [products=300000]
 *
 * Seeds a throwaway dataset (drops and recreates the wp_* tables of the target
 * database), builds the term index with the production rebuild path, then times
 * three queries and prints their EXPLAIN:
 *   A. core tax_query shape: posts JOIN term_relationships (category + children) JOIN HPS, grouped, ordered.
 *   B. the Query_Orderer SQL with the category clause resolved against the index.
 *
 * @package Aucteeno
 */

use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Database\Database_Items;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Query_Orderer;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Writer;
use The_Another\Plugin\Aucteeno\Tests\Support\Mysqli_Wpdb;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/Support/Mysqli_Wpdb.php';

define( 'ABSPATH', '/tmp/' );
define( 'MINUTE_IN_SECONDS', 60 );

function is_admin() { return false; }
function wp_cache_get() { return false; }
function wp_cache_set() { return true; }
function absint( $value ) { return abs( (int) $value ); }
class WC_Product { public function get_id() { return 0; } }
class WC_Product_External extends WC_Product {}
class WC_Data_Store_WP {}
class WP_Query {
	public array $vars = array();
	public function get( $key ) { return $this->vars[ $key ] ?? null; }
	public function set( $key, $value ) { $this->vars[ $key ] = $value; }
	public function is_singular() { return false; }
}

$products = (int) ( $argv[1] ?? 300000 );
$dsn      = getenv( 'AUCTEENO_TEST_MYSQL' );
if ( ! $dsn ) {
	fwrite( STDERR, "Set AUCTEENO_TEST_MYSQL.\n" );
	exit( 1 );
}

$db              = new Mysqli_Wpdb( $dsn );
$GLOBALS['wpdb'] = $db;

$db->raw( 'DROP TABLE IF EXISTS wp_posts, wp_terms, wp_term_taxonomy, wp_term_relationships, wp_aucteeno_items, wp_aucteeno_auctions, wp_aucteeno_term_index' );
$db->raw(
	'CREATE TABLE wp_posts (ID bigint unsigned NOT NULL AUTO_INCREMENT, post_title text, post_status varchar(20) NOT NULL DEFAULT "publish", post_type varchar(20) NOT NULL DEFAULT "product", post_date datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (ID), KEY type_status_date (post_type, post_status, post_date, ID));
	CREATE TABLE wp_terms (term_id bigint unsigned NOT NULL, slug varchar(200) NOT NULL DEFAULT "", PRIMARY KEY (term_id));
	CREATE TABLE wp_term_taxonomy (term_taxonomy_id bigint unsigned NOT NULL, term_id bigint unsigned NOT NULL, taxonomy varchar(32) NOT NULL, parent bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (term_taxonomy_id), UNIQUE KEY term_id_taxonomy (term_id, taxonomy));
	CREATE TABLE wp_term_relationships (object_id bigint unsigned NOT NULL, term_taxonomy_id bigint unsigned NOT NULL, PRIMARY KEY (object_id, term_taxonomy_id), KEY term_taxonomy_id (term_taxonomy_id));'
);
foreach ( array( Database_Items::get_schema(), Database_Auctions::get_schema(), Database_Term_Index::get_schema() ) as $schema ) {
	$db->raw( str_replace( 'PRIMARY KEY  (', 'PRIMARY KEY (', $schema ) );
}

// Terms: 8 root categories, 5 children each (term ids 10..., ttid = term_id + 100000), 50 tags; product types.
$db->query( "INSERT INTO wp_terms (term_id, slug) VALUES (9001, 'aucteeno-ext-item'), (9002, 'aucteeno-ext-auction')" );
$db->query( "INSERT INTO wp_term_taxonomy VALUES (109001, 9001, 'product_type', 0), (109002, 9002, 'product_type', 0)" );
$term_rows = array();
$roots     = range( 100, 107 );
foreach ( $roots as $root ) {
	$term_rows[] = array( $root, 'aucteeno-category', 0 );
	foreach ( range( 1, 5 ) as $child_number ) {
		$term_rows[] = array( $root * 10 + $child_number, 'aucteeno-category', $root );
	}
}
foreach ( range( 3000, 3049 ) as $tag ) {
	$term_rows[] = array( $tag, 'aucteeno-tag', 0 );
}
foreach ( $term_rows as list( $term_id, $taxonomy, $parent ) ) {
	$db->query( "INSERT INTO wp_terms (term_id, slug) VALUES ({$term_id}, 'term-{$term_id}')" );
	$db->query( 'INSERT INTO wp_term_taxonomy VALUES (' . ( $term_id + 100000 ) . ", {$term_id}, '{$taxonomy}', {$parent})" );
}

// Numbers 1..$products.
$db->raw( 'DROP TEMPORARY TABLE IF EXISTS seq; CREATE TEMPORARY TABLE seq (n int unsigned PRIMARY KEY); SET SESSION cte_max_recursion_depth = ' . ( $products + 10 ) . ';' );
$db->raw( "INSERT INTO seq WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < {$products}) SELECT n FROM s" );

$now        = time();
$auction_n  = (int) ( $products / 15 );
$item_start = $auction_n + 1;

// Auctions are IDs 1..$auction_n, items the rest. Status mix: 20% running, 10% upcoming, 70% expired.
$db->query( "INSERT INTO wp_posts (ID, post_title, post_date) SELECT n, CONCAT('Product ', n), FROM_UNIXTIME({$now} - n) FROM seq" );
$db->query( "INSERT INTO wp_term_relationships SELECT n, 109002 FROM seq WHERE n <= {$auction_n}" );
$db->query( "INSERT INTO wp_term_relationships SELECT n, 109001 FROM seq WHERE n > {$auction_n}" );
$status = "CASE n % 10 WHEN 0 THEN 20 WHEN 1 THEN 20 WHEN 2 THEN 10 WHEN 3 THEN 10 ELSE 30 END";
$starts = "CASE n % 10 WHEN 0 THEN {$now} + 3600 + (n % 5000) WHEN 1 THEN {$now} + 3600 + (n % 5000) ELSE {$now} - 86400 END";
$ends   = "CASE n % 10 WHEN 0 THEN {$now} + 90000 + (n % 90000) WHEN 1 THEN {$now} + 90000 + (n % 90000) WHEN 2 THEN {$now} + 600 + (n % 900000) WHEN 3 THEN {$now} + 600 + (n % 900000) ELSE {$now} - 600 - (n % 900000) END";
$db->query(
	"INSERT INTO wp_aucteeno_auctions (auction_id, user_id, bidding_status, bidding_starts_at, bidding_ends_at, location_country, location_subdivision)
	SELECT n, n % 50, {$status}, {$starts}, {$ends}, ELT(1 + n % 3, 'US', 'CA', 'GB'), '' FROM seq WHERE n <= {$auction_n}"
);
$db->query(
	"INSERT INTO wp_aucteeno_items (item_id, auction_id, user_id, bidding_status, bidding_starts_at, bidding_ends_at, lot_sort_key, location_country, location_subdivision)
	SELECT n, 1 + n % {$auction_n}, n % 50, {$status}, {$starts}, {$ends}, n, ELT(1 + n % 3, 'US', 'CA', 'GB'), '' FROM seq WHERE n > {$auction_n}"
);

// Each product: one child category (a quarter of them in 1001, the rest spread over all 40), items also get a tag.
$db->query( 'INSERT INTO wp_term_relationships SELECT n, 100000 + IF(n % 4 = 0, 1001, (100 + (n % 8)) * 10 + 1 + (n % 5)) FROM seq' );
$db->query( "INSERT IGNORE INTO wp_term_relationships SELECT n, 103000 + (n % 50) FROM seq WHERE n > {$auction_n}" );

$start = microtime( true );
$rows  = 0;
for ( $from = 1; $from <= $products; $from += 5000 ) {
	$rows += Term_Index_Writer::resync_range( Database_Term_Index::KIND_AUCTION, $from, $from + 4999 );
	$rows += Term_Index_Writer::resync_range( Database_Term_Index::KIND_ITEM, $from, $from + 4999 );
}
printf( "Seeded %d products; index built in %.1fs (%d rows)\n", $products, microtime( true ) - $start, $rows );

foreach ( array( 'wp_posts', 'wp_term_relationships', 'wp_term_taxonomy', 'wp_aucteeno_items', 'wp_aucteeno_auctions', 'wp_aucteeno_term_index' ) as $table ) {
	$db->query( "ANALYZE TABLE {$table}" );
}

$timed = function ( string $label, string $sql, int $runs = 15 ) use ( $db ): void {
	$times = array();
	for ( $run = 0; $run < $runs; $run++ ) {
		$begin = microtime( true );
		$db->get_col( $sql );
		$times[] = ( microtime( true ) - $begin ) * 1000;
	}
	sort( $times );
	printf( "%-34s median %8.2f ms   min %8.2f   max %8.2f\n", $label, $times[ (int) ( $runs / 2 ) ], $times[0], $times[ $runs - 1 ] );
	foreach ( $db->get_results( 'EXPLAIN ' . $sql ) as $plan ) {
		printf( "    %-6s %-12s key=%-20s rows=%-8s %s\n", $plan['table'] ?? '', $plan['type'] ?? '', $plan['key'] ?? 'NULL', $plan['rows'] ?? '', $plan['Extra'] ?? '' );
	}
};

foreach ( array( array( 'root category 100 (with children)', 100 ), array( 'child category 1001 (25% of products)', 1001 ), array( 'rare child category 1075', 1075 ) ) as list( $label, $category ) ) {
	echo "\n=== Running lots in {$label}, ordered by ends_at, page 1 (12) ===\n";

	$children = $category < 1000 ? implode( ', ', array_map( fn( $n ) => 100000 + $category * 10 + $n, range( 1, 5 ) ) ) . ', ' . ( 100000 + $category ) : (string) ( 100000 + $category );

	$core = "SELECT p.ID FROM wp_posts p
		INNER JOIN wp_term_relationships tr ON p.ID = tr.object_id
		INNER JOIN wp_term_relationships tp ON p.ID = tp.object_id AND tp.term_taxonomy_id = 109001
		INNER JOIN wp_aucteeno_items i ON i.item_id = p.ID
		WHERE tr.term_taxonomy_id IN ({$children})
			AND p.post_type = 'product' AND p.post_status = 'publish'
			AND i.bidding_status = 10 AND i.bidding_ends_at > UNIX_TIMESTAMP() AND i.bidding_starts_at <= UNIX_TIMESTAMP()
		GROUP BY p.ID
		ORDER BY i.bidding_ends_at ASC, i.lot_sort_key ASC, p.ID ASC
		LIMIT 12";
	$timed( 'A. core tax_query + HPS join', $core );

	$query = new WP_Query();
	$query->set( 'post_type', 'product' );
	$query->set( 'posts_per_page', 12 );
	$query->set( 'tax_query', array( array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => 'aucteeno-ext-item' ), array( 'taxonomy' => 'aucteeno-category', 'field' => 'term_id', 'terms' => array( $category ) ) ) );
	$query->set( 'aucteeno_sort', 'status_ending_soon' );
	$db->log = array();
	( new Query_Orderer() )->maybe_apply_custom_ordering( $query );
	$ordered = '';
	foreach ( $db->log as $sql ) {
		if ( str_contains( $sql, 'SELECT ordered.item_id' ) ) {
			$ordered = $sql;
		}
	}
	// Running lots only, to compare like with like (the orderer also returns upcoming ones).
	$timed( 'B. term index (Query_Orderer SQL)', $ordered );
}
