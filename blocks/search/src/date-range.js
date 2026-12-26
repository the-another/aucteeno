/**
 * Turns the date controls into Unix-second instants in the visitor's timezone.
 */

const seconds = ( date ) => date.getTime() / 1000;

const startOfDay = ( value, addDays = 0 ) => {
	const [ year, month, day ] = value.split( '-' ).map( Number );
	return seconds( new Date( year, month - 1, day + addDays ) );
};

const pad = ( number ) => String( number ).padStart( 2, '0' );

const dayValue = ( date ) =>
	`${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad(
		date.getDate()
	) }`;

/**
 * @param {string} mode  'day', 'month' or 'range'.
 * @param {string} value Day, month or first day of the range.
 * @param {string} last  Last day of the range.
 * @return {{from?: number, to?: number}} Start inclusive, end exclusive.
 */
export function toRange( mode, value, last ) {
	const range = {};
	if ( mode === 'day' && value ) {
		range.from = startOfDay( value );
		range.to = startOfDay( value, 1 );
	} else if ( mode === 'month' && value ) {
		const [ year, month ] = value.split( '-' ).map( Number );
		range.from = seconds( new Date( year, month - 1, 1 ) );
		range.to = seconds( new Date( year, month, 1 ) );
	} else if ( mode === 'range' ) {
		if ( value ) {
			range.from = startOfDay( value );
		}
		if ( last ) {
			range.to = startOfDay( last, 1 );
		}
		if ( range.to <= range.from ) {
			return {};
		}
	}
	return range;
}

/**
 * The reverse of toRange, to restore the controls from the URL.
 *
 * @param {number} from Start instant, or 0.
 * @param {number} to   End instant, or 0.
 * @return {Object} Mode and control values.
 */
export function fromRange( from, to ) {
	if ( ( ! from && ! to ) || ( from && to && to <= from ) ) {
		return { mode: '' };
	}
	const start = from ? new Date( from * 1000 ) : null;
	// One second before the exclusive end is on the last day.
	const end = to ? new Date( ( to - 1 ) * 1000 ) : null;

	if ( start && end ) {
		const day = dayValue( start );
		const single = toRange( 'day', day );
		if ( single.from === from && single.to === to ) {
			return { mode: 'day', day };
		}
		const month = day.slice( 0, 7 );
		const whole = toRange( 'month', month );
		if ( whole.from === from && whole.to === to ) {
			return { mode: 'month', month };
		}
	}

	return {
		mode: 'range',
		from: start ? dayValue( start ) : '',
		to: end ? dayValue( end ) : '',
	};
}
