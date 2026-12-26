/**
 * Tests for the searchable select of the search modal.
 */

/* eslint-env jest */
import { Filters } from '../src/filters';

const FIELD = {
	key: 'category',
	type: 'select',
	searchable: true,
	label: 'Category',
	types: [ 'items' ],
	options: [
		{ value: 'farm', label: 'Farm' },
		{ value: 'balers', label: '\u00a0\u00a0\u00a0Balers', depth: 1 },
		{ value: 'round', label: 'Round <b>', depth: 2 },
		{ value: 'trucks', label: 'Camións' },
	],
};

let filters, box, input, list, onChange, onEnter, outer;

function setup( query = '' ) {
	filters = new Filters( [ FIELD ], new URLSearchParams( query ) );
	onChange = jest.fn();
	onEnter = jest.fn();
	box = filters.build( onChange, onEnter );
	document.body.appendChild( box );
	input = box.querySelector( '[data-filter="category"]' );
	list = box.querySelector( '[role="listbox"]' );
}

const texts = () =>
	[ ...list.querySelectorAll( '[role="option"]' ) ].map(
		( o ) => o.textContent
	);
const type = ( text ) => {
	input.value = text;
	input.dispatchEvent( new Event( 'input' ) );
};
const key = ( name ) => {
	const event = new KeyboardEvent( 'keydown', {
		key: name,
		bubbles: true,
		cancelable: true,
	} );
	input.dispatchEvent( event );
	return event;
};

describe( 'searchable select', () => {
	beforeEach( () => {
		outer = jest.fn();
		document.addEventListener( 'keydown', outer );
		setup();
	} );

	afterEach( () => {
		document.removeEventListener( 'keydown', outer );
		document.body.innerHTML = '';
	} );

	it( 'is a labelled combobox with a closed listbox', () => {
		expect( input.getAttribute( 'role' ) ).toBe( 'combobox' );
		expect( input.getAttribute( 'aria-controls' ) ).toBe( list.id );
		expect( input.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( box.querySelector( 'label' ).htmlFor ).toBe( input.id );
		expect( input.placeholder ).toBe( 'Any' );
		expect( list.hidden ).toBe( true );
		expect( box.querySelector( 'select' ) ).toBeNull();
	} );

	it( 'opens on click with "Any" and all options, as text', () => {
		input.click();
		expect( input.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( texts() ).toEqual( [
			'Any',
			'Farm',
			'Balers',
			'Round <b>',
			'Camións',
		] );
		expect( list.querySelector( 'b' ) ).toBeNull();
	} );

	it( 'narrows ignoring case and accents, keeping the parents of a match', () => {
		type( 'CAMION' );
		expect( texts() ).toEqual( [ 'Any', 'Camións' ] );
		type( 'round' );
		expect( texts() ).toEqual( [ 'Any', 'Farm', 'Balers', 'Round <b>' ] );
		expect(
			list
				.querySelectorAll( '[role="option"]' )[ 3 ]
				.getAttribute( 'aria-label' )
		).toBe( 'Farm › Balers › Round <b>' );
		type( 'zzz' );
		expect( texts() ).toEqual( [ 'Any' ] );
		expect( list.textContent ).toContain( 'No matches' );
	} );

	it( 'picks the first match on Enter without submitting', () => {
		type( 'bal' );
		expect( key( 'Enter' ).defaultPrevented ).toBe( true );
		expect( onEnter ).not.toHaveBeenCalled();
		expect( filters.params() ).toEqual( [ [ 'category', 'balers' ] ] );
		expect( input.value ).toBe( 'Balers' );
		expect( list.hidden ).toBe( true );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not submit on Enter when nothing matches', () => {
		type( 'zzz' );
		key( 'ArrowUp' );
		type( 'zzz' );
		key( 'Enter' );
		expect( onEnter ).not.toHaveBeenCalled();
		expect( filters.params() ).toEqual( [] );
	} );

	it( 'moves with the arrows and names the active option', () => {
		key( 'ArrowDown' );
		expect( list.hidden ).toBe( false );
		key( 'ArrowDown' );
		const active = document.getElementById(
			input.getAttribute( 'aria-activedescendant' )
		);
		expect( active.textContent ).toBe( 'Farm' );
		expect( active.getAttribute( 'aria-selected' ) ).toBe( 'true' );
		key( 'ArrowUp' );
		key( 'ArrowUp' );
		key( 'Enter' );
		expect( input.value ).toBe( 'Camións' );
		expect( outer ).not.toHaveBeenCalled();
	} );

	it( 'closes only the list on Escape, and restores the chosen label', () => {
		type( 'farm' );
		key( 'Enter' );
		type( 'xx' );
		expect( key( 'Escape' ).defaultPrevented ).toBe( true );
		expect( outer ).not.toHaveBeenCalled();
		expect( list.hidden ).toBe( true );
		expect( input.value ).toBe( 'Farm' );
		key( 'Escape' );
		expect( outer ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'closes on Tab and when focus leaves', () => {
		input.click();
		expect( key( 'Tab' ).defaultPrevented ).toBe( false );
		expect( list.hidden ).toBe( true );
		input.click();
		input.dispatchEvent( new Event( 'blur' ) );
		expect( list.hidden ).toBe( true );
	} );

	it( 'picks by click, and "Any" resets', () => {
		input.click();
		const down = new MouseEvent( 'mousedown', {
			bubbles: true,
			cancelable: true,
		} );
		list.querySelectorAll( '[role="option"]' )[ 1 ].dispatchEvent( down );
		expect( down.defaultPrevented ).toBe( true );
		list.querySelectorAll( '[role="option"]' )[ 1 ].click();
		expect( input.value ).toBe( 'Farm' );
		input.click();
		list.querySelector( '[role="option"]' ).click();
		expect( input.value ).toBe( '' );
		expect( filters.params() ).toEqual( [] );
	} );

	it( 'scrolls only its own list, and is fixed to the input', () => {
		const scroll = jest.fn();
		window.HTMLElement.prototype.scrollIntoView = scroll;
		input.getBoundingClientRect = () => ( {
			top: 100,
			bottom: 140,
			left: 20,
			width: 200,
		} );
		type( 'round' );
		key( 'ArrowDown' );
		expect( scroll ).not.toHaveBeenCalled();
		expect( list.style.top ).toBe( '142px' );
		expect( list.style.left ).toBe( '20px' );
		expect( list.style.width ).toBe( 'max-content' );
		expect( list.style.minWidth ).toBe( '200px' );
		expect( list.style.maxHeight ).toBe( '240px' );
		delete window.HTMLElement.prototype.scrollIntoView;
	} );

	it( 'stays on screen, and takes the whole width of a phone', () => {
		input.getBoundingClientRect = () => ( {
			top: 100,
			bottom: 140,
			left: 800,
			width: 200,
		} );
		Object.defineProperty( list, 'offsetWidth', { value: 400 } );
		input.click();
		// jsdom is 1024px wide.
		expect( list.style.left ).toBe( '616px' );
		expect( list.style.maxWidth ).toBe( '1008px' );
		window.visualViewport = Object.assign( new EventTarget(), {
			width: 360,
			height: 400,
			offsetTop: 0,
			offsetLeft: 0,
		} );
		key( 'Escape' );
		input.click();
		expect( list.style.left ).toBe( '8px' );
		expect( list.style.width ).toBe( '344px' );
		window.visualViewport.height = 300;
		window.visualViewport.dispatchEvent( new Event( 'resize' ) );
		expect( list.style.maxHeight ).toBe( '150px' );
		key( 'Escape' );
		delete window.visualViewport;
	} );

	it( 'titles the input with the chosen label', () => {
		type( 'farm' );
		key( 'Enter' );
		expect( input.title ).toBe( 'Farm' );
		box.querySelector( '.aucteeno-search-modal__filters-clear' ).click();
		expect( input.title ).toBe( '' );
	} );

	it( 'fills from the URL and works after "Clear filters"', () => {
		document.body.innerHTML = '';
		setup( 'category=balers' );
		expect( input.value ).toBe( 'Balers' );
		box.querySelector( '.aucteeno-search-modal__filters-clear' ).click();
		expect( input.value ).toBe( '' );
		type( 'farm' );
		key( 'Enter' );
		expect( filters.params() ).toEqual( [ [ 'category', 'farm' ] ] );
	} );
} );
