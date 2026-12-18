<?php
/**
 * A minimal wpdb stand-in backed by a real MySQL connection.
 *
 * Only for the opt-in database tests (AUCTEENO_TEST_MYSQL): it implements the
 * slice of the wpdb API the term index code uses, so the real SQL runs.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Support;

use mysqli;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Class Mysqli_Wpdb
 */
class Mysqli_Wpdb {

	public string $prefix             = 'wp_';
	public string $posts              = 'wp_posts';
	public string $terms              = 'wp_terms';
	public string $term_taxonomy      = 'wp_term_taxonomy';
	public string $term_relationships = 'wp_term_relationships';

	/**
	 * Every SQL statement run, in order.
	 *
	 * @var array<int, string>
	 */
	public array $log = array();

	private mysqli $link;

	/**
	 * Connect from a "host:port:user:password:database" string.
	 *
	 * @param string $dsn Connection string.
	 */
	public function __construct( string $dsn ) {
		list( $host, $port, $user, $password, $database ) = explode( ':', $dsn );
		$this->link = new mysqli( $host, $user, $password, $database, (int) $port );
		$this->link->set_charset( 'utf8mb4' );
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	}

	/**
	 * Mirror wpdb::prepare for %d, %s and %f, with an args array or variadic args.
	 *
	 * @param string $query Query with placeholders.
	 * @param mixed  ...$args Values, or one array of values.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$position = 0;

		return preg_replace_callback(
			'/%[dsf]/',
			function ( array $match ) use ( &$position, $args ) {
				$value = $args[ $position++ ];
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				if ( '%f' === $match[0] ) {
					return (string) (float) $value;
				}
				return "'" . $this->link->real_escape_string( (string) $value ) . "'";
			},
			$query
		);
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql SQL.
	 * @return int|bool Affected rows for writes, true for others.
	 */
	public function query( string $sql ) {
		$this->log[] = $sql;
		$result      = $this->link->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( $this->link->error . ' -- ' . $sql );
		}

		return true === $result ? $this->link->affected_rows : $result->num_rows;
	}

	public function get_var( string $sql ) {
		$this->log[] = $sql;
		$result      = $this->link->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( $this->link->error . ' -- ' . $sql );
		}
		$row = $result->fetch_row();

		return $row ? $row[0] : null;
	}

	public function get_col( string $sql ): array {
		$this->log[] = $sql;
		$result      = $this->link->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( $this->link->error . ' -- ' . $sql );
		}
		$values = array();
		while ( $row = $result->fetch_row() ) {
			$values[] = $row[0];
		}

		return $values;
	}

	public function get_results( string $sql, $output = ARRAY_A ): array {
		$this->log[] = $sql;
		$result      = $this->link->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( $this->link->error . ' -- ' . $sql );
		}

		return $result->fetch_all( MYSQLI_ASSOC );
	}

	/**
	 * Run several statements separated by semicolons (test setup only).
	 *
	 * @param string $sql SQL.
	 */
	public function raw( string $sql ): void {
		if ( false === $this->link->multi_query( $sql ) ) {
			throw new \RuntimeException( $this->link->error );
		}
		do {
			$result = $this->link->store_result();
			if ( $result ) {
				$result->free();
			}
		} while ( $this->link->more_results() && $this->link->next_result() );
		if ( $this->link->errno ) {
			throw new \RuntimeException( $this->link->error );
		}
	}
}
