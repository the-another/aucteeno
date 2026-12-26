/**
 * A select with search: an input that opens a list of options under it.
 * Follows the ARIA combobox pattern; focus stays in the input.
 */

let count = 0;

// For matching without regard to case or accents.
const fold = ( text ) =>
	text
		.normalize( 'NFD' )
		.replace( /\p{Diacritic}/gu, '' )
		.toLowerCase();

const element = ( tag, className, text ) => {
	const el = document.createElement( tag );
	el.className = className;
	if ( text !== undefined ) {
		el.textContent = text;
	}
	return el;
};

/**
 * @param {Object}   field    Select field: `label` and `options`, depth first.
 * @param {Function} value    Returns the chosen value.
 * @param {Function} onChoose Called with the value picked.
 * @return {Object} `wrapper` element and its `input`.
 */
export function buildCombobox( field, value, onChoose ) {
	const id = 'aucteeno-search-combo-' + ++count;
	const path = [];
	const options = field.options.map( ( option ) => {
		const depth = option.depth || 0;
		// Labels may come indented for a native select.
		const label = option.label.trim();
		path.length = depth;
		path[ depth ] = label;
		return {
			value: option.value,
			label,
			depth,
			search: fold( label ),
			path: path.filter( Boolean ),
		};
	} );
	const any = { value: '', label: 'Any', depth: 0, path: [ 'Any' ] };
	const chosen = () => options.find( ( o ) => o.value === value() );

	const wrapper = element(
		'div',
		'aucteeno-search-modal__field aucteeno-search-modal__combo'
	);
	const label = element( 'label', '' );
	label.htmlFor = id;
	label.appendChild( element( 'span', '', field.label ) );

	const input = element( 'input', '' );
	input.id = id;
	input.type = 'text';
	input.autocomplete = 'off';
	input.spellcheck = false;
	input.placeholder = 'Any';
	input.setAttribute( 'role', 'combobox' );
	input.setAttribute( 'aria-autocomplete', 'list' );
	input.setAttribute( 'aria-controls', id + '-list' );
	input.setAttribute( 'aria-expanded', 'false' );

	const list = element( 'ul', 'aucteeno-search-modal__options' );
	list.id = id + '-list';
	list.tabIndex = -1;
	list.hidden = true;
	list.setAttribute( 'role', 'listbox' );
	list.setAttribute( 'aria-label', field.label );

	// Fixed to the input, so no ancestor clips it or has to scroll to show it.
	const place = () => {
		const rect = input.getBoundingClientRect();
		const view = window.visualViewport;
		const top = view?.offsetTop || 0;
		const bottom = view ? top + view.height : window.innerHeight;
		const below = bottom - rect.bottom - 10;
		const above = rect.top - top - 10;
		const up = below < 160 && above > below;
		const room = Math.max( 0, Math.min( 240, up ? above : below ) );
		const screen =
			view?.width ||
			document.documentElement.clientWidth ||
			window.innerWidth;
		const min = ( view?.offsetLeft || 0 ) + 8;
		const most = screen - 16;
		// A phone gets the whole width; elsewhere the longest option decides.
		const narrow = screen < 600;
		Object.assign( list.style, {
			width: narrow ? `${ most }px` : 'max-content',
			minWidth: `${ Math.min( rect.width, most ) }px`,
			maxWidth: `${ most }px`,
			maxHeight: `${ room }px`,
			top: up ? 'auto' : `${ rect.bottom + 2 }px`,
			bottom: up ? `${ window.innerHeight - rect.top + 2 }px` : 'auto',
		} );
		const width = Math.max(
			list.offsetWidth,
			Math.min( rect.width, most )
		);
		const left = narrow
			? min
			: Math.max( min, Math.min( rect.left, min + most - width ) );
		list.style.left = `${ left }px`;
	};

	// Follows the input while the list is open.
	const follow = ( method ) => {
		document[ method ]( 'scroll', place, true );
		window[ method ]( 'resize', place );
		window.visualViewport?.[ method ]( 'resize', place );
		window.visualViewport?.[ method ]( 'scroll', place );
	};

	// Scrolls the list alone; scrollIntoView would scroll the ancestors too.
	const reveal = ( li ) => {
		const end = li.offsetTop + li.offsetHeight;
		if ( li.offsetTop < list.scrollTop ) {
			list.scrollTop = li.offsetTop;
		} else if ( end > list.scrollTop + list.clientHeight ) {
			list.scrollTop = end - list.clientHeight;
		}
	};

	// The title keeps a label too long for the input readable.
	const showChosen = () => {
		input.value = chosen()?.label || '';
		input.title = input.value;
	};

	let shown = [];
	let active = -1;

	const highlight = ( index ) => {
		active = index;
		input.removeAttribute( 'aria-activedescendant' );
		list.querySelectorAll( '[role="option"]' ).forEach( ( li, i ) => {
			li.setAttribute( 'aria-selected', String( i === index ) );
			li.classList.toggle( 'is-active', i === index );
			if ( i === index ) {
				input.setAttribute( 'aria-activedescendant', li.id );
				reveal( li );
			}
		} );
	};

	// The matches of the query, each under its parents.
	const matching = ( query ) => {
		if ( ! query ) {
			return options;
		}
		const keep = new Set();
		const parents = [];
		options.forEach( ( option ) => {
			parents.length = option.depth;
			parents[ option.depth ] = option;
			if ( option.search.includes( query ) ) {
				parents.forEach( ( o ) => keep.add( o ) );
			}
		} );
		return options.filter( ( o ) => keep.has( o ) );
	};

	const render = ( query ) => {
		shown = [ any, ...matching( query ) ];
		list.textContent = '';
		shown.forEach( ( option, i ) => {
			const li = element( 'li', '', option.label );
			li.id = `${ id }-${ i }`;
			li.setAttribute( 'role', 'option' );
			li.dataset.index = i;
			li.classList.toggle( 'is-chosen', option.value === value() );
			if ( option.depth ) {
				li.style.paddingLeft = `${ 0.6 + option.depth }em`;
				li.setAttribute( 'aria-label', option.path.join( ' › ' ) );
			}
			list.appendChild( li );
		} );
		if ( shown.length === 1 && query ) {
			const none = element( 'li', 'is-none', 'No matches' );
			none.setAttribute( 'role', 'presentation' );
			list.appendChild( none );
		}
		place();
		// While searching, the first match; otherwise the chosen option.
		highlight(
			query
				? shown.findIndex( ( o ) => o.search?.includes( query ) )
				: shown.findIndex( ( o ) => o.value === value() )
		);
	};

	const open = ( query = '' ) => {
		if ( list.hidden ) {
			list.hidden = false;
			follow( 'addEventListener' );
		}
		input.setAttribute( 'aria-expanded', 'true' );
		render( query );
	};

	const close = () => {
		list.hidden = true;
		follow( 'removeEventListener' );
		input.setAttribute( 'aria-expanded', 'false' );
		input.removeAttribute( 'aria-activedescendant' );
		showChosen();
	};

	const choose = ( option ) => {
		const changed = option.value !== value();
		if ( changed ) {
			onChoose( option.value );
		}
		close();
	};

	input.addEventListener( 'click', () => {
		if ( list.hidden ) {
			open();
		}
		input.select();
	} );
	input.addEventListener( 'focus', () => input.select() );
	input.addEventListener( 'input', () => open( fold( input.value.trim() ) ) );
	input.addEventListener( 'blur', close );
	input.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Tab' ) {
			close();
			return;
		}
		if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
			e.preventDefault();
			e.stopPropagation();
			if ( list.hidden ) {
				open();
				return;
			}
			const step = e.key === 'ArrowDown' ? 1 : -1;
			const from = active < 0 && step < 0 ? 0 : active;
			highlight( ( from + step + shown.length ) % shown.length );
			return;
		}
		// Closed, both keys keep their meaning: submit, and close the modal.
		if ( list.hidden || ( e.key !== 'Enter' && e.key !== 'Escape' ) ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		if ( e.key === 'Escape' ) {
			close();
		} else if ( active > -1 ) {
			choose( shown[ active ] );
		}
	} );

	// Keeps focus in the input, so a click or a scrollbar drag does not close.
	list.addEventListener( 'mousedown', ( e ) => e.preventDefault() );
	list.addEventListener( 'click', ( e ) => {
		const li = e.target.closest( '[role="option"]' );
		if ( li ) {
			choose( shown[ li.dataset.index ] );
		}
	} );

	showChosen();
	wrapper.append( label, input, list );
	return { wrapper, input };
}
