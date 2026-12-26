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

	describe( 'ordering field', () => {
		const ORDER = {
			key: 'gs_order',
			type: 'select',
			label: 'Order by',
			types: [ 'items', 'auctions' ],
			empty_label: 'Closing: longest',
			ordering: true,
			options: [ { value: 'soonest', label: 'Closing: soonest' } ],
		};
		const make = () =>
			makeBlock( {
				filterFields: JSON.stringify( [ FIELDS[ 0 ], ORDER ] ),
			} );
		const clearButton = ( block ) =>
			block.modal.root.querySelector(
				'.aucteeno-search-modal__filters-clear'
			);

		it( 'names its empty choice and leaves it out of the URL', () => {
			const block = make();
			block.open();
			const options = [ ...control( block, 'gs_order' ).options ];
			expect( options.map( ( o ) => [ o.value, o.text ] ) ).toEqual( [
				[ '', 'Closing: longest' ],
				[ 'soonest', 'Closing: soonest' ],
			] );
			expect( control( block, 'gs_cat' ).options[ 0 ].text ).toBe(
				'Any'
			);
			expect( block.viewAllUrl( 'x', 'items' ) ).not.toContain(
				'gs_order'
			);
		} );

		it( 'is sent with live results and the results page, without offering to clear', async () => {
			const block = make();
			block.open();
			set( block, 'gs_order', 'soonest' );
			await flush();
			expect( gsArgs( lastUrl() ) ).toEqual( { gs_order: 'soonest' } );
			expect( gsArgs( block.viewAllUrl( '', 'items' ) ) ).toEqual( {
				gs_order: 'soonest',
			} );
			expect( clearButton( block ).hidden ).toBe( true );
		} );

		it( 'is filled from the URL and survives clearing filters', async () => {
			window.history.replaceState(
				{},
				'',
				'/?gs_cat=5&gs_order=soonest'
			);
			const block = make();
			block.open();
			expect( control( block, 'gs_order' ).value ).toBe( 'soonest' );
			expect( clearButton( block ).hidden ).toBe( false );
			clearButton( block ).click();
			await flush();
			expect( control( block, 'gs_cat' ).value ).toBe( '' );
			expect( control( block, 'gs_order' ).value ).toBe( 'soonest' );
			expect( clearButton( block ).hidden ).toBe( true );
			expect( gsArgs( lastUrl() ) ).toEqual( { gs_order: 'soonest' } );
		} );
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

describe( 'live search loader and result rows', () => {
	const NOW = 1_800_000_000;
	const row = ( over = {} ) => ( {
		title: 'Tractor',
		image_url: '/t.jpg',
		permalink: '/t/',
		ends_at: NOW + 3600,
		ends_date: '28/10/2027',
		location: 'Kansas, US',
		seller_name: 'Millers <Auction> Co',
		seller_logo: '/logo.png',
		...over,
	} );
	let answers;
	const answer = async ( rows ) => {
		answers.shift()( { ok: true, json: async () => rows } );
		await jest.advanceTimersByTimeAsync( 0 );
	};
	const type = async ( block, value ) => {
		block.modal.input.value = value;
		block.modal.input.dispatchEvent( new Event( 'input' ) );
		await flush();
	};
	const find = ( block, name ) =>
		block.modal.root.querySelector( `.aucteeno-search-modal__${ name }` );
	const loading = ( block ) => ( {
		spinner: ! find( block, 'spinner' ).hidden,
		busy: find( block, 'results' ).getAttribute( 'aria-busy' ),
		live: find( block, 'live' ).textContent,
	} );
	const ON = { spinner: true, busy: 'true', live: 'Searching…' };
	const OFF = { spinner: false, busy: 'false', live: '' };
	const open = () => {
		const block = makeBlock( { filterFields: '', debounceMs: '100' } );
		block.open();
		return block;
	};

	beforeEach( () => {
		jest.useFakeTimers( { now: NOW * 1000 } );
		localStorage.clear();
		window.history.replaceState( {}, '', '/' );
		answers = [];
		global.fetch = jest.fn(
			() => new Promise( ( resolve ) => answers.push( resolve ) )
		);
	} );

	afterEach( () => {
		SearchBlock.openInstance?.close();
		document.body.innerHTML = '';
		jest.useRealTimers();
		delete global.fetch;
	} );

	it( 'shows from the keystroke until the answer, keeping the old rows', async () => {
		const block = open();
		await type( block, 'tra' );
		expect( loading( block ) ).toEqual( ON );
		expect( find( block, 'results' ).textContent ).toBe( 'Loading…' );
		await jest.advanceTimersByTimeAsync( 100 );
		await answer( [ row() ] );
		expect( loading( block ) ).toEqual( OFF );

		await type( block, 'trac' );
		expect( loading( block ) ).toEqual( ON );
		expect( find( block, 'result' ) ).not.toBeNull();
		expect(
			find( block, 'results' ).classList.contains( 'is-loading' )
		).toBe( true );
	} );

	it( 'does not show a stale "no results" while the next search is pending', async () => {
		const block = open();
		await type( block, 'x' );
		await jest.advanceTimersByTimeAsync( 100 );
		await type( block, 'xy' );
		// The answer to "x" arrives late.
		await answer( [] );
		expect( loading( block ) ).toEqual( ON );
		expect( find( block, 'no-results' ) ).toBeNull();
	} );

	it( 'stops when the text is emptied', async () => {
		const block = open();
		await type( block, 'x' );
		await type( block, '' );
		expect( loading( block ) ).toEqual( OFF );
		expect( find( block, 'results' ).textContent ).not.toBe( 'Loading…' );
	} );

	const shown = async ( over ) => {
		const block = open();
		await type( block, 'tra' );
		await jest.advanceTimersByTimeAsync( 100 );
		await answer( [ row( over ) ] );
		return block;
	};

	it.each( [
		[ 7 * 86400 + 60, 'Ends on', '28/10/2027' ],
		[ 6 * 86400, 'Ends in', '6d 0h' ],
	] )( 'shows %s seconds ahead as "%s"', async ( ahead, label, value ) => {
		const block = await shown( { ends_at: NOW + ahead } );
		expect( find( block, 'result-countdown-label' ).textContent ).toBe(
			label
		);
		expect( find( block, 'result-countdown-value' ).textContent ).toBe(
			value
		);
	} );

	it( 'names the auctioneer beside a small logo', async () => {
		const block = await shown();
		expect( find( block, 'result-seller' ).textContent ).toBe(
			'Millers <Auction> Co'
		);
		const logo = find( block, 'result-seller-logo' );
		expect( logo.getAttribute( 'src' ) ).toBe( '/logo.png' );
		logo.dispatchEvent( new Event( 'error' ) );
		expect( find( block, 'result-seller-logo' ) ).toBeNull();
	} );

	it.each( [
		[ { seller_logo: '' }, true ],
		[ { seller_name: '' }, false ],
	] )( 'leaves out what %j does not have', async ( over, named ) => {
		const block = await shown( over );
		expect( find( block, 'result-seller-logo' ) ).toBeNull();
		expect( !! find( block, 'result-seller' ) ).toBe( named );
	} );
} );

describe( 'page scroll behind the modal', () => {
	const body = () => document.body.style;
	let scrollTo;

	beforeEach( () => {
		localStorage.clear();
		window.history.replaceState( {}, '', '/' );
		window.scrollY = 500;
		scrollTo = jest.spyOn( window, 'scrollTo' ).mockImplementation();
		// A scrollbar 15px wide.
		jest.spyOn(
			document.documentElement,
			'clientWidth',
			'get'
		).mockReturnValue( window.innerWidth - 15 );
	} );

	afterEach( () => {
		SearchBlock.openInstance?.close();
		document.body.innerHTML = '';
		document.body.removeAttribute( 'style' );
		window.scrollY = 0;
		jest.restoreAllMocks();
	} );

	it.each( [
		[
			'the close button',
			( b ) => b.modal.root.querySelector( 'button[data-action]' ),
		],
		[
			'the backdrop',
			( b ) => b.modal.root.querySelector( 'div[data-action]' ),
		],
		[ 'Escape', null ],
	] )( 'is locked while open and restored by %s', ( name, target ) => {
		document.body.style.color = 'red';
		const block = makeBlock();
		block.open();
		expect( body().position ).toBe( 'fixed' );
		expect( body().top ).toBe( '-500px' );
		expect( body().overflow ).toBe( 'hidden' );
		expect( body().paddingRight ).toBe( '15px' );

		if ( target ) {
			target( block ).click();
		} else {
			document.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Escape' } )
			);
		}
		expect( body().position ).toBe( '' );
		expect( body().paddingRight ).toBe( '' );
		expect( body().color ).toBe( 'red' );
		expect( scrollTo ).toHaveBeenCalledWith( {
			top: 500,
			behavior: 'instant',
		} );
	} );

	it( 'stays restorable when a second search box takes over', () => {
		const first = makeBlock();
		const second = makeBlock();
		first.open();
		window.scrollY = 0;
		scrollTo.mockImplementation( () => {
			window.scrollY = 500;
		} );
		second.open();
		expect( body().top ).toBe( '-500px' );
		second.close();
		expect( body().position ).toBe( '' );
	} );
} );
