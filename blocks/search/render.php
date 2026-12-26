<?php
/**
 * Aucteeno Search Block - Server-Side Render
 *
 * Renders the unexpanded search trigger box with placeholder text and data attributes.
 * The modal itself is built client-side by view.js on first focus.
 *
 * @package Aucteeno
 * @since 2.0.0
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Block content (unused).
 * @var WP_Block $block      Block instance.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use The_Another\Plugin\Aucteeno\Container;
use The_Another\Plugin\Aucteeno\Services\Search_Block_Service;
use The_Another\Plugin\Aucteeno\Services\Search_Count_Provider;

// Defensive: render.php may be invoked in contexts where Aucteeno hasn't booted
// (e.g. plugin active but WooCommerce inactive, REST preview, WP-CLI cache warmups).
// In those cases, render an empty placeholder rather than fataling.
try {
	$container = Container::get_instance();

	/** @var Search_Count_Provider $count_provider */
	$count_provider = $container->get( 'search_count_provider' );

	/** @var Search_Block_Service $block_service */
	$block_service = $container->get( 'search_block_service' );
} catch ( \Throwable $e ) {
	return '';
}

$default_type         = ( 'auctions' === ( $attributes['defaultType'] ?? 'items' ) ) ? 'auctions' : 'items';
$debounce_preset      = (string) ( $attributes['debouncePreset'] ?? 'normal' );
$count_cache_minutes  = max( 0, (int) ( $attributes['countCacheMinutes'] ?? 5 ) );
$recent_timeout_sec   = max( 1, min( 60, (int) ( $attributes['recentSearchTimeoutSec'] ?? 10 ) ) );
$placeholder_template = (string) ( $attributes['placeholderTemplate'] ?? '%d items to search from' );
$items_page_id        = (int) ( $attributes['viewAllItemsPageId'] ?? 0 );
$auctions_page_id     = (int) ( $attributes['viewAllAuctionsPageId'] ?? 0 );
// Mirrors block.json's `default: true`. Written as a null-coalesce rather than empty() so a
// block whose markup predates this option — or a render path that bypasses WordPress's
// default injection, e.g. REST preview or a WP-CLI cache warmup — still lands on "disabled"
// instead of silently falling back to live search.
$disable_live = (bool) ( $attributes['disableLiveResults'] ?? true );

/**
 * Filters the fields offered under the search input. Live results are on when there are any.
 *
 * Each field has `type` ('select', 'number' or 'daterange'), `label`, `types` ('items', 'auctions')
 * and `key` (the URL argument); a select also has `options` (`value`, `label`, and `depth` for a
 * nested one, listed after its parent) and may set `searchable` to true, `empty_label` (the text of
 * its empty choice) and `ordering` to true (it orders rather than filters, so clearing the filters
 * keeps it); a daterange has
 * `from_key` and `to_key` (Unix seconds, start inclusive, end exclusive) instead of `key`.
 *
 * @since 1.14.0
 * @param array $fields Fields.
 */
$raw_fields    = (array) apply_filters( 'aucteeno_search_filter_fields', array() );
$filter_fields = array();

// Arguments the search itself uses.
$reserved_keys = array( 'keyword', 's', 'search', 'format', 'sort', 'page', 'per_page', 'expired', 'include_expired' );
$is_key        = static function ( $key ) use ( $reserved_keys ) {
	return is_string( $key ) && preg_match( '/^[A-Za-z0-9_-]+$/', $key ) && ! in_array( $key, $reserved_keys, true );
};
// Term names arrive with HTML entities; the script sets them as plain text.
$plain_text = static function ( $text ) {
	return is_scalar( $text ) ? html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
};

foreach ( $raw_fields as $field ) {
	if ( ! is_array( $field ) ) {
		continue;
	}
	$clean = array(
		'type'  => $field['type'] ?? '',
		'label' => $plain_text( $field['label'] ?? '' ),
		'types' => array_values( array_intersect( array( 'items', 'auctions' ), (array) ( $field['types'] ?? array() ) ) ),
	);
	if ( ! in_array( $clean['type'], array( 'select', 'number', 'daterange' ), true ) || '' === $clean['label'] || ! $clean['types'] ) {
		continue;
	}
	$key_names = 'daterange' === $clean['type'] ? array( 'from_key', 'to_key' ) : array( 'key' );
	foreach ( $key_names as $key_name ) {
		if ( ! $is_key( $field[ $key_name ] ?? null ) ) {
			continue 2;
		}
		$clean[ $key_name ] = $field[ $key_name ];
	}
	if ( 'select' === $clean['type'] ) {
		$clean['options'] = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			$value = $plain_text( $option['value'] ?? '' );
			$label = $plain_text( $option['label'] ?? '' );
			if ( '' !== $value && '' !== $label ) {
				$item  = compact( 'value', 'label' );
				$depth = $option['depth'] ?? 0;
				if ( is_int( $depth ) && $depth > 0 ) {
					$item['depth'] = $depth;
				}
				$clean['options'][] = $item;
			}
		}
		if ( ! $clean['options'] ) {
			continue;
		}
		if ( true === ( $field['searchable'] ?? false ) ) {
			$clean['searchable'] = true;
		}
		$empty_label = $plain_text( $field['empty_label'] ?? '' );
		if ( '' !== $empty_label ) {
			$clean['empty_label'] = $empty_label;
		}
		if ( true === ( $field['ordering'] ?? false ) ) {
			$clean['ordering'] = true;
		}
	}
	$filter_fields[] = $clean;
}

// Filters only make sense with results under them.
if ( $filter_fields ) {
	$disable_live = false;
}

$debounce_ms_map = array(
	'instant' => 0,
	'fast'    => 150,
	'normal'  => 250,
	'relaxed' => 500,
);
$debounce_ms     = $debounce_ms_map[ $debounce_preset ] ?? 250;

$count = $count_provider->get_running_upcoming_items_count( $count_cache_minutes );
// Token replacement (not sprintf) so the already-formatted, comma-separated count survives intact;
// sprintf( '%d', '5,289' ) would parse to 5.
$placeholder = str_replace( '%d', number_format_i18n( $count ), $placeholder_template );

$items_opts    = $block_service->get_page_options( $items_page_id );
$auctions_opts = $block_service->get_page_options( $auctions_page_id );

$wrapper_args = array(
	'class'                   => 'wp-block-aucteeno-search',
	'data-default-type'       => $default_type,
	'data-debounce-ms'        => (string) $debounce_ms,
	'data-recent-timeout-sec' => (string) $recent_timeout_sec,
	'data-items-per-page'     => (string) $items_opts['perPage'],
	'data-items-order-by'     => $items_opts['orderBy'],
	'data-items-page-url'     => $items_opts['pageUrl'],
	'data-auctions-per-page'  => (string) $auctions_opts['perPage'],
	'data-auctions-order-by'  => $auctions_opts['orderBy'],
	'data-auctions-page-url'  => $auctions_opts['pageUrl'],
);

if ( $disable_live ) {
	// Nothing on the page will fetch, so the per-user nonce is dead weight —
	// omitting it keeps the block's markup identical for every visitor and
	// therefore safe to serve from a full-page cache.
	$wrapper_args['data-disable-live-results'] = '1';
} else {
	$wrapper_args['data-rest-root'] = esc_url_raw( rest_url( 'aucteeno/v1/' ) );
	// The list endpoints are public. A nonce cached into an anonymous page would expire and 403.
	if ( is_user_logged_in() ) {
		$wrapper_args['data-rest-nonce'] = wp_create_nonce( 'wp_rest' );
	}
}

if ( $filter_fields ) {
	// get_block_wrapper_attributes() escapes the value.
	$wrapper_args['data-filter-fields'] = wp_json_encode( $filter_fields );
}

/** This filter is documented in blocks/product-cta/render.php */
if ( apply_filters( 'aucteeno_analytics_events_enabled', false ) ) {
	$wrapper_args['data-analytics'] = '1';
}

$wrapper_attrs = get_block_wrapper_attributes( $wrapper_args );
?>
<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes returns escaped output ?>>
	<button type="button"
			class="wp-block-aucteeno-search__trigger"
			aria-label="<?php esc_attr_e( 'Open search', 'aucteeno' ); ?>"
			aria-haspopup="dialog"
			data-original-placeholder="<?php echo esc_attr( $placeholder ); ?>">
		<span class="wp-block-aucteeno-search__placeholder"><?php echo esc_html( $placeholder ); ?></span>
		<span class="wp-block-aucteeno-search__submit" aria-hidden="true">
			<svg class="wp-block-aucteeno-search__icon" aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27a6.5 6.5 0 1 0-.7.7l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0A4.5 4.5 0 1 1 14 9.5 4.5 4.5 0 0 1 9.5 14z"/></svg>
		</span>
	</button>
</div>
