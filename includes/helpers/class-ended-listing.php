<?php
/**
 * Ended Listing Helper Class
 *
 * Decides whether bidding on a lot or auction has ended, and how.
 *
 * @package Aucteeno
 * @since TBD
 */

declare(strict_types=1);

namespace The_Another\Plugin\Aucteeno\Helpers;

/**
 * Class Ended_Listing
 */
final class Ended_Listing {

	/**
	 * Bidding ended with a sold price.
	 *
	 * @var string
	 */
	public const SOLD = 'sold';

	/**
	 * Bidding ended without a sold price.
	 *
	 * @var string
	 */
	public const EXPIRED = 'expired';

	/**
	 * Expired value of the bidding_status column.
	 *
	 * @var int
	 */
	private const STATUS_EXPIRED = 30;

	/**
	 * How bidding ended on a listing, or '' while it is open.
	 *
	 * Reads the listing's own end time, so a lot that closed inside a
	 * still-running auction counts as ended.
	 *
	 * @param array $item_data Item data as built by Block_Data_Helper.
	 * @return string One of the class constants, or ''.
	 */
	public static function state( array $item_data ): string {
		if ( (float) ( $item_data['sold_price'] ?? 0 ) > 0 ) {
			return self::SOLD;
		}

		$ends_at = (int) ( $item_data['bidding_ends_at'] ?? 0 );
		$status  = (int) ( $item_data['bidding_status'] ?? 0 );

		return ( $ends_at > 0 && $ends_at <= time() ) || self::STATUS_EXPIRED === $status ? self::EXPIRED : '';
	}

	/**
	 * How bidding ended on the listing whose own page is being shown.
	 *
	 * Answers '' for any other listing, such as a card on that page.
	 *
	 * @param int $listing_id Lot or auction post ID.
	 * @return string One of the class constants, or ''.
	 */
	public static function page_state( int $listing_id ): string {
		if ( $listing_id <= 0 || ! is_singular( 'product' ) || get_queried_object_id() !== $listing_id ) {
			return '';
		}

		$item_data = Block_Data_Helper::get_item_data( $listing_id );

		return $item_data ? self::state( $item_data ) : '';
	}

	/**
	 * Whether a listing's page should leave out a closing time.
	 *
	 * True when bidding ended ahead of schedule: the stored end is still in the
	 * future, so a countdown or "closes at" line would read as open.
	 *
	 * @param array $item_data Item data of the listing the block renders.
	 * @return bool
	 */
	public static function ended_early( array $item_data ): bool {
		return (int) ( $item_data['bidding_ends_at'] ?? 0 ) > time()
			&& '' !== self::page_state( (int) ( $item_data['id'] ?? 0 ) );
	}

	/**
	 * Reword a "For Sale ..." label on the page of an ended listing.
	 *
	 * The label is authored in the theme's templates and has no per-state
	 * variant, so the wording is swapped here. Other labels are kept.
	 *
	 * @param string $label      Authored label.
	 * @param int    $listing_id Lot or auction post ID.
	 * @return string
	 */
	public static function location_label( string $label, int $listing_id ): string {
		if ( 0 !== stripos( ltrim( $label ), 'for sale' ) || '' === self::page_state( $listing_id ) ) {
			return $label;
		}

		return __( 'Offered at auction in', 'aucteeno' );
	}
}
