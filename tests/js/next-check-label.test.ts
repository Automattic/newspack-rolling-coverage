/**
 * The Update Timer counts long waits in minutes, so an hour doesn't read as
 * thousands of seconds, and the last two minutes in seconds.
 */
import { nextCheckLabel } from '../../src/blocks/rolling-coverage/entry-name';

test.each( [
	[ 3600, 'Next check in 60m' ],
	[ 121, 'Next check in 3m' ],
	[ 120, 'Next check in 120s' ],
	[ 7, 'Next check in 7s' ],
] )( '%d seconds reads "%s"', ( seconds, expected ) => {
	expect( nextCheckLabel( seconds ) ).toBe( expected );
} );
