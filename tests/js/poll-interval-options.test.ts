/**
 * The Poll interval setting offers a fixed list. A block saved with another
 * value keeps it, so opening the block never changes how often a page checks.
 */
import { pollIntervalOptions } from '../../src/blocks/rolling-coverage/poll-interval-options';
import { nextCheckLabel } from '../../src/blocks/rolling-coverage/entry-name';

const labels = ( current: number ) =>
	pollIntervalOptions( current ).map( ( { label } ) => label );

test( 'the choices run from 30 seconds to 1 hour', () => {
	expect( labels( 30 ) ).toEqual( [
		'30 seconds',
		'60 seconds',
		'90 seconds',
		'2 minutes',
		'5 minutes',
		'10 minutes',
		'30 minutes',
		'1 hour',
	] );
} );

test( 'an interval saved outside the list stays a choice, in order', () => {
	expect( labels( 45 ).slice( 0, 3 ) ).toEqual( [
		'30 seconds',
		'45 seconds',
		'60 seconds',
	] );
} );

test.each( [
	[ 3600, 'Next check in 60m' ],
	[ 121, 'Next check in 3m' ],
	[ 120, 'Next check in 120s' ],
	[ 7, 'Next check in 7s' ],
] )( 'the Update Timer shows %d seconds as "%s"', ( seconds, expected ) => {
	expect( nextCheckLabel( seconds ) ).toBe( expected );
} );
