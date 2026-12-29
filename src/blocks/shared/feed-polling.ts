/**
 * Internal dependencies
 */
import { readCheck } from './check-event';

const FEED_SELECTOR = '.wp-block-newspack-rolling-coverage-rolling-coverage';

/**
 * Whether a Rolling Coverage feed of the coverage on the page is checking
 * for new entries on a timer. Its polls tell the page's other blocks what
 * changed (POLL_EVENT), so they need no timer of their own meanwhile.
 *
 * @param {number} coverageId Coverage ID.
 * @return {boolean} Whether one is.
 */
export function isFeedPolling( coverageId: number ): boolean {
	return Array.from(
		document.querySelectorAll< HTMLElement >( FEED_SELECTOR )
	).some(
		( feed ) =>
			Number( feed.dataset.coverageId ) === coverageId &&
			readCheck( feed ).state !== 'idle'
	);
}
