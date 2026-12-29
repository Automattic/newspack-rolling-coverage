/**
 * The Coverage Marquee's strip: when it rolls, how it brings entries in, and
 * what it asks the server.
 */
import {
	createMarquee,
	pixelsPerSecond,
	positionShowing,
} from '../../src/blocks/coverage-marquee/marquee';
import {
	isMarqueeReply,
	marqueeUrl,
} from '../../src/blocks/coverage-marquee/request';
import {
	firstWords,
	sampleItems,
} from '../../src/blocks/coverage-marquee/samples';

const VIEWPORT = 100;
const PX_PER_CHARACTER = 10;

let reducesMotion = false;
let motionChanged = () => {};

/**
 * A stand-in for the browser's animation, ended by the test.
 */
class FakeAnimation {
	currentTime = 0;
	playState = 'running';
	onfinish: ( () => void ) | null = null;
	timing: { duration: number; iterations: number };

	effect = {
		getComputedTiming: () => ( {
			...this.timing,
			currentIteration: Math.floor(
				this.currentTime / this.timing.duration
			),
			progress:
				( this.currentTime / this.timing.duration ) % 1 ||
				Number( this.currentTime >= this.timing.duration ),
		} ),
		updateTiming: ( timing: { iterations: number } ) => {
			Object.assign( this.timing, timing );
		},
	};

	constructor( timing: { duration: number; iterations: number } ) {
		this.timing = { ...timing };
	}

	pause() {
		this.playState = 'paused';
	}

	play() {
		this.playState = 'running';
	}

	cancel() {
		this.playState = 'idle';
	}
}

const items = ( ...titles: string[] ) =>
	titles
		.map(
			( title ) =>
				`<li class="newspack-rolling-coverage-marquee__item"><a href="#">${ title }</a></li>`
		)
		.join( '' );

/**
 * Makes a link match `:focus-visible`, which the test page never does.
 *
 * @param {HTMLElement} link The link.
 */
function showsFocus( link: HTMLElement ) {
	link.matches = ( selector ) => selector === ':focus-visible';
}

/**
 * A marquee as the server renders it, in a page without layout: each
 * character is ten pixels wide and the strip shows a hundred.
 *
 * @param {string} html      Its entries.
 * @param {string} direction Which way it moves.
 * @return {Object} The block, its controls, and what it holds and runs.
 */
function start( html: string, direction: 'forward' | 'reverse' = 'forward' ) {
	const root = document.createElement( 'div' );
	const part = 'newspack-rolling-coverage-marquee';

	root.innerHTML = `
		<div class="${ part }__viewport"><div class="${ part }__track"><ul class="${ part }__list" aria-label="Latest updates">${ html }</ul></div></div>
		<button class="${ part }__pause" aria-label="Pause" data-label-pause="Pause" data-label-resume="Resume"></button>`;
	document.body.replaceChildren( root );

	const viewport = root.querySelector( `.${ part }__viewport` )!;
	const track = root.querySelector< HTMLElement >( `.${ part }__track` )!;
	let running: FakeAnimation | null = null;

	Object.defineProperty( viewport, 'clientWidth', { value: VIEWPORT } );
	track.animate = ( ( _: unknown, timing: never ) => {
		running = new FakeAnimation( timing );
		return running;
	} ) as never;

	const marquee = createMarquee( root, { speed: 4, direction } )!;

	return {
		root,
		marquee,
		button: root.querySelector( 'button' )!,
		running: () => running!,
		lists: () =>
			Array.from( root.querySelectorAll( 'ul' ) ).map(
				( list ) => list.textContent
			),
		finish: () => {
			running!.currentTime =
				running!.timing.duration * running!.timing.iterations;
			running!.onfinish!();
		},
	};
}

beforeAll( () => {
	window.matchMedia = ( () => ( {
		get matches() {
			return reducesMotion;
		},
		addEventListener: ( _: string, onChange: () => void ) => {
			motionChanged = onChange;
		},
	} ) ) as never;
	window.ResizeObserver = class {
		observe() {}
		disconnect() {}
	} as never;
	HTMLElement.prototype.getBoundingClientRect = function ( this: Element ) {
		return {
			width: ( this.textContent ?? '' ).trim().length * PX_PER_CHARACTER,
		} as DOMRect;
	};
} );

beforeEach( () => {
	reducesMotion = false;
} );

describe( 'createMarquee', () => {
	const long = items( 'Fire is out', 'Two tugboats alongside' );

	it( 'rolls entries that do not fit, with a copy only the eye sees', () => {
		const { root, lists } = start( long );
		const copy = root.querySelectorAll( 'ul' )[ 1 ];

		expect( root.hasAttribute( 'data-rolling' ) ).toBe( true );
		expect( lists()[ 1 ] ).toBe( lists()[ 0 ] );
		expect( copy.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( copy.hasAttribute( 'aria-label' ) ).toBe( false );
		expect(
			Array.from( copy.querySelectorAll( 'a' ) ).every(
				( link ) => link.tabIndex === -1
			)
		).toBe( true );
	} );

	it( 'takes longer for more text, at the same pace', () => {
		const short = start( items( 'Twenty characters ok' ) );
		const double = start(
			items( 'Twenty characters ok', 'Twenty characters ok' )
		);

		expect( double.running().timing.duration ).toBe(
			short.running().timing.duration * 2
		);
	} );

	it( 'stands still when everything fits or motion is reduced', () => {
		expect( start( items( 'Fits' ) ).lists() ).toHaveLength( 1 );

		reducesMotion = true;
		const { root, lists } = start( long );

		expect( lists() ).toHaveLength( 1 );
		expect( root.hasAttribute( 'data-still' ) ).toBe( true );
	} );

	it.each( [
		[ 'forward', 1, 0 ],
		[ 'reverse', 0, 1 ],
	] as const )(
		'brings entries in out of view, moving %s',
		( direction, first, second ) => {
			const strip = start( long, direction );
			const old = strip.lists()[ 0 ];

			// Far enough that both lists show.
			strip.running().currentTime = strip.running().timing.duration * 0.9;
			strip.marquee.setItems(
				items( 'Ferry back in service on Friday' )
			);

			expect( strip.lists() ).toEqual( [ old, old ] );
			expect( strip.running().timing.iterations ).toBe( 1 );

			strip.finish();
			expect( strip.lists()[ first ] ).toMatch( /^Ferry/ );
			expect( strip.lists()[ second ] ).toBe( old );

			strip.finish();
			expect( strip.lists()[ first ] ).toMatch( /^Ferry/ );
			expect( strip.lists()[ second ] ).toMatch( /^Ferry/ );
			expect( strip.running().timing.iterations ).toBe( Infinity );
		}
	);

	it( 'keeps only the newest of several replies', () => {
		const strip = start( long, 'reverse' );

		strip.marquee.setItems( items( 'A reply that is out of date' ) );
		strip.marquee.setItems( items( 'The newest reply to arrive' ) );
		strip.finish();
		strip.finish();

		expect( strip.lists() ).toEqual( [
			'The newest reply to arrive',
			'The newest reply to arrive',
		] );
	} );

	it( 'stays paused when entries change', () => {
		const strip = start( long );

		strip.button.click();
		expect( strip.running().playState ).toBe( 'paused' );
		expect( strip.button.getAttribute( 'aria-label' ) ).toBe( 'Resume' );

		strip.marquee.setItems( items( 'Ferry back in service on Friday' ) );
		expect( strip.running().playState ).toBe( 'paused' );
		expect( strip.lists()[ 0 ] ).toMatch( /^Fire/ );

		strip.button.click();
		expect( strip.running().playState ).toBe( 'running' );
		expect( strip.button.getAttribute( 'aria-label' ) ).toBe( 'Pause' );
	} );

	it( 'updates a still strip at once, but not under the reader', () => {
		reducesMotion = true;
		const strip = start( long );

		strip.marquee.setItems( items( 'Second reply' ) );
		expect( strip.lists() ).toEqual( [ 'Second reply' ] );

		strip.root.querySelector( 'a' )!.focus();
		strip.marquee.setItems( items( 'Third reply' ) );
		expect( strip.lists() ).toEqual( [ 'Second reply' ] );
	} );

	it( 'holds a rolling strip under a focused link, and lets go after', () => {
		const strip = start( long );
		const link = strip.root.querySelector( 'a' )!;

		showsFocus( link );
		link.focus();
		expect( strip.running().playState ).toBe( 'paused' );

		link.blur();
		expect( strip.running().playState ).toBe( 'running' );
	} );

	it( 'starts held when a link already has focus', () => {
		reducesMotion = true;
		const strip = start( long );
		const link = strip.root.querySelector( 'a' )!;

		showsFocus( link );
		link.focus();
		reducesMotion = false;
		motionChanged();

		expect( strip.root.hasAttribute( 'data-rolling' ) ).toBe( true );
		expect( strip.running().playState ).toBe( 'paused' );
	} );

	it( 'brings a focused link out from under a button over the text', () => {
		const strip = start( items( 'Fire', 'Tugs', 'Ferry back in service' ) );
		const list = strip.root.querySelector( 'ul' )!;
		const viewport = strip.root.querySelector( '[class$=__viewport]' )!;
		const link = strip.root.querySelectorAll( 'a' )[ 1 ];
		const place = ( element: Element, left: number, right: number ) => {
			element.getBoundingClientRect = () =>
				( { left, right, width: right - left } ) as DOMRect;
		};

		// Whole in the strip's hundred pixels, but its end is under the button.
		place( viewport, 0, VIEWPORT );
		place( strip.button, VIEWPORT - 30, VIEWPORT );
		place( list, 0, 290 );
		place( link, 40, 80 );
		showsFocus( link );

		strip.button.classList.add( 'is-focus-only' );
		strip.button.click();
		link.focus();

		const { currentTime, timing } = strip.running();

		expect( ( currentTime / timing.duration ) * 290 ).toBeCloseTo( 32 );
	} );

	it( 'rolls on from where the reader scrolled it', () => {
		reducesMotion = true;
		const strip = start( long );
		const viewport = strip.root.querySelector( '[class$=__viewport]' )!;

		viewport.scrollLeft = 80;
		reducesMotion = false;
		motionChanged();

		expect(
			strip.running().currentTime / strip.running().timing.duration
		).toBeCloseTo( 80 / ( strip.lists()[ 0 ]!.length * PX_PER_CHARACTER ) );
	} );

	it( 'stops once it is off the page', () => {
		const strip = start( long );

		strip.root.remove();
		strip.finish();
		expect( strip.lists() ).toHaveLength( 1 );
		expect( strip.running().playState ).toBe( 'idle' );
	} );

	it( 'leaves the markup as it was once destroyed', () => {
		const strip = start( long );

		strip.marquee.destroy();
		expect( strip.lists() ).toHaveLength( 1 );
		expect( strip.root.getAttributeNames() ).toEqual( [] );
	} );
} );

describe( 'pixelsPerSecond', () => {
	it( 'follows the text size, and falls back for no speed', () => {
		expect( pixelsPerSecond( 4, 16 ) ).toBe( 64 );
		expect( pixelsPerSecond( 4, 32 ) ).toBe( 128 );
		expect( pixelsPerSecond( NaN, 16 ) ).toBe( 64 );
	} );
} );

describe( 'positionShowing', () => {
	const strip = { position: 200, visible: 300, length: 1000 };

	it( 'leaves the strip where the link shows whole', () => {
		expect( positionShowing( { ...strip, start: 210, width: 200 } ) ).toBe(
			200
		);
	} );

	it( 'moves to the start of a link out of view', () => {
		expect( positionShowing( { ...strip, start: 700, width: 100 } ) ).toBe(
			692
		);
		expect( positionShowing( { ...strip, start: 0, width: 100 } ) ).toBe(
			0
		);
	} );
} );

describe( 'marqueeUrl', () => {
	const query = { latest: 5, text: 'title', words: 15, time: 0 };

	it( 'adds the coverage and the settings, in one order', () => {
		expect(
			marqueeUrl(
				'https://example.com/wp-json/rolling-coverage/v1/coverages/',
				7,
				query
			)
		).toBe(
			'https://example.com/wp-json/rolling-coverage/v1/coverages/7/marquee?latest=5&text=title&words=15&time=0'
		);
	} );

	it( 'works without pretty permalinks', () => {
		const url = new URL(
			marqueeUrl(
				'https://example.com/index.php?rest_route=/rolling-coverage/v1/coverages/',
				7,
				query
			)
		);

		expect( url.searchParams.get( 'rest_route' ) ).toBe(
			'/rolling-coverage/v1/coverages/7/marquee'
		);
		expect( url.searchParams.get( 'latest' ) ).toBe( '5' );
	} );
} );

describe( 'isMarqueeReply', () => {
	it( 'takes only what the route sends', () => {
		const reply = {
			html: '',
			version: 'a',
			rendered: 1,
			marker: '',
			status: 'active',
		};

		expect( isMarqueeReply( reply ) ).toBe( true );
		expect( isMarqueeReply( { ...reply, html: undefined } ) ).toBe( false );
		expect( isMarqueeReply( null ) ).toBe( false );
	} );
} );

describe( 'sample entries', () => {
	it( 'cuts text on a whole word', () => {
		expect( firstWords( 'one two three', 2 ) ).toBe( 'one two…' );
		expect( firstWords( 'one two three', 3 ) ).toBe( 'one two three' );
	} );

	it( 'follows the settings', () => {
		const settings = {
			entryText: 'title' as const,
			excerptLength: 5,
			latestCount: 3,
			showTime: false,
		};
		const list = document.createElement( 'ul' );

		list.innerHTML = sampleItems( settings );
		expect( list.children ).toHaveLength( 3 );
		expect( list.querySelectorAll( '[class$=__title]' ) ).toHaveLength( 2 );
		expect( list.querySelectorAll( '[class$=__excerpt]' ) ).toHaveLength(
			1
		);
		expect( list.querySelector( 'time' ) ).toBeNull();

		list.innerHTML = sampleItems( {
			...settings,
			entryText: 'title-excerpt',
			showTime: true,
		} );
		expect( list.querySelectorAll( '[class$=__excerpt]' ) ).toHaveLength(
			3
		);
		expect( list.querySelectorAll( 'time' ) ).toHaveLength( 3 );
	} );
} );
