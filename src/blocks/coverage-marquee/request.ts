/**
 * Internal dependencies
 */
import type { MarqueeReply } from './types';

/**
 * What a marquee's entries depend on, as the route names it.
 */
export interface MarqueeQuery {
	latest: string | number;
	text: string;
	words: string | number;
	time: string | number;
}

/**
 * The URL of a coverage's marquee entries. The parameters always come in the
 * same order, so pages with the same settings share one cached reply.
 *
 * @param {string}       restUrl    The route up to the coverage ID.
 * @param {number}       coverageId Coverage ID.
 * @param {MarqueeQuery} query      The block's settings.
 * @return {string} The URL.
 */
export function marqueeUrl(
	restUrl: string,
	coverageId: number,
	query: MarqueeQuery
): string {
	const url = new URL( restUrl, window.location.href );
	const suffix = `${ coverageId }/marquee`;

	// Without pretty permalinks the route is a query argument.
	if ( url.searchParams.has( 'rest_route' ) ) {
		url.searchParams.set(
			'rest_route',
			`${ url.searchParams.get( 'rest_route' ) }${ suffix }`
		);
	} else {
		url.pathname += suffix;
	}

	url.searchParams.set( 'latest', String( query.latest ) );
	url.searchParams.set( 'text', query.text );
	url.searchParams.set( 'words', String( query.words ) );
	url.searchParams.set( 'time', String( query.time ) );

	return url.toString();
}

/**
 * Whether a reply is the marquee route's.
 *
 * @param {unknown} reply The reply's body.
 * @return {boolean} True when it is.
 */
export function isMarqueeReply( reply: unknown ): reply is MarqueeReply {
	const fields = reply as Partial< MarqueeReply > | null;

	return (
		typeof fields === 'object' &&
		fields !== null &&
		typeof fields.html === 'string' &&
		typeof fields.version === 'string' &&
		typeof fields.marker === 'string' &&
		typeof fields.status === 'string'
	);
}
