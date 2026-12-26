/**
 * Tests for the search box's date control values.
 */

/* eslint-env jest */
import { execFileSync } from 'child_process';
import { readFileSync } from 'fs';
import { join } from 'path';
import { toRange } from '../src/date-range';

// Jest's process.env is a copy, so a timezone can only be set for a child Node.
function inChicago( expression ) {
	const script = [
		readFileSync( join( __dirname, '../src/date-range.js' ), 'utf8' ),
		`console.log( JSON.stringify( ${ expression } ) );`,
	].join( '\n' );
	return JSON.parse(
		execFileSync(
			process.execPath,
			[ '--input-type=module', '-e', script ],
			{ env: { ...process.env, TZ: 'America/Chicago' } }
		).toString()
	);
}

describe( 'toRange', () => {
	it( 'covers a 23 hour day', () => {
		expect( inChicago( "toRange( 'day', '2027-03-14' )" ) ).toEqual( {
			from: 1805004000,
			to: 1805086800,
		} );
	} );

	it( 'covers a month up to the first day of the next one', () => {
		expect( inChicago( "toRange( 'month', '2027-03' )" ) ).toEqual( {
			from: 1803880800,
			to: 1806555600,
		} );
	} );

	it( 'ends a range at the start of the day after its last day', () => {
		expect(
			inChicago( "toRange( 'range', '2027-03-14', '2027-03-16' )" ).to
		).toBe( inChicago( "toRange( 'day', '2027-03-17' )" ).from );
	} );

	it( 'returns nothing without a mode or a date', () => {
		expect( toRange( '', '2027-03-14' ) ).toEqual( {} );
		expect( toRange( 'day', '' ) ).toEqual( {} );
	} );
} );

describe( 'fromRange', () => {
	it( 'does not take a mid-day start for a day', () => {
		expect(
			inChicago( 'fromRange( 1805047200, 1805086800 )' ).mode
		).toBe( 'range' );
	} );

	it( 'drops a range that ends before it starts', () => {
		expect(
			toRange( 'range', '2027-03-16', '2027-03-14' )
		).toEqual( {} );
		expect(
			toRange( 'range', '2027-03-16', '2027-03-15' )
		).toEqual( {} );
		expect( inChicago( 'fromRange( 1805086800, 1805004000 )' ) ).toEqual( {
			mode: '',
		} );
	} );

	it( 'recognises a day, a month and a range', () => {
		expect( inChicago( 'fromRange( 1805004000, 1805086800 )' ) ).toEqual( {
			mode: 'day',
			day: '2027-03-14',
		} );
		expect( inChicago( 'fromRange( 1803880800, 1806555600 )' ) ).toEqual( {
			mode: 'month',
			month: '2027-03',
		} );
		expect(
			inChicago(
				"fromRange( ...Object.values( toRange( 'range', '2027-03-14', '2027-03-16' ) ) )"
			)
		).toEqual( { mode: 'range', from: '2027-03-14', to: '2027-03-16' } );
	} );
} );
