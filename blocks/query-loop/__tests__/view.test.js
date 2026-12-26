/**
 * Tests for Aucteeno Query Loop Block - view script.
 */

jest.mock( '@wordpress/interactivity', () => ( { store: jest.fn() } ), {
	virtual: true,
} );

const { buildUrl, fetchItems, updateURL } = require( '../src/view' );

const context = {
	restUrl: 'http://localhost/wp-json/aucteeno/v1/items',
	perPage: 12,
	orderBy: 'ending_soon',
	includeExpired: false,
};

describe( 'buildUrl', () => {
	it( 'carries the extra query', () => {
		const url = buildUrl(
			{ ...context, extraQuery: { gs_max_price: '500' } },
			2
		);
		expect( url.searchParams.get( 'gs_max_price' ) ).toBe( '500' );
	} );

	it( 'is unchanged without an extra query', () => {
		expect( buildUrl( context, 2 ).toString() ).toBe(
			'http://localhost/wp-json/aucteeno/v1/items?page=2&per_page=12&sort=ending_soon&format=html&include_expired=0'
		);
	} );
} );

describe( 'fetchItems', () => {
	beforeEach( () => {
		global.fetch = jest.fn( () =>
			Promise.resolve( { ok: true, json: () => Promise.resolve( {} ) } )
		);
	} );
	afterEach( () => {
		delete global.fetch;
	} );

	const headers = () => global.fetch.mock.calls[ 0 ][ 1 ].headers;

	it( 'sends the nonce header when the page has one', async () => {
		await fetchItems( { ...context, restNonce: 'n' }, 2 );
		expect( headers() ).toEqual( { 'X-WP-Nonce': 'n' } );
	} );

	it( 'sends no nonce header without a nonce', async () => {
		await fetchItems( { ...context, restNonce: '' }, 2 );
		expect( headers() ).toEqual( {} );
	} );
} );

describe( 'updateURL', () => {
	const current = () => window.location.pathname + window.location.search;

	beforeEach( () => {
		window.history.pushState(
			{},
			'',
			'/shop/?s=deere&gs_max_price=500&x=1'
		);
	} );

	it( 'keeps the search and the extra query', () => {
		updateURL( 2, { gs_max_price: '500' } );
		expect( current() ).toBe( '/shop/page/2/?s=deere&gs_max_price=500' );

		updateURL( 1, { gs_max_price: '500' } );
		expect( current() ).toBe( '/shop/?s=deere&gs_max_price=500' );
	} );

	it( 'is unchanged without an extra query', () => {
		updateURL( 2 );
		expect( current() ).toBe( '/shop/page/2/?s=deere' );
	} );

	it( 'keeps the keyword', () => {
		window.history.pushState( {}, '', '/shop/?keyword=deere&x=1' );
		updateURL( 2 );
		expect( current() ).toBe( '/shop/page/2/?keyword=deere' );
	} );
} );

describe( 'updateURL with expired listings', () => {
	it( 'keeps expired mode across pages', () => {
		window.history.pushState( {}, '', '/search-items/?keyword=x&expired=1' );
		updateURL( 2 );
		expect( window.location.search ).toBe( '?keyword=x&expired=1' );
	} );
} );
