/**
 * Tests for the product CTA outbound click tracking.
 */
import { buildOutboundParams, onSubmit } from '../src/view';

function outboundForm( dataset = {}, fields = {} ) {
	const form = document.createElement( 'form' );
	form.setAttribute(
		'action',
		'https://auctioneer.example.com/auction/270127'
	);
	form.setAttribute( 'method', 'get' );
	form.setAttribute( 'data-aucteeno-outbound', '1' );
	Object.entries( dataset ).forEach( ( [ key, value ] ) => {
		form.dataset[ key ] = value;
	} );
	Object.entries( fields ).forEach( ( [ name, value ] ) => {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		form.appendChild( input );
	} );
	document.body.appendChild( form );
	return form;
}

describe( 'product-cta outbound tracking', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		delete window.gtag;
	} );

	test( 'buildOutboundParams carries destination, ids and brand host', () => {
		const form = outboundForm(
			{
				linkKind: 'lot',
				sellerId: 'S1',
				sellerName: 'Purple Wave',
				auctionId: 'C1',
				auctionTitle: 'Spring sale',
				itemId: 'I1',
			},
			{ utm_source: 'GlobalAuctionGuide', utm_medium: 'syndication' }
		);

		expect( buildOutboundParams( form ) ).toEqual( {
			link_url:
				'https://auctioneer.example.com/auction/270127?utm_source=GlobalAuctionGuide&utm_medium=syndication',
			link_domain: 'auctioneer.example.com',
			link_kind: 'lot',
			seller_id: 'S1',
			seller_name: 'Purple Wave',
			auction_id: 'C1',
			auction_title: 'Spring sale',
			item_id: 'I1',
			brand_host: window.location.hostname,
			transport_type: 'beacon',
		} );
	} );

	test( 'buildOutboundParams leaves out ids the form does not carry', () => {
		const params = buildOutboundParams(
			outboundForm( { linkKind: 'auction' } )
		);

		expect( params.link_kind ).toBe( 'auction' );
		expect( params ).not.toHaveProperty( 'seller_id' );
		expect( params ).not.toHaveProperty( 'item_id' );
	} );

	test( 'submit of an outbound form sends one outbound_click event', () => {
		window.gtag = jest.fn();
		const form = outboundForm( { linkKind: 'lot', itemId: 'I1' } );

		onSubmit( { target: form } );

		expect( window.gtag ).toHaveBeenCalledTimes( 1 );
		expect( window.gtag ).toHaveBeenCalledWith(
			'event',
			'outbound_click',
			expect.objectContaining( { item_id: 'I1', link_kind: 'lot' } )
		);
	} );

	test( 'other forms are ignored', () => {
		window.gtag = jest.fn();
		const form = document.createElement( 'form' );
		document.body.appendChild( form );

		onSubmit( { target: form } );

		expect( window.gtag ).not.toHaveBeenCalled();
	} );

	test( 'without gtag nothing is sent and nothing throws', () => {
		const form = outboundForm( { linkKind: 'lot' } );

		expect( () => onSubmit( { target: form } ) ).not.toThrow();
	} );

	test( 'a failing gtag never breaks the submit', () => {
		window.gtag = jest.fn( () => {
			throw new Error( 'blocked' );
		} );
		const form = outboundForm( { linkKind: 'lot' } );

		expect( () => onSubmit( { target: form } ) ).not.toThrow();
	} );
} );
