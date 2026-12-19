<?php
/**
 * Tests for the term condition used by listing queries.
 *
 * @package Aucteeno
 */

namespace The_Another\Plugin\Aucteeno\Tests\Database;

use PHPUnit\Framework\TestCase;
use The_Another\Plugin\Aucteeno\Database\Database_Term_Index;
use The_Another\Plugin\Aucteeno\Database\Term_Index_Query;

/**
 * Class Term_Listing_Condition_Test
 */
class Term_Listing_Condition_Test extends TestCase {

	/**
	 * The condition probes the term index for one term, children included.
	 */
	public function test_condition_limits_a_listing_to_one_term(): void {
		$previous        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = (object) array( 'prefix' => 'wp_' );

		$condition = Term_Index_Query::listing_condition( 7, Database_Term_Index::KIND_ITEM, 'i', 'item_id' );

		$GLOBALS['wpdb'] = $previous;

		$this->assertSame(
			'EXISTS (SELECT 1 FROM wp_aucteeno_term_index tx WHERE tx.term_id IN (7) AND tx.object_kind = 2 AND tx.object_id = i.item_id)',
			$condition
		);
	}
}
