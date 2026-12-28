<?php
/**
 * Core Search Redirect Class
 *
 * WordPress core search scans every post's title, excerpt and content, which on a
 * large catalog takes many seconds and holds a database connection throughout.
 * This sends those requests to the Search Auctions page before the query runs,
 * and gives that page an RSS feed of its own.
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
 * Class Core_Search_Redirect
 */
class Core_Search_Redirect {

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
	 * Query vars a plain search may carry. The last five only order or shape the
	 * results, so they do not make core's query any cheaper.
	 *
	 * @var string[]
	 */
	private const SEARCH_VARS = array( 's', 'feed', 'paged', 'post_type', 'withcomments', 'withoutcomments', 'orderby', 'order', 'sentence', 'exact' );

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
		// `parse_request` is the last step before the main query runs.
		$this->hook_manager->register_action( 'parse_request', array( $this, 'redirect_core_search' ) );
		$this->hook_manager->register_action( 'template_redirect', array( $this, 'serve_feed' ) );
		$this->hook_manager->register_action( 'wp_head', array( $this, 'print_feed_link' ) );
	}

	/**
	 * Redirect a core search to the search page.
	 *
	 * @param \WP $wp Parsed request.
	 * @return void
	 */
	public function redirect_core_search( $wp ): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		// A redirect would drop a POST body, and `wc-ajax` is an endpoint of its own.
		if ( is_admin() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) || isset( $_GET['wc-ajax'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( $this->is_search_page_feed( (array) $wp->query_vars ) ) {
			// Core dates a page feed by scanning every post for the last change.
			add_filter( 'pre_get_lastpostmodified', array( $this, 'now' ) );
			return;
		}

		$url = $this->redirect_url( (array) $wp->query_vars );
		if ( null === $url ) {
			return;
		}

		wp_safe_redirect( $url, 301 );
		exit;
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
	 * Where a request should go, or null to leave it alone.
	 *
	 * Only a plain search moves: one narrowed to a page, a term, another post
	 * type and so on is a different request.
	 *
	 * @param array $query_vars Parsed query vars.
	 * @return string|null
	 */
	public function redirect_url( array $query_vars ): ?string {
		$term = $query_vars['s'] ?? '';
		if ( ! is_string( $term ) || '' === $term ) {
			return null;
		}

		$others = array_diff_key( array_filter( $query_vars ), array_flip( self::SEARCH_VARS ) );
		if ( $others || ! in_array( $query_vars['post_type'] ?? '', array( '', 'any', 'product' ), true ) ) {
			return null;
		}

		$term = wp_unslash( $term );
		// As WP_Query does for a term that came from the path, not from `?s=`.
		if ( empty( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$term = urldecode( $term );
		}
		// A blank term still runs core's query, so it moves too.
		$keyword = $this->clean_keyword( $term );
		$page_id = $this->page_id();
		if ( ! $page_id ) {
			return null;
		}

		if ( ! empty( $query_vars['feed'] ) ) {
			return $this->feed_url( $page_id, $keyword );
		}

		$args = '' === $keyword ? array() : array( 'keyword' => rawurlencode( $keyword ) );
		if ( (int) ( $query_vars['paged'] ?? 0 ) > 1 ) {
			$args['paged'] = (int) $query_vars['paged'];
		}

		$permalink = (string) get_permalink( $page_id );

		return $args ? add_query_arg( $args, $permalink ) : $permalink;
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
	 * Path of the page that replaces core search.
	 *
	 * @return string
	 */
	private function page_path(): string {
		/**
		 * Filters the path of the page that replaces core search. Empty keeps core search.
		 *
		 * @since TBD
		 * @param string $path Page path.
		 */
		return (string) apply_filters( 'aucteeno_search_results_page', 'search-auctions' );
	}

	/**
	 * The published page that replaces core search.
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
