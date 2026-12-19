<?php
/**
 * Term Index Query Class
 *
 * Resolves `aucteeno-category` / `aucteeno-tag` tax_query clauses to term index SQL.
 *
 * @package Aucteeno
 * @since TBD
 */

namespace The_Another\Plugin\Aucteeno\Database;

/**
 * Class Term_Index_Query
 *
 * Turns the category/tag clauses of a WP_Query `tax_query` into predicates on
 * `aucteeno_term_index`. One positive single-term clause becomes the *driving*
 * table of the ordered-id query, so MySQL walks `idx_term_running` /
 * `idx_term_upcoming` in sort order and stops at the LIMIT. Every other clause
 * becomes an EXISTS / NOT EXISTS probe on the primary key.
 *
 * Only top-level AND clauses are handled. A tax_query whose relation is OR is
 * left alone, so WP_Query keeps resolving it against `term_relationships`.
 */
class Term_Index_Query {

	/**
	 * Resolve the index-backed clauses of a tax_query.
	 *
	 * @param mixed $tax_query The `tax_query` query var.
	 * @return array<int, array{term_ids: array<int>, operator: string, include_children: bool, impossible: bool}> Filters.
	 */
	public static function resolve_filters( $tax_query ): array {
		if ( ! is_array( $tax_query ) ) {
			return array();
		}

		if ( isset( $tax_query['relation'] ) && 'OR' === strtoupper( (string) $tax_query['relation'] ) ) {
			return array();
		}

		$indexed = Database_Term_Index::get_indexed_taxonomies();
		$filters = array();

		foreach ( $tax_query as $clause ) {
			if ( ! is_array( $clause ) || ! isset( $clause['taxonomy'] ) || ! is_string( $clause['taxonomy'] ) || ! isset( $indexed[ $clause['taxonomy'] ] ) ) {
				continue;
			}

			$operator = ( isset( $clause['operator'] ) && is_string( $clause['operator'] ) ) ? strtoupper( $clause['operator'] ) : 'IN';
			if ( ! in_array( $operator, array( 'IN', 'NOT IN', 'AND' ), true ) ) {
				// EXISTS / NOT EXISTS / unknown operators: leave to WP_Query.
				continue;
			}

			$field = ( isset( $clause['field'] ) && is_string( $clause['field'] ) ) ? $clause['field'] : 'term_id';
			$terms = isset( $clause['terms'] ) ? (array) $clause['terms'] : array();

			$term_ids = array();
			foreach ( $terms as $term_value ) {
				if ( ! is_scalar( $term_value ) ) {
					continue;
				}

				$term_id = self::resolve_term_id( (string) $clause['taxonomy'], $field, $term_value );
				if ( $term_id > 0 ) {
					$term_ids[] = $term_id;
				}
			}
			$term_ids = array_values( array_unique( $term_ids ) );

			// A positive clause that names no known term can match nothing.
			$impossible = empty( $term_ids ) && 'NOT IN' !== $operator;

			if ( empty( $term_ids ) && ! $impossible ) {
				continue;
			}

			$filters[] = array(
				'term_ids'         => $term_ids,
				'operator'         => $operator,
				'include_children' => ! isset( $clause['include_children'] ) || (bool) $clause['include_children'],
				'impossible'       => $impossible,
			);
		}

		return $filters;
	}

	/**
	 * Resolve one `terms` entry to a term ID.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $field    One of term_id, slug, name, term_taxonomy_id.
	 * @param mixed  $value    The entry.
	 * @return int Term ID, 0 when unknown.
	 */
	private static function resolve_term_id( string $taxonomy, string $field, $value ): int {
		if ( 'term_id' === $field ) {
			// Not absint(): -5 must not become 5 (it would flip a NOT IN onto another term).
			return ( is_numeric( $value ) && (int) $value > 0 ) ? (int) $value : 0;
		}

		// Each slug or name is its own get_term_by() lookup. When a consumer feeds URL
		// input here, cap the number of terms and resolve them in one
		// get_terms( array( 'slug' => ... ) ) call instead.
		$term = get_term_by( $field, $value, $taxonomy );

		return ( $term && ! is_wp_error( $term ) ) ? (int) $term->term_id : 0;
	}

	/**
	 * Build the SQL plan for a set of filters.
	 *
	 * @param array<int, array{term_ids: array<int>, operator: string, include_children: bool, impossible: bool}> $filters Filters from resolve_filters().
	 * @param int                                                                                                 $object_kind Database_Term_Index::KIND_*.
	 * @param string                                                                                              $alias       Alias of the HPS table in the surrounding query.
	 * @param string                                                                                              $id_column   Product id column of the HPS table.
	 * @param bool                                                                                                $allow_driver Whether the index table may replace the HPS table as the driving table.
	 * @return array{driven: bool, conditions: array<string>, id_column: string} `driven`: the index table is aliased as $alias and
	 *         the HPS table is not in the query; `conditions`: predicates to AND into the WHERE clause.
	 */
	public static function build_plan( array $filters, int $object_kind, string $alias, string $id_column, bool $allow_driver ): array {
		$index_table = Database_Term_Index::get_table_name();
		$kind        = absint( $object_kind );
		$conditions  = array();

		// Pick the driving clause first, so every probe knows which id column it joins to.
		$driver_position = null;
		if ( $allow_driver ) {
			foreach ( $filters as $position => $filter ) {
				if ( ! $filter['impossible'] && 'IN' === $filter['operator'] && 1 === count( $filter['term_ids'] ) ) {
					$driver_position = $position;
					break;
				}
			}
		}

		$outer_column = null === $driver_position ? $id_column : 'object_id';

		foreach ( $filters as $position => $filter ) {
			if ( $filter['impossible'] ) {
				$conditions[] = '1 = 0';
				continue;
			}

			$direct_only = $filter['include_children'] ? '' : ' AND tx.is_direct = 1';
			$term_ids    = array_map( 'absint', $filter['term_ids'] );

			if ( $position === $driver_position ) {
				$conditions[] = sprintf(
					'%1$s.term_id = %2$d AND %1$s.object_kind = %3$d%4$s',
					$alias,
					$term_ids[0],
					$kind,
					$filter['include_children'] ? '' : sprintf( ' AND %s.is_direct = 1', $alias )
				);
				continue;
			}

			if ( 'AND' === $filter['operator'] ) {
				foreach ( $term_ids as $term_id ) {
					$conditions[] = self::exists_sql( $index_table, $alias, $outer_column, $kind, array( $term_id ), $direct_only, false );
				}
				continue;
			}

			$conditions[] = self::exists_sql( $index_table, $alias, $outer_column, $kind, $term_ids, $direct_only, 'NOT IN' === $filter['operator'] );
		}

		return array(
			'driven'     => null !== $driver_position,
			'conditions' => $conditions,
			'id_column'  => $outer_column,
		);
	}

	/**
	 * Condition limiting a listing query to one term, its children included.
	 *
	 * @param int    $term_id   Term ID.
	 * @param int    $kind      Object kind.
	 * @param string $alias     HPS table alias.
	 * @param string $id_column HPS product id column.
	 * @return string SQL predicate, safe to place in a prepared statement.
	 */
	public static function listing_condition( int $term_id, int $kind, string $alias, string $id_column ): string {
		return self::exists_sql( Database_Term_Index::get_table_name(), $alias, $id_column, $kind, array( absint( $term_id ) ), '', false );
	}

	/**
	 * Build an EXISTS / NOT EXISTS probe on the index primary key.
	 *
	 * @param string     $index_table  Index table name.
	 * @param string     $alias        Outer alias.
	 * @param string     $id_column    Outer product id column.
	 * @param int        $kind         Object kind.
	 * @param array<int> $term_ids     Term IDs (already integers).
	 * @param string     $direct_only  Extra predicate on is_direct, or ''.
	 * @param bool       $negate       NOT EXISTS when true.
	 * @return string SQL predicate.
	 */
	private static function exists_sql( string $index_table, string $alias, string $id_column, int $kind, array $term_ids, string $direct_only, bool $negate ): string {
		return sprintf(
			'%1$sEXISTS (SELECT 1 FROM %2$s tx WHERE tx.term_id IN (%3$s) AND tx.object_kind = %4$d AND tx.object_id = %5$s.%6$s%7$s)',
			$negate ? 'NOT ' : '',
			$index_table,
			implode( ', ', $term_ids ),
			$kind,
			$alias,
			$id_column,
			$direct_only
		);
	}
}
