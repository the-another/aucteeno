/**
 * The filter controls of the search modal: their state, DOM and URL values.
 */

import { toRange, fromRange } from './date-range';
import { buildCombobox } from './combobox';

const MODES = [
	[ '', 'Any' ],
	[ 'day', 'On a day' ],
	[ 'month', 'In a month' ],
	[ 'range', 'Between dates' ],
];

// Date inputs of each mode: state key, input type, label.
const DATE_INPUTS = [
	[ 'day', 'date', 'Day', 'day' ],
	[ 'month', 'month', 'Month', 'month' ],
	[ 'from', 'date', 'From', 'range' ],
	[ 'to', 'date', 'To', 'range' ],
];

const element = ( tag, className, text ) => {
	const el = document.createElement( tag );
	if ( className ) {
		el.className = className;
	}
	if ( text !== undefined ) {
		el.textContent = text;
	}
	return el;
};

const selectOf = ( options ) => {
	const select = element( 'select' );
	options.forEach( ( [ value, label ] ) => {
		const option = element( 'option', '', label );
		option.value = value;
		select.appendChild( option );
	} );
	return select;
};

const labelled = ( text, control, name ) => {
	const label = element( 'label', 'aucteeno-search-modal__field' );
	control.dataset.filter = name;
	label.append( element( 'span', '', text ), control );
	return label;
};

// A plain decimal above zero; anything else does not filter.
const amount = ( value ) =>
	/^(\d+(\.\d*)?|\.\d+)$/.test( value ) &&
	Number.isFinite( Number( value ) ) &&
	Number( value ) > 0
		? value
		: '';

export function parseFields( json ) {
	try {
		const fields = JSON.parse( json || '[]' );
		return Array.isArray( fields ) ? fields : [];
	} catch {
		return [];
	}
}

export class Filters {
	constructor( fields, params ) {
		this.fields = fields;
		this.values = fields.map( ( field ) => this.read( field, params ) );
		this.box = null;
	}

	read( field, params ) {
		if ( field.type === 'daterange' ) {
			const instant = ( key ) => Number( params.get( key ) ) || 0;
			return fromRange(
				instant( field.from_key ),
				instant( field.to_key )
			);
		}
		const value = params.get( field.key ) || '';
		if ( field.type === 'select' ) {
			return field.options.some( ( o ) => o.value === value )
				? value
				: '';
		}
		return amount( value );
	}

	// URL arguments of one field's value.
	entries( field, value ) {
		if ( field.type !== 'daterange' ) {
			const arg = field.type === 'number' ? amount( value ) : value;
			return arg === '' ? [] : [ [ field.key, arg ] ];
		}
		const range = toRange(
			value.mode,
			value.mode === 'range' ? value.from : value[ value.mode ],
			value.to
		);
		return [
			[ field.from_key, range.from ],
			[ field.to_key, range.to ],
		].filter( ( [ , instant ] ) => instant > 0 );
	}

	// Arguments of the fields shown for the type, or of all fields.
	params( type ) {
		return this.fields.flatMap( ( field, i ) =>
			! type || field.types.includes( type )
				? this.entries( field, this.values[ i ] )
				: []
		);
	}

	/**
	 * @param {Function} onChange Called after a value changes.
	 * @param {Function} onEnter  Called on Enter in a text-like input.
	 * @return {HTMLElement} The filter bar.
	 */
	build( onChange, onEnter ) {
		const box = element( 'div', 'aucteeno-search-modal__filters' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-label', 'Filters' );

		this.fields.forEach( ( field, i ) => {
			const group = element(
				'div',
				'aucteeno-search-modal__filter is-' + field.type
			);
			group.dataset.types = field.types.join( ' ' );

			if ( field.type === 'daterange' ) {
				this.buildDate( group, field, i, onChange );
			} else if ( field.type === 'select' && field.searchable ) {
				const { wrapper, input } = buildCombobox(
					field,
					() => this.values[ i ],
					( value ) => {
						this.values[ i ] = value;
						this.update();
						onChange();
					}
				);
				input.dataset.filter = field.key;
				group.appendChild( wrapper );
			} else {
				const control =
					field.type === 'select'
						? selectOf( [
								[ '', field.empty_label || 'Any' ],
								...field.options.map( ( o ) => [
									o.value,
									o.label,
								] ),
						  ] )
						: element( 'input' );
				if ( field.type === 'number' ) {
					control.type = 'number';
					control.min = '0';
					control.inputMode = 'decimal';
					control.placeholder = 'Any';
				}
				group.appendChild(
					labelled( field.label, control, field.key )
				);
				control.value = this.values[ i ];
				control.addEventListener(
					field.type === 'number' ? 'input' : 'change',
					() => {
						this.values[ i ] = control.value;
						this.update();
						onChange();
					}
				);
			}
			box.appendChild( group );
		} );

		const clear = element(
			'button',
			'aucteeno-search-modal__filters-clear',
			'Clear filters'
		);
		clear.type = 'button';
		clear.addEventListener( 'click', () => {
			this.clear();
			onChange();
		} );
		box.appendChild( clear );

		box.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' && e.target.tagName === 'INPUT' ) {
				e.preventDefault();
				onEnter();
			}
		} );

		this.box = box;
		this.update();
		return box;
	}

	buildDate( group, field, i, onChange ) {
		const set = ( key, control ) => {
			control.value = this.values[ i ][ key ] || '';
			control.addEventListener( 'change', () => {
				// Looked up each time: clear() replaces the values.
				this.values[ i ][ key ] = control.value;
				this.update();
				onChange();
			} );
		};
		const mode = selectOf( MODES );
		group.appendChild( labelled( field.label, mode, 'closing' ) );
		set( 'mode', mode );

		DATE_INPUTS.forEach( ( [ key, type, label, when ] ) => {
			const input = element( 'input' );
			input.type = type;
			const wrapper = labelled( label, input, key );
			wrapper.dataset.mode = when;
			group.appendChild( wrapper );
			set( key, input );
		} );
	}

	// Empties the filters; an ordering field is not one.
	clear() {
		this.values = this.fields.map( ( field, i ) => {
			if ( field.ordering ) {
				return this.values[ i ];
			}
			return field.type === 'daterange' ? { mode: '' } : '';
		} );
		const kept = this.fields
			.filter( ( f ) => f.ordering )
			.map( ( f ) => f.key );
		this.box?.querySelectorAll( '[data-filter]' ).forEach( ( control ) => {
			if ( kept.includes( control.dataset.filter ) ) {
				return;
			}
			control.value = '';
			control.removeAttribute( 'title' );
		} );
		this.update();
	}

	// Shows the date inputs of the chosen mode, and the clear button.
	update() {
		if ( ! this.box ) {
			return;
		}
		this.box.querySelectorAll( '.is-daterange' ).forEach( ( group ) => {
			const mode = group.querySelector( 'select' ).value;
			group.querySelectorAll( '[data-mode]' ).forEach( ( wrapper ) => {
				wrapper.hidden = wrapper.dataset.mode !== mode;
			} );
		} );
		this.box.querySelector(
			'.aucteeno-search-modal__filters-clear'
		).hidden = ! this.fields.some(
			( field, i ) =>
				! field.ordering &&
				this.entries( field, this.values[ i ] ).length
		);
	}

	showType( type ) {
		this.box
			?.querySelectorAll( '.aucteeno-search-modal__filter' )
			.forEach( ( group ) => {
				group.hidden = ! group.dataset.types
					.split( ' ' )
					.includes( type );
			} );
	}

	setDisabled( disabled ) {
		this.box
			?.querySelectorAll( 'input, select, button' )
			.forEach( ( control ) => {
				control.disabled = disabled;
			} );
	}
}
