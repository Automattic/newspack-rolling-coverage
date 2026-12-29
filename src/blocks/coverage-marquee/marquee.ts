/**
 * Internal dependencies
 */
import type { Direction } from './types';

// What the strip is doing, for the stylesheet. Attributes rather than classes,
// since the editor writes the wrapper's whole class each time it renders.
const ROLLING = 'data-rolling';
const STILL = 'data-still';
const PAUSED = 'data-paused';
const FOCUSED = 'data-focused';
const AT_START = 'data-at-start';

const PREFIX = 'newspack-rolling-coverage-marquee';
const REDUCED_MOTION_QUERY = '(prefers-reduced-motion: reduce)';

const DEFAULT_SPEED = 4;

// Room left before a link brought into view, for its focus outline.
const FOCUS_ROOM = 8;

type Hold = 'button' | 'hover' | 'focus' | 'editor';

export interface MarqueeSettings {
	speed: number;
	direction: Direction;
	isHeld?: boolean;
}

export interface Marquee {
	setItems: ( html: string ) => void;
	hold: ( isHeld: boolean ) => void;
	destroy: () => void;
}

/**
 * How far the text travels in a second. The setting counts in em, so larger
 * text keeps pace, and it's the same however long the entries are.
 *
 * @param {number} speed    The block's Speed setting.
 * @param {number} fontSize The text's size, in pixels.
 * @return {number} Pixels a second.
 */
export function pixelsPerSecond( speed: number, fontSize: number ): number {
	return ( speed > 0 ? speed : DEFAULT_SPEED ) * fontSize;
}

/**
 * Where to move a strip so a focused link shows whole, or starts in view when
 * it's longer than the strip.
 *
 * @param {Object} strip          Measurements, in pixels along the direction text is read in.
 * @param {number} strip.position How far the strip has moved.
 * @param {number} strip.visible  How much of it shows.
 * @param {number} strip.length   The length of one loop.
 * @param {number} strip.start    Where the link starts.
 * @param {number} strip.width    The link's length.
 * @return {number} The new position; the same one when the link already shows.
 */
export function positionShowing( {
	position,
	visible,
	length,
	start,
	width,
}: {
	position: number;
	visible: number;
	length: number;
	start: number;
	width: number;
} ): number {
	const isShown = start >= position && start + width <= position + visible;

	return isShown
		? position
		: Math.min( Math.max( start - FOCUS_ROOM, 0 ), length );
}

/**
 * Rolls a marquee's list of entries.
 *
 * The strip holds the list and one copy of it, side by side. It moves by
 * exactly one list, then starts over, where the copy and the list show the
 * same. The copy is hidden from assistive technology and out of the tab order.
 *
 * It stands still, and scrolls by hand, when everything fits or the reader
 * asks for less motion. New entries go into whichever of the two is out of
 * view when the loop starts over, so nothing that shows is ever replaced: the
 * strip rolls from the old entries into the new ones, then the other one
 * follows at the next start.
 *
 * @param {HTMLElement}     root     The block's wrapper.
 * @param {MarqueeSettings} settings Its speed and direction, and whether it starts held in place.
 * @return {Marquee|null} The marquee's controls, or null without its parts.
 */
export function createMarquee(
	root: HTMLElement,
	settings: MarqueeSettings
): Marquee | null {
	const viewport = root.querySelector< HTMLElement >(
		`.${ PREFIX }__viewport`
	);
	const track = root.querySelector< HTMLElement >( `.${ PREFIX }__track` );
	const list = root.querySelector< HTMLElement >( `.${ PREFIX }__list` );
	const view = root.ownerDocument.defaultView;

	if ( ! viewport || ! track || ! list || ! view ) {
		return null;
	}

	const button = root.querySelector< HTMLButtonElement >(
		`.${ PREFIX }__pause`
	);

	const isReverse = settings.direction === 'reverse';
	const isRtl = view.getComputedStyle( root ).direction === 'rtl';
	const reducedMotion = view.matchMedia( REDUCED_MOTION_QUERY );
	const holds = new Set< Hold >( settings.isHeld ? [ 'editor' ] : [] );
	const listeners = new view.AbortController();
	const { signal } = listeners;

	const observer = new view.ResizeObserver( () => refresh() );

	let hasMoved = false;
	let copy: HTMLElement | null = null;
	let animation: Animation | null = null;
	let length = 0;
	let visible = 0;
	let speed = 0;
	let waiting: string | null = null;
	let arriving: string | null = null;

	const widthOf = ( element: HTMLElement ): number =>
		element.getBoundingClientRect().width / scale();

	/**
	 * How much the page around the block is scaled, as the editor's zoomed
	 * out view does, since the strip moves in unscaled pixels. The strip's
	 * unscaled width is only known to the pixel, so a difference that small
	 * is rounding, and counting it would leave a seam in the loop.
	 *
	 * @return {number} The scale.
	 */
	function scale(): number {
		const { offsetWidth = 0 } = track ?? {};
		const width = track?.getBoundingClientRect().width ?? 0;

		return offsetWidth && Math.abs( width - offsetWidth ) > 1
			? width / offsetWidth
			: 1;
	}

	/**
	 * How far into the loop the strip is, whichever way it moves.
	 *
	 * @return {number} Pixels from the start of the list.
	 */
	function position(): number {
		const progress =
			animation?.effect?.getComputedTiming().progress ??
			( isReverse ? 1 : 0 );

		return ( isReverse ? 1 - progress : progress ) * length;
	}

	const isHeld = () => holds.size > 0;

	function applyHolds(): void {
		if ( isHeld() ) {
			animation?.pause();
			return;
		}

		if ( animation?.playState === 'paused' ) {
			animation.play();
		}

		if ( animation ) {
			hasMoved = true;
			root.removeAttribute( AT_START );
		}
	}

	function setHold( hold: Hold, on: boolean ): void {
		if ( on ) {
			holds.add( hold );
		} else {
			holds.delete( hold );
		}

		applyHolds();
	}

	function fillCopy( html: string ): void {
		if ( ! copy ) {
			return;
		}

		copy.innerHTML = html;
		copy.querySelectorAll( 'a' ).forEach( ( link ) => {
			link.tabIndex = -1;
		} );
	}

	/**
	 * Runs one loop after another from a position, or a single one while
	 * entries wait to come in at its end.
	 *
	 * @param {number} from Where to start, in pixels from the start of the list.
	 */
	function roll( from: number ): void {
		const at = ( offset: number ) => ( {
			transform: `translateX(${ isRtl ? offset : -offset }px)`,
		} );
		const duration = ( length / speed ) * 1000;
		const done = length ? Math.min( from / length, 1 ) : 0;

		animation?.cancel();
		animation = ( track as HTMLElement ).animate(
			isReverse ? [ at( length ), at( 0 ) ] : [ at( 0 ), at( length ) ],
			{
				duration,
				iterations: hasEntriesComing() ? 1 : Infinity,
				fill: 'both',
			}
		);
		animation.currentTime = ( isReverse ? 1 - done : done ) * duration;
		animation.onfinish = startOver;
		applyHolds();
	}

	const hasEntriesComing = () => waiting !== null || arriving !== null;
	const startPosition = () => ( isReverse ? length : 0 );

	/**
	 * Ends the running loop at its next start. The strip then holds its last
	 * frame, which shows the same as the first, until startOver() runs.
	 */
	function stopAtNextStart(): void {
		const timing = animation?.effect?.getComputedTiming();

		if ( timing ) {
			animation?.effect?.updateTiming( {
				iterations: ( timing.currentIteration ?? 0 ) + 1,
			} );
		}
	}

	/**
	 * Starts the next loop, bringing entries in on the side that is out of
	 * view: the copy when the strip moves forward, the list in reverse.
	 */
	function startOver(): void {
		if ( ! root.isConnected ) {
			destroy();
			return;
		}

		if ( arriving !== null ) {
			if ( isReverse ) {
				fillCopy( arriving );
			} else {
				( list as HTMLElement ).innerHTML = arriving;
			}

			arriving = null;

			if ( waiting === null ) {
				refresh( true );
				return;
			}
		} else if ( waiting !== null ) {
			arriving = waiting;
			waiting = null;

			if ( isReverse ) {
				( list as HTMLElement ).innerHTML = arriving;
			} else {
				fillCopy( arriving );
			}
		}

		length = widthOf( list as HTMLElement );
		roll( startPosition() );
	}

	/**
	 * Stops the strip and lays the list out to be read and scrolled by hand.
	 */
	function standStill(): void {
		animation?.cancel();
		animation = null;
		copy?.remove();
		copy = null;
		root.removeAttribute( ROLLING );
		root.removeAttribute( AT_START );
		root.toggleAttribute( STILL, true );

		const newest = waiting ?? arriving;

		waiting = null;
		arriving = null;

		if ( newest !== null ) {
			setItems( newest );
		}
	}

	/**
	 * Stops for good, leaving the markup as it was.
	 */
	function destroy(): void {
		listeners.abort();
		observer.disconnect();
		waiting = null;
		arriving = null;
		standStill();
		[ STILL, PAUSED, FOCUSED ].forEach( ( name ) =>
			root.removeAttribute( name )
		);
	}

	/**
	 * Measures the strip, then rolls it or leaves it still. A strip that
	 * already rolls carries on from where it is.
	 *
	 * @param {boolean} [isStart] Whether the strip is at the start of a loop.
	 */
	function refresh( isStart = false ): void {
		if ( ! root.isConnected ) {
			destroy();
			return;
		}

		const last = ( list as HTMLElement ).lastElementChild;
		const gap = last
			? parseFloat( view!.getComputedStyle( last ).paddingInlineEnd ) || 0
			: 0;
		const newVisible = ( viewport as HTMLElement ).clientWidth;
		const newLength = widthOf( list as HTMLElement );
		const rolls =
			! reducedMotion.matches &&
			!! last &&
			newVisible > 0 &&
			newLength - gap > newVisible + 1;

		visible = newVisible;

		if ( ! rolls ) {
			standStill();
			return;
		}

		const newSpeed = pixelsPerSecond(
			settings.speed,
			parseFloat( view!.getComputedStyle( track! ).fontSize ) || 16
		);

		if (
			animation &&
			! isStart &&
			Math.abs( newLength - length ) < 0.1 &&
			newSpeed === speed
		) {
			return;
		}

		const isStarting = ! animation;
		const scrolled = Math.abs( ( viewport as HTMLElement ).scrollLeft );
		let from: number | null = null;

		if ( animation && ! isStart ) {
			from = Math.min( position(), newLength );
		} else if ( isStarting && scrolled ) {
			// The reader scrolled the strip by hand before it rolled.
			from = Math.min( scrolled, newLength );
		}

		length = newLength;
		speed = newSpeed;
		( viewport as HTMLElement ).scrollLeft = 0;
		root.removeAttribute( STILL );
		root.toggleAttribute( ROLLING, true );

		if ( ! copy ) {
			copy = ( list as HTMLElement ).cloneNode() as HTMLElement;
			copy.removeAttribute( 'aria-label' );
			copy.setAttribute( 'aria-hidden', 'true' );
			fillCopy( ( list as HTMLElement ).innerHTML );
			( track as HTMLElement ).append( copy );
		}

		root.toggleAttribute( AT_START, ! hasMoved && ! from );
		// Gives the fade at the start its first frame, to open from.
		void ( viewport as HTMLElement ).offsetWidth;
		roll( from ?? startPosition() );

		const focused = root.ownerDocument.activeElement;

		if ( isStarting && ( list as HTMLElement ).contains( focused ) ) {
			holdAt( focused as HTMLElement );
		}
	}

	/**
	 * How much of the strip a pause button that shows only at times covers
	 * now: it stays over the text while the strip is paused.
	 *
	 * @return {number} Pixels at the end of the strip.
	 */
	function covered(): number {
		if (
			! root.hasAttribute( PAUSED ) ||
			! button?.classList.contains( 'is-focus-only' )
		) {
			return 0;
		}

		const end = ( viewport as HTMLElement ).getBoundingClientRect();
		const box = button.getBoundingClientRect();

		return (
			( isRtl ? box.right - end.left : end.right - box.left ) / scale()
		);
	}

	/**
	 * Holds a rolling strip while a link has keyboard focus, and brings the
	 * link into view.
	 *
	 * @param {HTMLElement} link The focused link.
	 */
	function holdAt( link: HTMLElement ): void {
		if ( ! animation || ! link.matches( ':focus-visible' ) ) {
			return;
		}

		setHold( 'focus', true );
		root.toggleAttribute( FOCUSED, true );

		const listBox = ( list as HTMLElement ).getBoundingClientRect();
		const box = link.getBoundingClientRect();
		const start =
			( isRtl ? listBox.right - box.right : box.left - listBox.left ) /
			scale();
		const target = positionShowing( {
			position: position(),
			visible: visible - covered(),
			length,
			start,
			width: box.width / scale(),
		} );
		const timing = animation.effect!.getComputedTiming();
		const done = length ? target / length : 0;

		animation.currentTime =
			( ( timing.currentIteration ?? 0 ) +
				Math.min( isReverse ? 1 - done : done, 0.9999 ) ) *
			Number( timing.duration );
	}

	/**
	 * Shows new entries: at the next start of a loop, or at once in a strip
	 * that stands still, unless the reader is on one of its links.
	 *
	 * @param {string} html The entries, as the server renders them.
	 */
	function setItems( html: string ): void {
		if ( ! animation ) {
			if (
				( list as HTMLElement ).contains(
					root.ownerDocument.activeElement
				)
			) {
				waiting = html;
				return;
			}

			waiting = null;
			( list as HTMLElement ).innerHTML = html;
			refresh();
			return;
		}

		waiting = html;

		if (
			! isReverse &&
			arriving === null &&
			position() + visible <= length
		) {
			arriving = html;
			waiting = null;
			fillCopy( html );
		}

		stopAtNextStart();
	}

	list.addEventListener(
		'focusin',
		( event ) => holdAt( event.target as HTMLElement ),
		{ signal }
	);

	list.addEventListener(
		'focusout',
		( event ) => {
			if ( list.contains( event.relatedTarget as Node | null ) ) {
				return;
			}

			root.removeAttribute( FOCUSED );
			setHold( 'focus', false );

			if ( ! animation && waiting !== null ) {
				// The browser still counts the link as focused until this event is over.
				view.setTimeout( () => {
					if ( waiting !== null && ! signal.aborted ) {
						setItems( waiting );
					}
				} );
			}
		},
		{ signal }
	);

	viewport.addEventListener(
		'pointerenter',
		( event ) => {
			if ( event.pointerType === 'mouse' ) {
				setHold( 'hover', true );
			}
		},
		{ signal }
	);
	viewport.addEventListener(
		'pointerleave',
		() => setHold( 'hover', false ),
		{ signal }
	);

	// A press would move focus into the copy, which assistive technology can't
	// see. The click still follows the link.
	track.addEventListener(
		'mousedown',
		( event ) => {
			if ( copy?.contains( event.target as Node ) ) {
				event.preventDefault();
			}
		},
		{ signal }
	);

	button?.addEventListener(
		'click',
		() => {
			const isPaused = ! holds.has( 'button' );

			root.toggleAttribute( PAUSED, isPaused );
			button.setAttribute(
				'aria-label',
				( isPaused
					? button.dataset.labelResume
					: button.dataset.labelPause ) ?? ''
			);
			setHold( 'button', isPaused );
		},
		{ signal }
	);

	reducedMotion.addEventListener( 'change', () => refresh(), { signal } );

	observer.observe( viewport );
	observer.observe( list );
	refresh();

	return {
		setItems,
		hold: ( on ) => setHold( 'editor', on ),
		destroy,
	};
}
