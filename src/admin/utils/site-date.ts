/**
 * External dependencies.
 */
import { dateI18n, getSettings } from '@wordpress/date';

/**
 * Adds seconds to a PHP time format, right after its minutes (`i`), with the
 * same separator the format puts before the minutes: `g:i a` becomes
 * `g:i:s a` and `H.i` becomes `H.i.s`. Only ASCII punctuation is reused;
 * anything else before the minutes, such as the `h` in `G\hi` or the `時` in
 * `G時i分`, gets a colon. A format with no minutes, or one that already shows
 * seconds, is returned as it is. Backslash-escaped characters are literal
 * text, so they are skipped.
 *
 * @param {string} pattern A PHP date format.
 * @return {string} The format with seconds.
 */
function withSeconds( pattern: string ): string {
	let minutes = -1;
	for ( let i = 0; i < pattern.length; i++ ) {
		const char = pattern[ i ];
		if ( char === '\\' ) {
			i++;
		} else if ( char === 's' ) {
			return pattern;
		} else if ( char === 'i' && minutes === -1 ) {
			minutes = i;
		}
	}
	if ( minutes === -1 ) {
		return pattern;
	}
	const before = pattern[ minutes - 1 ] ?? '';
	const separator =
		before !== '\\' && /^[!-/:-@[-`{-~]$/.test( before ) ? before : ':';
	return (
		pattern.slice( 0, minutes + 1 ) +
		separator +
		's' +
		pattern.slice( minutes + 1 )
	);
}

/**
 * Formats an instant in the site's date and time formats (Settings >
 * General), with seconds, in the site's time zone. The shared list helpers
 * have no seconds, which the Slack monitor needs.
 *
 * @param {Date} value The instant.
 * @return {string} The formatted date and time, or '' with no valid value.
 */
function formatSiteDateTimeWithSeconds( value: Date ): string {
	if ( isNaN( value.getTime() ) ) {
		return '';
	}
	const { date, time } = getSettings().formats;
	return dateI18n( `${ date } ${ withSeconds( time ) }`, value );
}

export { formatSiteDateTimeWithSeconds, withSeconds };
