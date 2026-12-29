/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { isMarqueeReply, marqueeUrl } from './request';
import type { CoverageMarqueeAttributes } from './types';

const REQUEST_DELAY_MS = 300;
const RETRY_MS = 5000;
const RETRY_MAX_MS = 60000;

/**
 * The entries of a coverage as the site renders them, asked again shortly
 * after a setting they depend on changes. The last ones stay meanwhile, and
 * while requests fail, which it repeats, less and less often, until one is
 * answered.
 *
 * @param {string}  restUrl                  The route up to the coverage ID.
 * @param {number}  coverageId               Coverage ID, or 0 for none.
 * @param {Object}  attributes               The block's settings.
 * @param {number}  attributes.latestCount   How many entries to show.
 * @param {string}  attributes.entryText     What to show of each entry.
 * @param {number}  attributes.excerptLength How many words an excerpt keeps.
 * @param {boolean} attributes.showTime      Whether each starts with its time.
 * @return {Object} List items, null until the first reply, and whether the last request failed.
 */
export function useItems(
	restUrl: string,
	coverageId: number,
	{
		latestCount,
		entryText,
		excerptLength,
		showTime,
	}: Pick<
		CoverageMarqueeAttributes,
		'latestCount' | 'entryText' | 'excerptLength' | 'showTime'
	>
): { items: string | null; hasFailed: boolean } {
	const [ loaded, setLoaded ] = useState< {
		coverageId: number;
		html: string;
	} | null >( null );
	const [ failedUrl, setFailedUrl ] = useState( '' );
	const url =
		coverageId && restUrl
			? marqueeUrl( restUrl, coverageId, {
					latest: latestCount,
					text: entryText,
					words: excerptLength,
					time: showTime ? 1 : 0,
				} )
			: '';

	useEffect( () => {
		if ( ! url ) {
			return;
		}

		let isCurrent = true;
		let retry = RETRY_MS;
		let timer = setTimeout( load, REQUEST_DELAY_MS );

		async function load() {
			let reply: unknown = null;

			try {
				reply = await apiFetch( { url } );
			} catch {
				reply = null;
			}

			if ( ! isCurrent ) {
				return;
			}

			if ( isMarqueeReply( reply ) ) {
				setLoaded( { coverageId, html: reply.html } );
				setFailedUrl( '' );
				return;
			}

			setFailedUrl( url );
			timer = setTimeout( load, retry );
			retry = Math.min( retry * 2, RETRY_MAX_MS );
		}

		return () => {
			isCurrent = false;
			clearTimeout( timer );
		};
	}, [ url, coverageId ] );

	return {
		items: loaded?.coverageId === coverageId ? loaded.html : null,
		hasFailed: !! url && failedUrl === url,
	};
}
