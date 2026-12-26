/**
 * Tests for Aucteeno Search Block - View runtime (modal scaffold).
 */

/* eslint-env jest */
/* global localStorage, KeyboardEvent */
jest.mock( '../src/style.scss', () => ( {} ), { virtual: true } );

import {
	SearchBlock,
	STORAGE_KEY_RECENT,
	STORAGE_KEY_LAST,
	pushRecent,
	readRecent,
	trackSearch,
} from '../src/view';

function makeRoot() {
	const root = document.createElement( 'div' );
	root.className = 'wp-block-aucteeno-search';
	root.dataset.defaultType = 'items';
	root.dataset.debounceMs = '0';
	root.dataset.recentTimeoutSec = '10';
	root.dataset.itemsPerPage = '25';
	root.dataset.itemsOrderBy = 'ending_soon';
	root.dataset.itemsPageUrl = '';
	root.dataset.auctionsPerPage = '25';
	root.dataset.auctionsOrderBy = 'ending_soon';
	root.dataset.auctionsPageUrl = '';
	root.dataset.restRoot = '/wp-json/aucteeno/v1/';
	root.dataset.restNonce = 'x';
	root.innerHTML =
		'<button class="wp-block-aucteeno-search__trigger">Open</button>';
	document.body.appendChild( root );
	return root;
}

describe( 'Aucteeno Search modal scaffold', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	it( 'opens a modal on open()', () => {
		const block = new SearchBlock( makeRoot() );
		block.open();
		expect(
			document.querySelector( '.aucteeno-search-modal' )
		).not.toBeNull();
	} );

	it( 'closes on Escape', () => {
		const block = new SearchBlock( makeRoot() );
		block.open();
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Escape' } )
		);
		expect( document.querySelector( '.aucteeno-search-modal' ) ).toBeNull();
	} );

	it( 'returns focus to trigger on close', () => {
		const root = makeRoot();
		const block = new SearchBlock( root );
		block.open();
		block.close();
		expect( document.activeElement ).toBe(
			root.querySelector( '.wp-block-aucteeno-search__trigger' )
		);
	} );

	it( 'closes any other open modal when a second block opens (singleton)', () => {
		const a = new SearchBlock( makeRoot() );
		const b = new SearchBlock( makeRoot() );
		a.open();
		b.open();
		expect(
			document.querySelectorAll( '.aucteeno-search-modal' ).length
		).toBe( 1 );
	} );

	it( 'scrolls the results back to the top for a new answer', () => {
		const block = new SearchBlock( makeRoot() );
		block.open();
		block.modal.results.scrollTop = 200;
		block.renderResults(
			[ { title: 'x', ends_at: 0 } ],
			'lamp',
			'items'
		);
		expect( block.modal.results.scrollTop ).toBe( 0 );
		block.close();
	} );

	it( 'shows empty state when input is empty', () => {
		const block = new SearchBlock( makeRoot() );
		block.open();
		expect(
			document.querySelector( '.aucteeno-search-modal__empty' )
		).not.toBeNull();
	} );

	it( 'modal DOM tab order matches: input → type-toggle → results → view-all → close', () => {
		const block = new SearchBlock( makeRoot() );
		block.open();
		// Inject a fake result row.
		block.modal.results.innerHTML =
			'<li class="aucteeno-search-modal__result" tabindex="0">row</li>';
		block.modal.viewAll.hidden = false;

		const focusables = [
			...block.modal.root.querySelectorAll(
				'input, button, a, [tabindex]:not([tabindex="-1"])'
			),
		];
		const labels = focusables
			.map( ( el ) => {
				if ( el.matches( '.aucteeno-search-modal__input' ) ) {
					return 'input';
				}
				if ( el.matches( '[role="radio"]' ) ) {
					return 'toggle';
				}
				if ( el.matches( '.aucteeno-search-modal__result' ) ) {
					return 'result';
				}
				if ( el.matches( '.aucteeno-search-modal__view-all' ) ) {
					return 'view-all';
				}
				if ( el.matches( '.aucteeno-search-modal__close' ) ) {
					return 'close';
				}
				return null;
			} )
			.filter( Boolean );

		expect( labels.indexOf( 'input' ) ).toBeLessThan(
			labels.indexOf( 'toggle' )
		);
		expect( labels.indexOf( 'toggle' ) ).toBeLessThan(
			labels.indexOf( 'result' )
		);
		expect( labels.indexOf( 'result' ) ).toBeLessThan(
			labels.indexOf( 'view-all' )
		);
		expect( labels.indexOf( 'view-all' ) ).toBeLessThan(
			labels.indexOf( 'close' )
		);
	} );
} );

describe( 'Aucteeno Search modal: debounce + fetch + render', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
		jest.useRealTimers();
		delete global.fetch;
	} );

	it( 'debounces input and fires one fetch', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '50';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		block.onInputChange( 'a' );
		block.onInputChange( 'ab' );
		block.onInputChange( 'abc' );
		await new Promise( ( r ) => setTimeout( r, 80 ) );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'switching type re-runs fetch with current text', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'foo';
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		block.setActiveType( 'auctions' );
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( global.fetch.mock.calls[ 0 ][ 0 ].toString() ).toMatch(
			/\/auctions\?.*search=foo/
		);
	} );

	it( 'discards stale fetch responses', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const block = new SearchBlock( root );
		block.open();
		let resolveFirst;
		global.fetch = jest
			.fn()
			.mockImplementationOnce(
				() =>
					new Promise( ( r ) => {
						resolveFirst = r;
					} )
			)
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => [
					{
						id: 2,
						title: 'Two',
						image_url: '',
						ends_at: 0,
						permalink: '#two',
					},
				],
			} );
		block.fetchNow( 'first' );
		await Promise.resolve();
		block.fetchNow( 'second' );
		await new Promise( ( r ) => setTimeout( r, 10 ) );
		resolveFirst( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'One',
					image_url: '',
					ends_at: 0,
					permalink: '#one',
				},
			],
		} );
		await new Promise( ( r ) => setTimeout( r, 10 ) );
		const titles = [
			...document.querySelectorAll(
				'.aucteeno-search-modal__result-title'
			),
		].map( ( e ) => e.textContent );
		expect( titles ).toEqual( [ 'Two' ] );
	} );

	it( 'sets view-all href with ?s= when results present and page configured', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#x',
				},
			],
		} );
		await block.fetchNow( 'widget' );
		expect( block.modal.viewAll.hidden ).toBe( false );
		expect( block.modal.viewAll.href ).toContain( '/search-items/' );
		expect( block.modal.viewAll.href ).toContain( 'keyword=widget' );
	} );

	it( 'hides view-all when no page configured', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#x',
				},
			],
		} );
		await block.fetchNow( 'widget' );
		expect( block.modal.viewAll.hidden ).toBe( true );
	} );

	it( 'renders no-results state for empty result set with non-empty query', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		await block.fetchNow( 'nope' );
		expect(
			document.querySelector( '.aucteeno-search-modal__no-results' )
		).not.toBeNull();
	} );
} );

describe( 'Aucteeno Search recent searches', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete global.fetch;
	} );

	it( 'pushRecent dedupes by q+type and caps at 10', () => {
		for ( let i = 0; i < 12; i++ ) {
			pushRecent( 'q' + i, 'items' );
		}
		// re-add an existing entry; should bump to head and not increase length
		pushRecent( 'q5', 'items' );
		const list = readRecent();
		expect( list.length ).toBe( 10 );
		expect( list[ 0 ].q ).toBe( 'q5' );
	} );

	it( 'arms pause timer only after successful non-empty fetch', async () => {
		jest.useFakeTimers();
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.recentTimeoutSec = '2';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#',
				},
			],
		} );
		await block.fetchNow( 'foo' );
		jest.advanceTimersByTime( 2100 );
		const stored = JSON.parse(
			localStorage.getItem( STORAGE_KEY_RECENT ) || '[]'
		);
		expect( stored[ 0 ] ).toEqual(
			expect.objectContaining( { q: 'foo', type: 'items' } )
		);
	} );

	it( 'pause timer is cancelled by new keystroke', async () => {
		jest.useFakeTimers();
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.recentTimeoutSec = '2';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#',
				},
			],
		} );
		await block.fetchNow( 'foo' );
		jest.advanceTimersByTime( 1000 );
		block.onInputChange( 'foob' );
		jest.advanceTimersByTime( 5000 );
		expect( localStorage.getItem( STORAGE_KEY_RECENT ) ).toBeNull();
	} );

	it( 'pause timer is cancelled when modal closes', async () => {
		jest.useFakeTimers();
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.recentTimeoutSec = '2';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#',
				},
			],
		} );
		await block.fetchNow( 'foo' );
		block.close();
		jest.advanceTimersByTime( 5000 );
		expect( localStorage.getItem( STORAGE_KEY_RECENT ) ).toBeNull();
	} );

	it( 'onResultClick persists recent + last and navigates', () => {
		// Stub navigation: jsdom forbids replacing window.location.
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const block = new SearchBlock( makeRoot() );
		block.open();
		const row = {
			id: 1,
			title: 'X',
			image_url: '',
			ends_at: 0,
			permalink: 'https://x/result',
		};
		block.onResultClick( row, 'foo', 'items' );
		const recent = JSON.parse(
			localStorage.getItem( STORAGE_KEY_RECENT ) || '[]'
		);
		const last = JSON.parse(
			localStorage.getItem( STORAGE_KEY_LAST ) || 'null'
		);
		expect( recent[ 0 ] ).toEqual(
			expect.objectContaining( { q: 'foo', type: 'items' } )
		);
		expect( last ).toEqual(
			expect.objectContaining( { q: 'foo', type: 'items' } )
		);
		expect( navigateSpy ).toHaveBeenCalledWith( 'https://x/result' );

		navigateSpy.mockRestore();
	} );

	it( 'renderRecent shows entries; clicking one runs that search', async () => {
		pushRecent( 'widget', 'items' );
		pushRecent( 'gizmo', 'auctions' );

		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const block = new SearchBlock( root );
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		block.open();

		const items = block.modal.root.querySelectorAll(
			'.aucteeno-search-modal__recent-list li'
		);
		expect( items.length ).toBe( 2 );

		// Click the second-most-recent ('widget') — should set type to items and run fetch.
		const btn = items[ 1 ].querySelector( '.recent-q' );
		btn.click();
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( block.activeType ).toBe( 'items' );
		expect( block.modal.input.value ).toBe( 'widget' );
		expect( global.fetch ).toHaveBeenCalled();
	} );

	it( 'recent ✕ removes a single entry', () => {
		pushRecent( 'a', 'items' );
		pushRecent( 'b', 'items' );

		const block = new SearchBlock( makeRoot() );
		block.open();
		const items = block.modal.root.querySelectorAll(
			'.aucteeno-search-modal__recent-list li'
		);
		items[ 0 ].querySelector( '.recent-x' ).click();
		expect( readRecent().length ).toBe( 1 );
		expect( readRecent()[ 0 ].q ).toBe( 'a' );
	} );

	it( 'Clear all empties recent list', () => {
		pushRecent( 'a', 'items' );
		pushRecent( 'b', 'items' );

		const block = new SearchBlock( makeRoot() );
		block.open();
		block.modal.root
			.querySelector( '.aucteeno-search-modal__recent-clear' )
			.click();
		expect( readRecent().length ).toBe( 0 );
	} );
} );

describe( 'Aucteeno Search GA4 search event', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete window.gtag;
	} );

	it( 'submitting a search sends one search event with the term', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		window.gtag = jest.fn();

		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		root.dataset.analytics = '1';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'tractor';
		block.modal.submit.click();

		expect( window.gtag ).toHaveBeenCalledTimes( 1 );
		expect( window.gtag ).toHaveBeenCalledWith( 'event', 'search', {
			search_term: 'tractor',
			search_type: 'items',
			transport_type: 'beacon',
		} );
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'sends nothing unless the block enables analytics', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		window.gtag = jest.fn();

		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'tractor';
		block.modal.submit.click();

		expect( window.gtag ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'trackSearch without gtag, or with a failing gtag, never throws', () => {
		expect( () => trackSearch( 'tractor', 'items' ) ).not.toThrow();
		window.gtag = jest.fn( () => {
			throw new Error( 'blocked' );
		} );
		expect( () => trackSearch( 'tractor', 'items' ) ).not.toThrow();
	} );
} );

describe( 'Aucteeno Search last-term chip', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	it( 'renders chip when last_v1 is present and < 30min old', () => {
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'widgets', type: 'items', ts: Date.now() } )
		);
		const root = makeRoot();
		// trigger needs a placeholder span and an original-placeholder data attr (mirroring render.php).
		root.querySelector( '.wp-block-aucteeno-search__trigger' ).dataset.originalPlaceholder = '12,345 items';
		root.querySelector( '.wp-block-aucteeno-search__trigger' ).innerHTML =
			'<span class="wp-block-aucteeno-search__placeholder">12,345 items</span>';
		new SearchBlock( root );
		expect( root.querySelector( '.aucteeno-search-chip' ) ).not.toBeNull();
	} );

	it( 'suppresses chip when last_v1 is older than 30min', () => {
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'old', type: 'items', ts: Date.now() - 31 * 60 * 1000 } )
		);
		const root = makeRoot();
		root.querySelector( '.wp-block-aucteeno-search__trigger' ).dataset.originalPlaceholder = '12,345 items';
		root.querySelector( '.wp-block-aucteeno-search__trigger' ).innerHTML =
			'<span class="wp-block-aucteeno-search__placeholder">12,345 items</span>';
		new SearchBlock( root );
		expect( root.querySelector( '.aucteeno-search-chip' ) ).toBeNull();
	} );

	it( 'chip ✕ clears last_v1 and restores original placeholder', () => {
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'widgets', type: 'items', ts: Date.now() } )
		);
		const root = makeRoot();
		const trigger = root.querySelector( '.wp-block-aucteeno-search__trigger' );
		trigger.dataset.originalPlaceholder = '12,345 items';
		trigger.innerHTML = '<span class="wp-block-aucteeno-search__placeholder">x</span>';
		new SearchBlock( root );
		root.querySelector( '.aucteeno-search-chip__x' ).click();
		expect( localStorage.getItem( STORAGE_KEY_LAST ) ).toBeNull();
		expect( root.querySelector( '.wp-block-aucteeno-search__placeholder' ).textContent ).toBe(
			'12,345 items'
		);
	} );

	it( 'open() consumes lastChip by pre-filling the input', async () => {
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'widgets', type: 'items', ts: Date.now() } )
		);
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const trigger = root.querySelector( '.wp-block-aucteeno-search__trigger' );
		trigger.dataset.originalPlaceholder = '12,345 items';
		trigger.innerHTML = '<span class="wp-block-aucteeno-search__placeholder">x</span>';
		const block = new SearchBlock( root );
		global.fetch = jest.fn().mockResolvedValue( { ok: true, json: async () => [] } );
		block.open();
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( block.modal.input.value ).toBe( 'widgets' );
		expect( block.lastChip ).toBeNull();
		delete global.fetch;
	} );
} );

describe( 'Aucteeno Search submit button', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'submit button navigates to the results page and persists recent + last', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();

		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		const navigatedUrl = navigateSpy.mock.calls[ 0 ][ 0 ];
		expect( navigatedUrl ).toContain( '/search-items/' );
		expect( navigatedUrl ).toContain( 'keyword=widget' );
		const recent = JSON.parse(
			localStorage.getItem( STORAGE_KEY_RECENT ) || '[]'
		);
		const last = JSON.parse(
			localStorage.getItem( STORAGE_KEY_LAST ) || 'null'
		);
		expect( recent[ 0 ] ).toEqual(
			expect.objectContaining( { q: 'widget', type: 'items' } )
		);
		expect( last ).toEqual(
			expect.objectContaining( { q: 'widget', type: 'items' } )
		);

		navigateSpy.mockRestore();
	} );

	it( 'Enter in the input submits the search', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'gizmo';
		block.modal.input.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
		);
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		expect( navigateSpy.mock.calls[ 0 ][ 0 ] ).toContain(
			'keyword=gizmo'
		);

		navigateSpy.mockRestore();
	} );

	it( 'submit with no results page configured triggers an in-modal fetch instead of navigating', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		block.modal.input.value = 'nopage';
		block.modal.submit.click();
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( global.fetch ).toHaveBeenCalled();
		expect( global.fetch.mock.calls[ 0 ][ 0 ].toString() ).toMatch(
			/search=nopage/
		);
	} );

	it( 'submit with an empty/whitespace query does nothing', () => {
		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest.fn();
		block.modal.input.value = '   ';
		block.modal.submit.click();
		expect( global.fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'Aucteeno Search arrow-key navigation', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	// Opens the modal and injects `n` focusable result rows, returning them.
	function openWithRows( block, n ) {
		block.open();
		block.modal.results.innerHTML = Array.from(
			{ length: n },
			( _, i ) =>
				`<li class="aucteeno-search-modal__result" tabindex="0">row${ i }</li>`
		).join( '' );
		return [
			...block.modal.results.querySelectorAll(
				'.aucteeno-search-modal__result'
			),
		];
	}

	it( 'ArrowDown from the input focuses the first result', () => {
		const block = new SearchBlock( makeRoot() );
		const rows = openWithRows( block, 3 );
		block.modal.input.focus();
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'ArrowDown', cancelable: true } )
		);
		expect( document.activeElement ).toBe( rows[ 0 ] );
	} );

	it( 'ArrowDown moves focus to the next result', () => {
		const block = new SearchBlock( makeRoot() );
		const rows = openWithRows( block, 3 );
		rows[ 0 ].focus();
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'ArrowDown', cancelable: true } )
		);
		expect( document.activeElement ).toBe( rows[ 1 ] );
	} );

	it( 'ArrowDown on the last result clamps (focus stays put)', () => {
		const block = new SearchBlock( makeRoot() );
		const rows = openWithRows( block, 2 );
		rows[ 1 ].focus();
		const event = new KeyboardEvent( 'keydown', {
			key: 'ArrowDown',
			cancelable: true,
		} );
		document.dispatchEvent( event );
		expect( document.activeElement ).toBe( rows[ 1 ] );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'ArrowUp from the first result returns focus to the input', () => {
		const block = new SearchBlock( makeRoot() );
		const rows = openWithRows( block, 3 );
		rows[ 0 ].focus();
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'ArrowUp', cancelable: true } )
		);
		expect( document.activeElement ).toBe( block.modal.input );
	} );

	it( 'ArrowUp moves focus to the previous result', () => {
		const block = new SearchBlock( makeRoot() );
		const rows = openWithRows( block, 3 );
		rows[ 2 ].focus();
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'ArrowUp', cancelable: true } )
		);
		expect( document.activeElement ).toBe( rows[ 1 ] );
	} );
} );

describe( 'Aucteeno Search: live results disabled', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'does not fetch while typing', async () => {
		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.debounceMs = '10';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 50 ) );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'hides the results list and view-all link', () => {
		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		const block = new SearchBlock( root );
		block.open();
		expect( block.modal.results.hidden ).toBe( true );
		expect( block.modal.viewAll.hidden ).toBe( true );
		expect(
			block.modal.root.classList.contains( 'is-live-disabled' )
		).toBe( true );
	} );

	it( 'Enter navigates to the results page without fetching', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		global.fetch = jest.fn();

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		root.dataset.debounceMs = '10';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 50 ) );
		block.modal.input.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
		);

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		expect( navigateSpy.mock.calls[ 0 ][ 0 ] ).toContain(
			'keyword=widget'
		);
		navigateSpy.mockRestore();
	} );

	it( 'switching type does not fetch', async () => {
		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'foo';
		global.fetch = jest.fn();
		block.setActiveType( 'auctions' );
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( global.fetch ).not.toHaveBeenCalled();
		expect( block.activeType ).toBe( 'auctions' );
	} );

	it( 'clicking a recent search navigates instead of fetching', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		global.fetch = jest.fn();
		pushRecent( 'rolex', 'items' );

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.root.querySelector( '.recent-q' ).click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		expect( navigateSpy.mock.calls[ 0 ][ 0 ] ).toContain( 'keyword=rolex' );
		navigateSpy.mockRestore();
	} );

	it( 'pre-fills a stored last term without fetching', () => {
		global.fetch = jest.fn();
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'gizmo', type: 'items', ts: Date.now() } )
		);

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		const block = new SearchBlock( root );
		block.open();

		expect( block.modal.input.value ).toBe( 'gizmo' );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'Aucteeno Search: submit aborts in-flight fetch', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'aborts the pending request when submitting', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		let capturedSignal;
		global.fetch = jest.fn( ( url, opts ) => {
			capturedSignal = opts.signal;
			return new Promise( ( resolve, reject ) => {
				opts.signal.addEventListener( 'abort', () => {
					const err = new Error( 'aborted' );
					err.name = 'AbortError';
					reject( err );
				} );
			} );
		} );

		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 5 ) );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );

		block.modal.submit.click();
		expect( capturedSignal.aborted ).toBe( true );
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'does not render a no-results flash after an abort', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );

		global.fetch = jest.fn(
			( url, opts ) =>
				new Promise( ( resolve, reject ) => {
					opts.signal.addEventListener( 'abort', () => {
						const err = new Error( 'aborted' );
						err.name = 'AbortError';
						reject( err );
					} );
				} )
		);

		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 5 ) );

		block.modal.submit.click();
		await new Promise( ( r ) => setTimeout( r, 5 ) );

		expect( block.modal.results.innerHTML ).not.toContain( 'No results' );
		expect( warnSpy ).not.toHaveBeenCalled();

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'cancels a pending debounce timer on submit', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );

		const root = makeRoot();
		root.dataset.debounceMs = '50';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.onInputChange( 'widget' );
		block.modal.submit.click();
		await new Promise( ( r ) => setTimeout( r, 80 ) );

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		navigateSpy.mockRestore();
	} );

	it( 'empty submit within the debounce window does not leave stale results on screen', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [
				{
					id: 1,
					title: 'X',
					image_url: '',
					ends_at: 0,
					permalink: '#x',
				},
			],
		} );

		const root = makeRoot();
		root.dataset.debounceMs = '50';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();

		// Type a term, let the debounce fire, let the fetch resolve with a result row.
		block.modal.input.value = 'widget';
		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 80 ) );

		expect(
			block.modal.results.querySelectorAll(
				'.aucteeno-search-modal__result'
			).length
		).toBeGreaterThan( 0 );
		expect( block.modal.viewAll.hidden ).toBe( false );

		// Backspace to empty and press Enter within the debounce window.
		block.modal.input.value = '';
		block.onInputChange( '' );
		block.modal.input.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
		);

		// Wait past the debounce interval.
		await new Promise( ( r ) => setTimeout( r, 80 ) );

		expect(
			block.modal.results.querySelector(
				'.aucteeno-search-modal__empty'
			)
		).not.toBeNull();
		expect( block.modal.viewAll.hidden ).toBe( true );
		expect( navigateSpy ).not.toHaveBeenCalled();

		navigateSpy.mockRestore();
	} );
} );

describe( 'Aucteeno Search: core-search fallback when no results page resolves', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
		// A failing expect skips the inline mockRestore calls; restore here so a
		// leaked prototype spy can't pollute the next test's call counts.
		jest.restoreAllMocks();
	} );

	it( 'live disabled + no page URL: submit navigates to core /?s= search instead of doing nothing', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		global.fetch = jest.fn();

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		expect( navigateSpy.mock.calls[ 0 ][ 0 ] ).toContain( '/?s=widget' );

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'warns naming the unresolved items page attribute', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();

		expect( warnSpy ).toHaveBeenCalledTimes( 1 );
		expect( warnSpy.mock.calls[ 0 ].join( ' ' ) ).toContain(
			'viewAllItemsPageId'
		);

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'warns naming the unresolved auctions page attribute for the auctions type', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.auctionsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		block.setActiveType( 'auctions' );
		block.modal.input.value = 'widget';
		block.modal.submit.click();

		expect( warnSpy.mock.calls[ 0 ].join( ' ' ) ).toContain(
			'viewAllAuctionsPageId'
		);

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'live enabled + no page URL still runs the in-modal fetch, no warn, no navigation', async () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );

		const root = makeRoot();
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();
		await new Promise( ( r ) => setTimeout( r, 5 ) );

		expect( global.fetch ).toHaveBeenCalled();
		expect( navigateSpy ).not.toHaveBeenCalled();
		expect( warnSpy ).not.toHaveBeenCalled();

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'core-search fallback persists recent + last (it is a navigation)', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();

		const recent = JSON.parse(
			localStorage.getItem( STORAGE_KEY_RECENT ) || '[]'
		);
		const last = JSON.parse(
			localStorage.getItem( STORAGE_KEY_LAST ) || 'null'
		);
		expect( recent[ 0 ] ).toEqual(
			expect.objectContaining( { q: 'widget', type: 'items' } )
		);
		expect( last ).toEqual(
			expect.objectContaining( { q: 'widget', type: 'items' } )
		);

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );
} );

describe( 'Aucteeno Search submission busy state', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
		// A failing expect skips the inline mockRestore calls; restore here so a
		// leaked prototype spy can't pollute the next test's call counts.
		jest.restoreAllMocks();
	} );

	// Opens a block configured to navigate on submit and submits "widget".
	function openAndSubmit( rootTweaks = {} ) {
		const root = makeRoot();
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		Object.assign( root.dataset, rootTweaks );
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();
		return block;
	}

	it( 'submit shows busy feedback: aria-busy, disabled controls, spinner, status line', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const block = openAndSubmit();

		expect( block.modal.root.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( block.modal.input.disabled ).toBe( true );
		expect( block.modal.submit.disabled ).toBe( true );
		block.modal.toggleBtns.forEach( ( b ) =>
			expect( b.disabled ).toBe( true )
		);
		const spinner = block.modal.root.querySelector(
			'.aucteeno-search-modal__spinner'
		);
		const icon = block.modal.root.querySelector(
			'.aucteeno-search-modal__submit-icon'
		);
		const status = block.modal.root.querySelector(
			'.aucteeno-search-modal__status'
		);
		expect( spinner.hidden ).toBe( false );
		expect( icon.hidden ).toBe( true );
		expect( status.hidden ).toBe( false );
		expect( status.textContent ).toMatch( /Redirection to search page/ );
		// The modal stays open — busy state persists until the page unloads.
		expect(
			document.querySelector( '.aucteeno-search-modal' )
		).not.toBeNull();

		navigateSpy.mockRestore();
	} );

	it( 'ignores further submits while busy (click and Enter)', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const block = openAndSubmit();
		block.modal.submit.click();
		block.modal.input.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } )
		);

		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'pageshow resets the busy state to a usable modal', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const block = openAndSubmit();
		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( block.modal.root.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( block.modal.input.disabled ).toBe( false );
		expect( block.modal.submit.disabled ).toBe( false );
		block.modal.toggleBtns.forEach( ( b ) =>
			expect( b.disabled ).toBe( false )
		);
		expect(
			block.modal.root.querySelector( '.aucteeno-search-modal__spinner' )
				.hidden
		).toBe( true );
		expect(
			block.modal.root.querySelector(
				'.aucteeno-search-modal__submit-icon'
			).hidden
		).toBe( false );
		expect(
			block.modal.root.querySelector( '.aucteeno-search-modal__status' )
				.hidden
		).toBe( true );

		// And the modal accepts a new submit again.
		block.modal.input.value = 'gizmo';
		block.modal.submit.click();
		expect( navigateSpy ).toHaveBeenCalledTimes( 2 );

		navigateSpy.mockRestore();
	} );

	it( 'busy state applies on the core-search fallback path too', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		const warnSpy = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );

		const block = openAndSubmit( {
			disableLiveResults: '1',
			itemsPageUrl: '',
		} );

		expect( block.modal.root.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( block.modal.submit.disabled ).toBe( true );

		warnSpy.mockRestore();
		navigateSpy.mockRestore();
	} );

	it( 'clicking a recent search (live disabled) also shows the busy state', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		pushRecent( 'rolex', 'items' );

		const root = makeRoot();
		root.dataset.disableLiveResults = '1';
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		const block = new SearchBlock( root );
		block.open();
		block.modal.root.querySelector( '.recent-q' ).click();

		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );
		expect( block.modal.root.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( block.modal.input.disabled ).toBe( true );

		navigateSpy.mockRestore();
	} );

	it( 'a live-enabled submit with no page URL does not set busy (results render in-modal)', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );

		const root = makeRoot();
		root.dataset.debounceMs = '0';
		root.dataset.itemsPageUrl = '';
		const block = new SearchBlock( root );
		block.open();
		block.modal.input.value = 'widget';
		block.modal.submit.click();
		await new Promise( ( r ) => setTimeout( r, 5 ) );

		expect( block.modal.root.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( block.modal.input.disabled ).toBe( false );
	} );

	it( 'ignores recent-search clicks while busy (live-enabled path)', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
		pushRecent( 'rolex', 'items' );

		const block = openAndSubmit();
		block.modal.root.querySelector( '.recent-q' ).click();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'ignores result clicks while busy', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		const block = openAndSubmit();
		block.onResultClick(
			{ id: 1, permalink: 'https://x/result' },
			'widget',
			'items'
		);

		expect( navigateSpy ).toHaveBeenCalledTimes( 1 );

		navigateSpy.mockRestore();
	} );

	it( 'reopening after closing a busy modal yields a functional modal', () => {
		const navigateSpy = jest
			.spyOn( SearchBlock.prototype, 'navigate' )
			.mockImplementation( () => {} );

		// Live disabled so reopening (which pre-fills the persisted last term)
		// does not attempt a fetch in this fetch-less test.
		const block = openAndSubmit( { disableLiveResults: '1' } );
		block.close();
		block.open();
		block.modal.input.value = 'gizmo';
		block.modal.submit.click();

		expect( navigateSpy ).toHaveBeenCalledTimes( 2 );

		navigateSpy.mockRestore();
	} );
} );

describe( 'Aucteeno Search debounce presets', () => {
	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	// render.php maps the "Instant (0 ms)" preset to data-debounce-ms="0". readConfig must
	// keep that as 0 rather than treating it as missing — a `|| 250` read silently demoted
	// Instant to Normal, which is the bug this pins. The 5ms wait is the whole point: it is
	// far below the 250ms fallback, so a regression cannot hide behind a generous timeout.
	it( 'honors an explicit 0 ms debounce so the "Instant" preset fetches immediately', async () => {
		const root = makeRoot();
		root.dataset.debounceMs = '0';
		const block = new SearchBlock( root );
		block.open();
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );

		block.onInputChange( 'widget' );
		await new Promise( ( r ) => setTimeout( r, 5 ) );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'falls back to 250 ms when the debounce attribute is absent', async () => {
		const root = makeRoot();
		delete root.dataset.debounceMs;
		const block = new SearchBlock( root );

		expect( block.cfg.debounceMs ).toBe( 250 );
	} );
} );

describe( 'Aucteeno Search term from the page URL', () => {
	beforeEach( () => localStorage.clear() );
	afterEach( () => {
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
		window.history.replaceState( {}, '', '/' );
		localStorage.clear();
		jest.useRealTimers();
	} );

	function makeBlock( url ) {
		window.history.replaceState( {}, '', url );
		const root = makeRoot();
		root.dataset.itemsPageUrl = 'http://localhost/search-items/';
		root.dataset.auctionsPageUrl = 'http://localhost/search-auctions/';
		root.innerHTML =
			'<button class="wp-block-aucteeno-search__trigger" data-original-placeholder="Ph"><span class="wp-block-aucteeno-search__placeholder">Ph</span></button>';
		return new SearchBlock( root );
	}
	const chip = () =>
		document.querySelector( '.aucteeno-search-chip__text' )?.textContent;
	const checked = () =>
		document.querySelector(
			'.aucteeno-search-modal [aria-checked="true"]'
		).dataset.type;
	const store = () =>
		localStorage.setItem(
			STORAGE_KEY_LAST,
			JSON.stringify( { q: 'old', type: 'items', ts: Date.now() } )
		);

	it( 'fills chip, input and toggle from keyword, over stored state', () => {
		store();
		const block = makeBlock( '/search-auctions/page/2/?keyword=%3Cb%3E' );
		expect( chip() ).toBe( '<b>' );
		block.open();
		expect( block.modal.input.value ).toBe( '<b>' );
		expect( checked() ).toBe( 'auctions' );
	} );

	it( 'reads s and uses the default type elsewhere', () => {
		const block = makeBlock( '/?s=lamp' );
		block.open();
		expect( block.modal.input.value ).toBe( 'lamp' );
		expect( checked() ).toBe( 'items' );
	} );

	it( 'keeps stored state when keyword is empty', () => {
		store();
		makeBlock( '/search-auctions/?keyword=' );
		expect( chip() ).toBe( 'old' );
	} );

	it( 'clear button drops the URL term for this page view', () => {
		const block = makeBlock( '/search-items/?keyword=lamp' );
		document.querySelector( '.aucteeno-search-chip__x' ).click();
		block.renderChip();
		expect( chip() ).toBeUndefined();
		block.open();
		expect( block.modal.input.value ).toBe( '' );
	} );

	it( 'does not add the URL term to recent searches', async () => {
		jest.useFakeTimers();
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => [ { title: 'x', ends_at: 0 } ],
		} );
		const block = makeBlock( '/search-items/?keyword=lamp' );
		block.open();
		await jest.advanceTimersByTimeAsync( 60000 );
		expect( global.fetch ).toHaveBeenCalled();
		expect( readRecent() ).toEqual( [] );
		delete global.fetch;
	} );
} );

describe( 'Aucteeno Search modal: expired offer', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
		delete global.fetch;
	} );

	const answer = ( rows ) =>
		Promise.resolve( { ok: true, json: async () => rows } );
	const offer = () =>
		document.querySelector(
			'.aucteeno-search-modal__expired-offer button'
		);

	function open( pageUrl = '' ) {
		const root = makeRoot();
		root.dataset.itemsPageUrl = pageUrl;
		const block = new SearchBlock( root );
		block.open();
		return block;
	}

	it( 'searches live listings first and offers expired when none match', async () => {
		const block = open();
		global.fetch = jest.fn( () => answer( [] ) );
		await block.fetchNow( 'tractor' );
		expect( global.fetch.mock.calls[ 0 ][ 0 ].toString() ).not.toMatch(
			'include_expired'
		);
		expect( offer() ).not.toBeNull();
	} );

	it( 'searches expired on request, says so, and keeps it in view-all', async () => {
		const block = open( '/search-items/' );
		global.fetch = jest
			.fn()
			.mockImplementationOnce( () => answer( [] ) )
			.mockImplementationOnce( () =>
				answer( [ { title: 'Old', url: '/old', ends_at: 1 } ] )
			);
		await block.fetchNow( 'tractor' );
		offer().click();
		await new Promise( ( r ) => setTimeout( r, 0 ) );
		expect( global.fetch.mock.calls[ 1 ][ 0 ].toString() ).toMatch(
			'include_expired=1'
		);
		expect(
			document.querySelector( '.aucteeno-search-modal__expired-note' )
		).not.toBeNull();
		expect( block.modal.viewAll.href ).toMatch( 'expired=1' );
	} );

	it( 'makes no offer when the live search fails', async () => {
		const block = open();
		global.fetch = jest.fn( () => Promise.resolve( { ok: false } ) );
		const warn = jest.spyOn( console, 'warn' ).mockImplementation();
		await block.fetchNow( 'tractor' );
		warn.mockRestore();
		expect( offer() ).toBeNull();
	} );

	it( 'makes no second offer when nothing expired matches either', async () => {
		const block = open();
		global.fetch = jest.fn( () => answer( [] ) );
		await block.fetchNow( 'tractor', false, true );
		expect( offer() ).toBeNull();
	} );

	it( 'goes back to live listings once the term changes', async () => {
		const block = open( '/search-items/' );
		global.fetch = jest.fn( () => answer( [] ) );
		await block.fetchNow( 'tractor', false, true );
		block.onInputChange( 'trailer' );
		expect( block.viewAllUrl( 'trailer', 'items' ) ).not.toMatch(
			'expired'
		);
	} );
} );

describe( 'Aucteeno Search remembers filters', () => {
	const fields = [
		{
			type: 'select',
			key: 'category',
			label: 'Category',
			types: [ 'items', 'auctions' ],
			searchable: true,
			options: [ { value: 'balers', label: 'Balers' } ],
		},
		{
			type: 'select',
			key: 'order_by',
			label: 'Order by',
			types: [ 'items', 'auctions' ],
			ordering: true,
			options: [ { value: 'soonest', label: 'Closing: soonest' } ],
		},
	];
	const filteredRoot = () => {
		const root = makeRoot();
		root.dataset.filterFields = JSON.stringify( fields );
		root.dataset.itemsPageUrl = 'https://example.com/search-items/';
		root.querySelector(
			'.wp-block-aucteeno-search__trigger'
		).innerHTML =
			'<span class="wp-block-aucteeno-search__placeholder">x</span>';
		return root;
	};
	const submit = ( q ) => {
		const block = new SearchBlock( filteredRoot() );
		block.filters.values = [ 'balers', 'soonest' ];
		block.open();
		block.modal.input.value = q;
		block.submitSearch();
		block.close();
		document.body.innerHTML = '';
	};

	beforeEach( () => {
		localStorage.clear();
		document.body.innerHTML = '';
		SearchBlock.openInstance = null;
		jest.spyOn( SearchBlock.prototype, 'navigate' ).mockImplementation(
			() => {}
		);
		global.fetch = jest
			.fn()
			.mockResolvedValue( { ok: true, json: async () => [] } );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
	} );

	it( 'restores keyword, category and order on the next page', () => {
		submit( 'widget' );
		const block = new SearchBlock( filteredRoot() );
		block.open();
		expect( block.modal.input.value ).toBe( 'widget' );
		expect( block.filters.params( 'items' ) ).toEqual( [
			[ 'category', 'balers' ],
			[ 'order_by', 'soonest' ],
		] );
		expect(
			block.modal.root.querySelector( '[data-filter="order_by"]' ).value
		).toBe( 'soonest' );
	} );

	it( 'remembers a search made with filters only', () => {
		submit( '' );
		const root = filteredRoot();
		const block = new SearchBlock( root );
		expect(
			root.querySelector( '.aucteeno-search-chip__text' ).textContent
		).toBe( 'Balers, Closing: soonest' );
		block.open();
		expect( block.modal.input.value ).toBe( '' );
		expect( block.filters.params( 'items' ) ).toHaveLength( 2 );
	} );

	it( 'forgets the filters when the chip is cleared', () => {
		submit( 'widget' );
		const root = filteredRoot();
		const block = new SearchBlock( root );
		block.open();
		block.close();
		root.querySelector( '.aucteeno-search-chip__x' ).click();
		block.open();
		expect( block.filters.params( 'items' ) ).toEqual( [] );
	} );

	it( 'ignores stored filters that are not an object', () => {
		[ null, [ 1, 2 ], 'x' ].forEach( ( f ) => {
			localStorage.setItem(
				STORAGE_KEY_LAST,
				JSON.stringify( { q: '', type: 'items', f, ts: Date.now() } )
			);
			const block = new SearchBlock( filteredRoot() );
			block.open();
			expect( block.filters.params( 'items' ) ).toEqual( [] );
			block.close();
		} );
	} );

	it( 'lets the filters in the page address win', () => {
		submit( 'widget' );
		window.history.pushState( {}, '', '/?order_by=soonest' );
		const block = new SearchBlock( filteredRoot() );
		block.open();
		expect( block.filters.params( 'items' ) ).toEqual( [
			[ 'order_by', 'soonest' ],
		] );
		window.history.pushState( {}, '', '/' );
	} );
} );
