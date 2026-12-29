/**
 * Internal dependencies
 */
import { POLL_EVENT, type PollEventDetail } from '../shared/poll-event';
import { readCheck } from '../shared/check-event';
import { pollWait } from '../rolling-coverage/poll-backoff';
import { shareRequests } from '../rolling-coverage/shared-requests';
import { createMarquee } from './marquee';
import { isMarqueeReply, marqueeUrl } from './request';
import type { Direction, MarqueeReply } from './types';
import './style.scss';

const MARQUEE_SELECTOR =
	'.wp-block-newspack-rolling-coverage-coverage-marquee[data-coverage-id]';
const BAR_SELECTOR = '.newspack-rolling-coverage-marquee-bar';
const FEED_SELECTOR = '.wp-block-newspack-rolling-coverage-rolling-coverage';
const POLL_INTERVAL = 30;

const spread = 0.5 + Math.random() * 0.5;

/**
 * Asks the marquee route. Every reader's page asks the same URL without
 * credentials, so caches answer most of them. A site that refuses such a
 * request, as one behind HTTP authentication does, gets it again with the
 * browser's own.
 */
const fetchItems = shareRequests( async ( url: string ) => {
	const response = await fetch( url, { credentials: 'omit' } );

	return response.status === 401 || response.status === 403
		? fetch( url, { credentials: 'same-origin' } )
		: response;
} );

/**
 * Whether a Rolling Coverage feed of the coverage on the page is checking
 * for new entries on a timer. Its polls say when the coverage changed, so
 * the marquee needs no timer of its own meanwhile.
 *
 * @param {number} coverageId Coverage ID.
 * @return {boolean} Whether one is.
 */
function isFeedPolling( coverageId: number ): boolean {
	return Array.from(
		document.querySelectorAll< HTMLElement >( FEED_SELECTOR )
	).some(
		( feed ) =>
			Number( feed.dataset.coverageId ) === coverageId &&
			readCheck( feed ).state !== 'idle'
	);
}

/**
 * Rolls a marquee and keeps its entries current: on a timer, or when a feed
 * of the same coverage on the page reports a change.
 *
 * @param {HTMLElement} root The block's wrapper.
 */
function start( root: HTMLElement ): void {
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

	let { marker, version } = root.dataset;
	let failures = 0;
	let minPollInterval = 0;
	let timer: number | null = null;
	let nextCheckAt = 0;
	let isAsking = false;
	let hasEnded = false;

	const end = () => {
		hasEnded = true;
		window.clearTimeout( timer ?? undefined );
		marquee.destroy();
		( root.closest( BAR_SELECTOR ) ?? root ).remove();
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

	const apply = ( reply: MarqueeReply ) => {
		if ( reply.status === 'archived' ) {
			end();
			return;
		}

		minPollInterval = Number( reply.minPollInterval ) || 0;
		marker = reply.marker;

		if ( reply.version !== version ) {
			version = reply.version;
			root.hidden = ! reply.html;
			marquee.setItems( reply.html );
		}
	};

	const ask = async () => {
		if ( isAsking || hasEnded || document.hidden ) {
			return;
		}

		isAsking = true;

		try {
			const response = await fetchItems( url );
			const reply: unknown = response.ok ? await response.json() : null;

			if ( ! isMarqueeReply( reply ) ) {
				throw new Error( String( response.status ) );
			}

			failures = 0;
			apply( reply );
		} catch {
			failures++;
		}

		isAsking = false;

		if ( ! hasEnded ) {
			schedule();
		}
	};

	const onTimer = () => {
		timer = null;

		if ( document.hidden ) {
			return;
		}

		if ( isFeedPolling( coverageId ) ) {
			schedule();
			return;
		}

		ask();
	};

	document.addEventListener( 'visibilitychange', () => {
		if (
			! document.hidden &&
			! timer &&
			! hasEnded &&
			Date.now() >= nextCheckAt
		) {
			onTimer();
		}
	} );

	document.addEventListener( POLL_EVENT, ( event ) => {
		const { detail } = event as CustomEvent< PollEventDetail >;

		if ( detail.coverageId !== coverageId || hasEnded ) {
			return;
		}

		if ( detail.status === 'archived' ) {
			end();
		} else if ( detail.marker && detail.marker !== marker ) {
			ask();
		}
	} );

	// A page cache can hold an old copy of the page, so the first check comes
	// at once, after a feed's script had its turn to report its own.
	timer = window.setTimeout( onTimer, 0 );
}

document
	.querySelectorAll< HTMLElement >( MARQUEE_SELECTOR )
	.forEach( ( root ) => start( root ) );
