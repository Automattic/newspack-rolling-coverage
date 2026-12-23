/**
 * WordPress dependencies
 */
import { _n, sprintf } from '@wordpress/i18n';

/**
 * The poll intervals the block offers, in seconds.
 */
const POLL_INTERVALS = [ 30, 60, 90, 120, 300, 600, 1800, 3600 ];

/**
 * An interval in the largest unit that fits it, with 60 and 90 kept in
 * seconds beside 30.
 *
 * @param {number} seconds The interval.
 * @return {string} The label.
 */
function intervalLabel( seconds: number ): string {
	if ( seconds >= 3600 && seconds % 3600 === 0 ) {
		const hours = seconds / 3600;
		return sprintf(
			/* translators: %d: number of hours between checks for new liveblog entries. */
			_n( '%d hour', '%d hours', hours, 'newspack-rolling-coverage' ),
			hours
		);
	}

	if ( seconds >= 120 && seconds % 60 === 0 ) {
		const minutes = seconds / 60;
		return sprintf(
			/* translators: %d: number of minutes between checks for new liveblog entries. */
			_n(
				'%d minute',
				'%d minutes',
				minutes,
				'newspack-rolling-coverage'
			),
			minutes
		);
	}

	return sprintf(
		/* translators: %d: number of seconds between checks for new liveblog entries. */
		_n( '%d second', '%d seconds', seconds, 'newspack-rolling-coverage' ),
		seconds
	);
}

/**
 * The Poll interval setting's choices. A block saved with another interval
 * keeps it as a choice of its own, so opening the block never changes it.
 *
 * @param {number} current The block's interval, in seconds.
 * @return {Array<{ value: string, label: string }>} Options, shortest first.
 */
function pollIntervalOptions(
	current: number
): Array< { value: string; label: string } > {
	return [ ...new Set( [ ...POLL_INTERVALS, current ] ) ]
		.sort( ( a, b ) => a - b )
		.map( ( seconds ) => ( {
			value: String( seconds ),
			label: intervalLabel( seconds ),
		} ) );
}

export { intervalLabel, pollIntervalOptions };
