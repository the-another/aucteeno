/**
 * Tests for Aucteeno Query Loop Block - view script.
 */

jest.mock( '@wordpress/interactivity', () => ( { store: jest.fn() } ), {
	virtual: true,
} );

const { buildUrl, updateURL } = require( '../src/view' );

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
