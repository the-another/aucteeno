/**
 * Product CTA - outbound click tracking.
 *
 * The bidding button is a GET form that opens the auctioneer's own page in a
 * new tab. When such a form (marked data-aucteeno-outbound) is submitted, this
 * reports a GA4 `outbound_click` event with the listing's identity, read from
 * the form's data- attributes, and the destination, read from the form itself.
 *
 * It never blocks or delays the submit, and does nothing when gtag is absent
 * (no GA tag, or analytics not consented), so tracking follows the same
 * consent as the GA tag. GA4's own form_submit event still fires alongside.
 */

const DATA_KEYS = [
	[ 'linkKind', 'link_kind' ],
	[ 'sellerId', 'seller_id' ],
	[ 'sellerName', 'seller_name' ],
	[ 'auctionId', 'auction_id' ],
	[ 'auctionTitle', 'auction_title' ],
	[ 'itemId', 'item_id' ],
];

/**
 * The URL the browser opens: the form's action plus its fields as the query.
 *
 * @param {HTMLFormElement} form Outbound form.
 * @return {URL|null} Destination, or null when the action is not a valid URL.
 */
function destinationOf( form ) {
	let url;
	try {
		url = new URL(
			form.getAttribute( 'action' ) || '',
			window.location.href
		);
	} catch {
		return null;
	}
	const fields = new window.FormData( form );
	for ( const [ name, value ] of fields.entries() ) {
		if ( typeof value === 'string' ) {
			url.searchParams.set( name, value );
		}
	}
	return url;
}

/**
 * Build the outbound_click parameters for a form. Empty values are left out.
 *
 * @param {HTMLFormElement} form Outbound form.
 * @return {Object} Event parameters.
 */
function buildOutboundParams( form ) {
	const params = {};
	const destination = destinationOf( form );
	if ( destination ) {
		params.link_url = destination.toString();
		params.link_domain = destination.hostname;
	}
	for ( const [ datasetKey, paramKey ] of DATA_KEYS ) {
		const value = form.dataset[ datasetKey ];
		if ( value ) {
			params[ paramKey ] = value;
		}
	}
	params.brand_host = window.location.hostname;
	params.transport_type = 'beacon';
	return params;
}

/**
 * Submit listener: report outbound forms, ignore everything else.
 *
 * @param {SubmitEvent} event Submit event.
 */
function onSubmit( event ) {
	const form = event.target;
	if (
		! ( form instanceof window.HTMLFormElement ) ||
		! form.hasAttribute( 'data-aucteeno-outbound' ) ||
		typeof window.gtag !== 'function'
	) {
		return;
	}
	try {
		window.gtag( 'event', 'outbound_click', buildOutboundParams( form ) );
	} catch {
		// Analytics must never break the bidding button.
	}
}

/**
 * Attach one document-level listener, so forms rendered later (query loops,
 * modals) are covered too. Safe to call more than once.
 *
 * @param {Document} doc Document to listen on.
 */
function initOutboundTracking( doc = document ) {
	if ( doc.__aucteenoOutboundTracking ) {
		return;
	}
	doc.__aucteenoOutboundTracking = true;
	doc.addEventListener( 'submit', onSubmit, true );
}

initOutboundTracking();

export { buildOutboundParams, initOutboundTracking, onSubmit };
