<?php
/**
 * Search Feeds Class
 *
 * Gives the search page an RSS feed of its own, and keeps search feeds from
 * scanning every post for the date of the last change.
 *
 * @package Aucteeno
 * @since TBD
 */

declare(strict_types=1);

namespace The_Another\Plugin\Aucteeno\Services;

use The_Another\Plugin\Aucteeno\Container;
use The_Another\Plugin\Aucteeno\Hook_Manager;
use The_Another\Plugin\Aucteeno\REST_API\REST_Controller;

/**
 * Class Search_Feeds
 */
class Search_Feeds {

	/**
	 * Number of auctions in the feed.
	 *
	 * @var int
	 */
	private const FEED_ITEMS = 25;

	/**
	 * Longest keyword passed on.
	 *
	 * @var int
	 */
	private const MAX_KEYWORD_LENGTH = 200;

	/**
	 * Hook manager instance.
	 *
	 * @var Hook_Manager
	 */
	private Hook_Manager $hook_manager;

	/**
	 * Constructor.
	 *
	 * @param Hook_Manager $hook_manager Hook manager instance.
	 */
	public function __construct( Hook_Manager $hook_manager ) {
		$this->hook_manager = $hook_manager;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->hook_manager->register_action( 'parse_request', array( $this, 'date_search_feeds' ) );
		$this->hook_manager->register_action( 'template_redirect', array( $this, 'serve_feed' ) );
		$this->hook_manager->register_action( 'wp_head', array( $this, 'print_feed_link' ) );
	}

	/**
	 * Date a search feed with the current time.
	 *
	 * WordPress dates a feed by scanning every post for the last change.
	 *
	 * @param \WP $wp Parsed request.
	 * @return void
	 */
	public function date_search_feeds( $wp ): void {
		$query_vars = (array) $wp->query_vars;
		if ( empty( $query_vars['feed'] ) ) {
			return;
		}

		if ( isset( $query_vars['s'] ) || $this->is_search_page_feed( $query_vars ) ) {
			add_filter( 'pre_get_lastpostmodified', array( $this, 'now' ) );
		}
	}

	/**
	 * The current time, as the date of the last change.
	 *
	 * @return string
	 */
	public function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether the request is for the search page's feed.
	 *
	 * @param array $query_vars Parsed query vars.
	 * @return bool
	 */
	public function is_search_page_feed( array $query_vars ): bool {
		return ! empty( $query_vars['feed'] ) && ( $query_vars['pagename'] ?? '' ) === $this->page_path();
	}

	/**
	 * Answer a feed request for the search page.
	 *
	 * @return void
	 */
	public function serve_feed(): void {
		if ( ! is_feed() ) {
			return;
		}

		$page_id = $this->page_id();
		if ( ! $page_id || ! is_page( $page_id ) ) {
			return;
		}

		status_header( 200 );
		// WordPress dated this as the page's comment feed, which never changes.
		header_remove( 'ETag' );
		header_remove( 'Last-Modified' );
		header( 'Content-Type: application/rss+xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo $this->feed_xml( $page_id, $this->requested_keyword() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in feed_xml().
		exit;
	}

	/**
	 * Build the RSS document for a keyword.
	 *
	 * The listing query is the one the page uses, so whatever answers
	 * `aucteeno_pre_listing_query` (a search server) answers the feed too.
	 *
	 * @param int    $page_id Search page ID.
	 * @param string $keyword Search keyword; empty lists the newest auctions.
	 * @return string
	 */
	public function feed_xml( int $page_id, string $keyword ): string {
		$args  = array(
			'page'     => 1,
			'per_page' => self::FEED_ITEMS,
			'sort'     => 'newest',
			'search'   => $keyword,
		);
		$extra = REST_Controller::extra_query(
			static fn( string $key ) => isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : null // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in extra_query().
		);
		if ( $extra ) {
			$args['extra'] = $extra;
		}

		$results = Container::get_instance()->get( 'database_auctions' )->query_for_listing( $args );

		$title = get_the_title( $page_id );
		$link  = (string) get_permalink( $page_id );
		if ( '' !== $keyword ) {
			$title .= ': ' . $keyword;
			$link   = add_query_arg( 'keyword', rawurlencode( $keyword ), $link );
		}

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<rss version="2.0"><channel>';
		$xml .= '<title>' . $this->text( $title . ' | ' . get_bloginfo( 'name' ) ) . '</title>';
		$xml .= '<link>' . esc_url( $link ) . '</link>';
		$xml .= '<description>' . $this->text( get_bloginfo( 'description' ) ) . '</description>';

		foreach ( (array) ( $results['items'] ?? array() ) as $item ) {
			$url       = esc_url( (string) $item['permalink'] );
			$published = get_post_time( 'r', true, (int) $item['id'] );
			$ends_at   = (int) ( $item['bidding_ends_at'] ?? 0 );
			// Subdivision is stored as `COUNTRY:CODE`.
			$region  = (string) strrchr( ':' . ( $item['location_subdivision'] ?? '' ), ':' );
			$details = array_filter(
				array(
					implode( ', ', array_filter( array( $item['location_city'] ?? '', substr( $region, 1 ), $item['location_country'] ?? '' ) ) ),
					$ends_at ? 'Bidding ends ' . wp_date( (string) get_option( 'date_format' ), $ends_at ) : '',
				)
			);

			$xml .= '<item>';
			$xml .= '<title>' . $this->text( (string) $item['title'] ) . '</title>';
			$xml .= '<link>' . $url . '</link>';
			$xml .= '<guid isPermaLink="true">' . $url . '</guid>';
			if ( $published ) {
				$xml .= '<pubDate>' . esc_xml( (string) $published ) . '</pubDate>';
			}
			$xml .= '<description>' . $this->text( implode( '. ', $details ) ) . '</description>';
			$xml .= '</item>';
		}

		return $xml . '</channel></rss>';
	}

	/**
	 * Advertise the feed of the current search.
	 *
	 * @return void
	 */
	public function print_feed_link(): void {
		$keyword = $this->requested_keyword();
		if ( '' === $keyword ) {
			return;
		}

		$page_id = $this->page_id();
		if ( ! $page_id || ! is_page( $page_id ) ) {
			return;
		}

		printf(
			'<link rel="alternate" type="application/rss+xml" title="%s" href="%s" />' . "\n",
			esc_attr( get_the_title( $page_id ) . ': ' . $keyword ),
			esc_url( $this->feed_url( $page_id, $keyword ) )
		);
	}

	/**
	 * Text for an XML element. Stored titles may hold HTML entities.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function text( string $value ): string {
		return esc_xml( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Path of the search page.
	 *
	 * @return string
	 */
	private function page_path(): string {
		/**
		 * Filters the path of the search page that gets the feed. Empty turns it off.
		 *
		 * @since TBD
		 * @param string $path Page path.
		 */
		return (string) apply_filters( 'aucteeno_search_results_page', 'search-auctions' );
	}

	/**
	 * The published search page.
	 *
	 * @return int 0 when the site has none.
	 */
	private function page_id(): int {
		$path = $this->page_path();
		$page = '' !== $path ? get_page_by_path( $path ) : null;

		return $page && 'publish' === $page->post_status ? (int) $page->ID : 0;
	}

	/**
	 * Feed address of a search.
	 *
	 * @param int    $page_id Search page ID.
	 * @param string $keyword Search keyword.
	 * @return string
	 */
	private function feed_url( int $page_id, string $keyword ): string {
		$permalink = (string) get_permalink( $page_id );
		$feed      = get_option( 'permalink_structure' )
			? trailingslashit( $permalink ) . 'feed/'
			: add_query_arg( 'feed', 'rss2', $permalink );

		return '' === $keyword ? $feed : add_query_arg( 'keyword', rawurlencode( $keyword ), $feed );
	}

	/**
	 * Keyword of the current request, `keyword` before `s` as the listing block reads them.
	 *
	 * @return string
	 */
	private function requested_keyword(): string {
		$value = $_GET['keyword'] ?? $_GET['s'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in clean_keyword().

		return is_string( $value ) ? $this->clean_keyword( wp_unslash( $value ) ) : '';
	}

	/**
	 * Sanitize and bound a keyword.
	 *
	 * @param string $keyword Unslashed keyword.
	 * @return string
	 */
	private function clean_keyword( string $keyword ): string {
		return mb_substr( sanitize_text_field( $keyword ), 0, self::MAX_KEYWORD_LENGTH );
	}
}
