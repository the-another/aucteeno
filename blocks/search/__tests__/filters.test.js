/**
 * Tests for the filters inside the search modal.
 */

/* eslint-env jest */
/* global localStorage */
jest.mock( '../src/style.scss', () => ( {} ), { virtual: true } );

import { SearchBlock, readRecent, writeLast } from '../src/view';
import { toRange } from '../src/date-range';
import { Filters } from '../src/filters';

const FIELDS = [
	{
		key: 'gs_cat',
		type: 'select',
		label: 'Category <img>',
		types: [ 'items', 'auctions' ],
		options: [ { value: '5', label: '<b>Five</b>' } ],
	},
	{ key: 'gs_max_price', type: 'number', label: 'Max', types: [ 'items' ] },
	{
		type: 'daterange',
		label: 'Closing',
		types: [ 'items', 'auctions' ],
		from_key: 'gs_ends_from',
		to_key: 'gs_ends_to',
	},
];

function makeBlock( data = {} ) {
	const root = document.createElement( 'div' );
	root.className = 'wp-block-aucteeno-search';
	Object.assign( root.dataset, {
		defaultType: 'items',
		debounceMs: '0',
		restRoot: '/wp-json/aucteeno/v1/',
		itemsPageUrl: '/item-search/',
		auctionsPageUrl: '/auction-search/',
		filterFields: JSON.stringify( FIELDS ),
		...data,
	} );
	root.innerHTML =
		'<button class="wp-block-aucteeno-search__trigger"><span class="wp-block-aucteeno-search__placeholder"></span></button>';
	document.body.appendChild( root );
	const block = new SearchBlock( root );
	block.navigate = jest.fn();
	return block;
}

const control = ( block, name ) =>
	block.modal.root.querySelector( `[data-filter="${ name }"]` );

function set( block, name, value ) {
	const el = control( block, name );
	el.value = value;
	el.dispatchEvent( new Event( el.type === 'number' ? 'input' : 'change' ) );
}

const flush = () => jest.advanceTimersByTimeAsync( 1 );
const lastUrl = () => global.fetch.mock.calls.at( -1 )[ 0 ];
const gsArgs = ( url ) =>
	Object.fromEntries(
		[ ...new URL( url, 'http://localhost' ).searchParams ].filter(
			( [ key ] ) => key.startsWith( 'gs_' ) || key === 'keyword'
		)
	);

describe( 'search modal filters', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		localStorage.clear();
		window.history.replaceState( {}, '', '/' );
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [],
		} );
	} );

	afterEach( () => {
		SearchBlock.openInstance?.close();
		document.body.innerHTML = '';
		jest.useRealTimers();
		delete global.fetch;
	} );

	it( 'renders nothing extra without fields', () => {
		const block = makeBlock( { filterFields: '' } );
		block.open();
		expect(
			block.modal.root.querySelector( '[data-filter], select' )
		).toBeNull();
	} );

	it( 'renders controls between input and results, with escaped labels', () => {
		const block = makeBlock();
		block.open();
		const box = block.modal.root.querySelector(
			'.aucteeno-search-modal__filters'
		);
		expect( box.previousElementSibling.className ).toContain( 'status' );
		expect( box.nextElementSibling ).toBe( block.modal.results );
		expect( box.querySelector( 'img, b' ) ).toBeNull();
		expect( box.textContent ).toContain( 'Category <img>' );
		expect( control( block, 'gs_cat' ).options[ 1 ].text ).toBe(
			'<b>Five</b>'
		);
	} );

	it( 'refetches on change, with an empty term, and shows only fields of the type', async () => {
		const block = makeBlock();
		block.open();
		set( block, 'gs_cat', '5' );
		set( block, 'gs_max_price', '500' );
		await flush();
		expect( gsArgs( lastUrl() ) ).toEqual( {
			gs_cat: '5',
			gs_max_price: '500',
		} );
		expect( block.modal.results.textContent ).toContain(
			'No results for these filters'
		);

		block.setActiveType( 'auctions' );
		await flush();
		expect(
			control( block, 'gs_max_price' ).closest( '[hidden]' )
		).not.toBeNull();
		expect( gsArgs( lastUrl() ) ).toEqual( { gs_cat: '5' } );
	} );

	it( 'sends the nonce header only when the page has one', async () => {
		const anonymous = makeBlock();
		anonymous.open();
		set( anonymous, 'gs_cat', '5' );
		await flush();
		expect( global.fetch.mock.calls.at( -1 )[ 1 ].headers ).toEqual( {} );

		const member = makeBlock( { restNonce: 'n' } );
		member.open();
		set( member, 'gs_cat', '5' );
		await flush();
		expect( global.fetch.mock.calls.at( -1 )[ 1 ].headers ).toEqual( {
			'X-WP-Nonce': 'n',
		} );
	} );

	it( 'submits filters without a term and keeps recent searches keyword-only', async () => {
		const block = makeBlock();
		block.open();
		set( block, 'closing', 'day' );
		set( block, 'day', '2027-03-14' );
		block.submitSearch();
		const range = toRange( 'day', '2027-03-14' );
		const url = block.navigate.mock.calls[ 0 ][ 0 ];
		expect( new URL( url ).pathname ).toBe( '/item-search/' );
		expect( gsArgs( url ) ).toEqual( {
			gs_ends_from: String( range.from ),
			gs_ends_to: String( range.to ),
		} );
		expect( readRecent() ).toEqual( [] );
	} );

	it( 'adds filters to the view all link', async () => {
		global.fetch.mockResolvedValue( {
			ok: true,
			json: async () => [ { title: 'x', ends_at: 0 } ],
		} );
		const block = makeBlock();
		block.open();
		block.modal.input.value = 'deere';
		set( block, 'gs_cat', '5' );
		await flush();
		expect( gsArgs( block.modal.viewAll.href ) ).toEqual( {
			keyword: 'deere',
			gs_cat: '5',
		} );
	} );

	it( 'fills the controls from the URL and ignores the stored keyword', async () => {
		writeLast( 'old', 'items' );
		const march = toRange( 'month', '2027-03' );
		window.history.replaceState(
			{},
			'',
			`/auction-search/?gs_cat=5&gs_ends_from=${ march.from }&gs_ends_to=${ march.to }`
		);
		const block = makeBlock();
		block.open();
		await flush();
		expect( block.activeType ).toBe( 'auctions' );
		expect( block.modal.input.value ).toBe( '' );
		expect( control( block, 'gs_cat' ).value ).toBe( '5' );
		expect( control( block, 'closing' ).value ).toBe( 'month' );
		expect( control( block, 'month' ).value ).toBe( '2027-03' );
		expect( control( block, 'day' ).closest( 'label' ).hidden ).toBe(
			true
		);
		expect( gsArgs( lastUrl() ) ).toEqual( {
			gs_cat: '5',
			gs_ends_from: String( march.from ),
			gs_ends_to: String( march.to ),
		} );
	} );

	it( 'clears all filters', async () => {
		window.history.replaceState( {}, '', '/?gs_cat=5&gs_max_price=9' );
		const block = makeBlock();
		block.open();
		const clear = block.modal.root.querySelector(
			'.aucteeno-search-modal__filters-clear'
		);
		expect( clear.hidden ).toBe( false );
		clear.click();
		await flush();
		expect( control( block, 'gs_cat' ).value ).toBe( '' );
		expect( control( block, 'gs_max_price' ).value ).toBe( '' );
		expect( clear.hidden ).toBe( true );
		expect( block.modal.results.textContent ).toContain( 'Start typing' );
	} );

	it( 'keeps the closing control working after clearing', () => {
		const filters = new Filters( FIELDS, new URLSearchParams() );
		const onChange = jest.fn();
		const box = filters.build( onChange, jest.fn() );
		const change = ( name, value ) => {
			const el = box.querySelector( `[data-filter="${ name }"]` );
			el.value = value;
			el.dispatchEvent( new Event( 'change' ) );
		};
		box.querySelector( '.aucteeno-search-modal__filters-clear' ).click();
		onChange.mockClear();

		change( 'closing', 'month' );
		change( 'month', '2027-03' );

		const march = toRange( 'month', '2027-03' );
		expect( filters.params() ).toEqual( [
			[ 'gs_ends_from', march.from ],
			[ 'gs_ends_to', march.to ],
		] );
		expect( onChange ).toHaveBeenCalledTimes( 2 );
	} );

	it.each( [ '0', '0x10', 'Infinity', '1e3', '-1', '9'.repeat( 400 ) ] )(
		'does not filter by the number %s',
		( value ) => {
			window.history.replaceState( {}, '', `/?gs_max_price=${ value }` );
			const block = makeBlock();
			block.open();
			expect( block.filters.params() ).toEqual( [] );
			expect( block.modal.results.textContent ).toContain(
				'Start typing'
			);
		}
	);

	it( 'shows a loading line, not "no results", until URL filters are fetched', async () => {
		window.history.replaceState( {}, '', '/?gs_cat=5' );
		const block = makeBlock();
		block.open();
		expect( block.modal.results.textContent ).toBe( 'Loading…' );
		await flush();
		expect( block.modal.results.textContent ).toContain( 'No results' );
	} );

	it( 'disables the controls while redirecting', () => {
		const block = makeBlock();
		block.open();
		set( block, 'gs_cat', '5' );
		block.submitSearch();
		expect( control( block, 'gs_cat' ).disabled ).toBe( true );
		block.clearBusy();
		expect( control( block, 'gs_cat' ).disabled ).toBe( false );
	} );
} );
