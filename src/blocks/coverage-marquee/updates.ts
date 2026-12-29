/**
 * Internal dependencies
 */
import { CHECK_EVENT, type CheckEventDetail } from '../shared/check-event';
import { isFeedPolling } from '../shared/feed-polling';
import { POLL_EVENT, type PollEventDetail } from '../shared/poll-event';
import { pollWait } from '../rolling-coverage/poll-backoff';
import { shareRequests } from '../rolling-coverage/shared-requests';
import { createMarquee } from './marquee';
import { goneAt, isMarqueeReply, marqueeUrl } from './request';
import type { Direction, MarqueeReply } from './types';

export const MARQUEE_SELECTOR =
	'.wp-block-newspack-rolling-coverage-coverage-marquee[data-coverage-id]';
const BAR_SELECTOR = '.newspack-rolling-coverage-marquee-bar';
const POLL_INTERVAL = 30;

const spread = 0.5 + Math.random() * 0.5;

// Every reader's page asks the same URL without credentials, so caches answer
// most of them. A site that refuses that, as one behind HTTP authentication
// does, gets the browser's own from then on.
let requestCredentials: RequestCredentials = 'omit';

const fetchItems = shareRequests( async ( url: string ) => {
	const credentials = requestCredentials;
	const response = await fetch( url, { credentials } );

	if (
		credentials === 'omit' &&
		( response.status === 401 || response.status === 403 )
	) {
		requestCredentials = 'same-origin';
		return fetch( url, { credentials: requestCredentials } );
	}

	return response;
} );

/**
 * Keeps the bar around marquees only while one of them shows: hidden while
 * they are all hidden, and gone with the last.
 *
 * @param {HTMLElement|null} bar The bar, if there is one.
 */
function updateBar( bar: HTMLElement | null ): void {
	if ( ! bar ) {
		return;
	}

	const marquees = Array.from(
		bar.querySelectorAll< HTMLElement >( MARQUEE_SELECTOR )
	);

	if ( marquees.length ) {
		bar.hidden = marquees.every( ( marquee ) => marquee.hidden );
	} else {
		bar.remove();
	}
}

/**
 * Rolls a marquee and keeps its entries current: on a timer, or when a feed
 * of the same coverage on the page reports a change.
 *
 * @param {HTMLElement} root The block's wrapper.
 */
export function start( root: HTMLElement ): void {
	const { coverageId: id, status, latest, text, words, time } = root.dataset;
	const coverageId = Number( id );
	const restUrl = window.newspackCoverageMarquee?.restUrl;
	const marquee = createMarquee( root, {
		speed: Number( root.dataset.speed ),
		direction: root.dataset.direction as Direction,
	} );

	if ( ! marquee || ! restUrl || ! coverageId || status !== 'active' ) {
		return;
	}

	const url = marqueeUrl( restUrl, coverageId, {
		latest: latest ?? '',
		text: text ?? '',
		words: words ?? '',
		time: time ?? '',
	} );
	const listeners = new AbortController();
	const { signal } = listeners;

	let { marker, version } = root.dataset;
	let rendered = Number( root.dataset.rendered ) || 0;
	let failures = 0;
	let minPollInterval = 0;
	let timer: number | null = null;
	let nextCheckAt = 0;
	let isAsking = false;
	let isFeedFailing = false;

	const stop = () => {
		listeners.abort();
		window.clearTimeout( timer ?? undefined );
		marquee.destroy();
	};

	const end = () => {
		const bar = root.closest< HTMLElement >( BAR_SELECTOR );

		stop();
		root.remove();
		updateBar( bar );
	};

	/**
	 * Whether to go on. A block taken off the page, as with the feed around
	 * it, stops for good.
	 *
	 * @return {boolean} False once stopped.
	 */
	const isRunning = () => {
		if ( ! signal.aborted && ! root.isConnected ) {
			stop();
		}

		return ! signal.aborted;
	};

	const schedule = () => {
		window.clearTimeout( timer ?? undefined );

		const wait = pollWait(
			Math.max( POLL_INTERVAL, minPollInterval ) * 1000,
			failures,
			spread
		);

		nextCheckAt = Date.now() + wait;
		timer = window.setTimeout( onTimer, wait );
	};

	/**
	 * Shows a reply, unless a cache kept it from before what the page has.
	 *
	 * @param {MarqueeReply} reply The route's reply.
	 */
	const apply = ( reply: MarqueeReply ) => {
		if ( reply.rendered < rendered ) {
			return;
		}

		rendered = reply.rendered;

		if ( reply.status === 'archived' ) {
			end();
			return;
		}

		minPollInterval = Number( reply.minPollInterval ) || 0;
		marker = reply.marker;

		if ( reply.version === version ) {
			return;
		}

		version = reply.version;
		root.hidden = ! reply.html;
		updateBar( root.closest< HTMLElement >( BAR_SELECTOR ) );
		marquee.setItems( reply.html );
	};

	const ask = async () => {
		if ( isAsking || document.hidden || ! isRunning() ) {
			return;
		}

		isAsking = true;

		try {
			const response = await fetchItems( url );
			const reply: unknown = await response.json().catch( () => null );
			const gone = goneAt( response.status, reply );

			if ( ! isRunning() ) {
				return;
			}

			if ( gone !== null ) {
				if ( gone >= rendered ) {
					end();
				}
			} else if ( response.ok && isMarqueeReply( reply ) ) {
				apply( reply );
			} else {
				throw new Error( String( response.status ) );
			}

			failures = 0;
		} catch {
			failures++;
		} finally {
			isAsking = false;
		}

		if ( isRunning() ) {
			schedule();
		}
	};

	/**
	 * Asks when a check is due, unless a feed on the page does the checking.
	 * After a failure of either, the marquee asks for itself.
	 */
	const onTimer = () => {
		timer = null;

		if ( document.hidden || ! isRunning() ) {
			return;
		}

		if ( ! failures && ! isFeedFailing && isFeedPolling( coverageId ) ) {
			schedule();
			return;
		}

		ask();
	};

	document.addEventListener(
		'visibilitychange',
		() => {
			if ( document.hidden || timer ) {
				return;
			}

			if ( Date.now() >= nextCheckAt ) {
				onTimer();
			} else {
				timer = window.setTimeout( onTimer, nextCheckAt - Date.now() );
			}
		},
		{ signal }
	);

	document.addEventListener(
		CHECK_EVENT,
		( event ) => {
			const { detail } = event as CustomEvent< CheckEventDetail >;

			if ( detail.coverageId === coverageId && detail.result ) {
				isFeedFailing = detail.result.outcome === 'failed';
			}
		},
		{ signal }
	);

	document.addEventListener(
		POLL_EVENT,
		( event ) => {
			const { detail } = event as CustomEvent< PollEventDetail >;

			if ( detail.coverageId !== coverageId ) {
				return;
			}

			isFeedFailing = false;

			if ( failures && Date.now() < nextCheckAt ) {
				return;
			}

			// The feed's own reply can come from a cache too, and doesn't say
			// how old it is, so the marquee's reply decides whether it ended.
			if (
				detail.status === 'archived' ||
				( detail.marker && detail.marker !== marker )
			) {
				ask();
			}
		},
		{ signal }
	);

	// A page cache can hold an old copy of the page, so the first check comes
	// at once, after a feed's script had its turn to report its own.
	timer = window.setTimeout( onTimer, 0 );
}
