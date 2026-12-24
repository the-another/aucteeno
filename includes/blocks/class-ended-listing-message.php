<?php
/**
 * Ended Listing Message service.
 *
 * Tells visitors of a single lot or auction page that bidding has closed.
 *
 * @package Aucteeno
 * @since TBD
 */

declare(strict_types=1);

namespace The_Another\Plugin\Aucteeno\Blocks;

use The_Another\Plugin\Aucteeno\Database\Database_Auctions;
use The_Another\Plugin\Aucteeno\Helpers\Block_Data_Helper;
use The_Another\Plugin\Aucteeno\Helpers\Ended_Listing;
use The_Another\Plugin\Aucteeno\Hook_Manager;

/**
 * Class Ended_Listing_Message
 *
 * Attaches to the page's title block, so existing templates show the message
 * without being edited.
 */
final class Ended_Listing_Message {

	/**
	 * Hook manager instance.
	 *
	 * @var Hook_Manager
	 */
	private Hook_Manager $hook_manager;

	/**
	 * Database auctions instance.
	 *
	 * @var Database_Auctions
	 */
	private Database_Auctions $database_auctions;

	/**
	 * Constructor.
	 *
	 * @param Hook_Manager      $hook_manager      Hook manager instance.
	 * @param Database_Auctions $database_auctions Database auctions instance.
	 */
	public function __construct( Hook_Manager $hook_manager, Database_Auctions $database_auctions ) {
		$this->hook_manager      = $hook_manager;
		$this->database_auctions = $database_auctions;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->hook_manager->register_filter( 'render_block_core/post-title', array( $this, 'append_to_title' ), 10, 3 );
	}

	/**
	 * Append the message to the title of an ended listing's own page.
	 *
	 * A title that links somewhere belongs to a card, not to the page itself.
	 *
	 * @param string         $block_content Rendered title HTML.
	 * @param array          $parsed_block  Parsed block.
	 * @param \WP_Block|null $instance      Block instance.
	 * @return string
	 */
	public function append_to_title( $block_content, $parsed_block = array(), $instance = null ) {
		if ( ! is_string( $block_content ) || '' === $block_content || ! empty( $parsed_block['attrs']['isLink'] ) ) {
			return $block_content;
		}

		$listing_id = (int) ( $instance->context['postId'] ?? get_the_ID() );

		return $block_content . $this->render( $listing_id );
	}

	/**
	 * Build the message for a listing, or '' when it does not apply.
	 *
	 * @param int $listing_id Lot or auction post ID.
	 * @return string Escaped HTML.
	 */
	private function render( int $listing_id ): string {
		$state = Ended_Listing::page_state( $listing_id );
		if ( '' === $state ) {
			return '';
		}

		wp_enqueue_style(
			'aucteeno-ended-listing-message',
			AUCTEENO_PLUGIN_URL . 'assets/css/ended-listing-message.css',
			array(),
			AUCTEENO_VERSION
		);

		$item_data = (array) Block_Data_Helper::get_item_data( $listing_id );
		$heading   = Ended_Listing::SOLD === $state ? __( 'Sold', 'aucteeno' ) : __( 'Expired', 'aucteeno' );
		$text      = isset( $item_data['auction_id'] )
			? __( 'Bidding on this lot has closed.', 'aucteeno' )
			: __( 'Bidding on this auction has closed.', 'aucteeno' );
		$url       = $this->current_auctions_url( (int) ( $item_data['user_id'] ?? 0 ) );
		$link      = '' === $url ? '' : sprintf(
			' <a class="aucteeno-ended-listing-message__link" href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( "See this auctioneer's current auctions", 'aucteeno' )
		);

		return sprintf(
			'<div class="aucteeno-ended-listing-message is-%s"><strong class="aucteeno-ended-listing-message__state">%s</strong> <span class="aucteeno-ended-listing-message__text">%s</span>%s</div>',
			esc_attr( $state ),
			esc_html( $heading ),
			esc_html( $text ),
			$link
		);
	}

	/**
	 * Store page of the auctioneer, or '' when nothing of theirs is open.
	 *
	 * @param int $user_id Auctioneer user ID.
	 * @return string
	 */
	private function current_auctions_url( int $user_id ): string {
		if ( $user_id <= 0 || ! function_exists( 'dokan_get_store_url' ) || ! $this->database_auctions->has_current( $user_id ) ) {
			return '';
		}

		return (string) dokan_get_store_url( $user_id );
	}
}
