/**
 * An ad slot the feed adds after the page has loaded takes no space while it
 * shows no ad, whether Google answers with nothing or no size fits.
 */
import { hideWhenEmpty } from '../../src/blocks/rolling-coverage/ad-slots';

type Listener = ( event: unknown ) => void;

const listeners: Listener[] = [];

/**
 * Adds an ad the way the server prints one, and returns its wrapper.
 *
 * @param {string} id The slot's container ID.
 * @return {HTMLElement} The wrapper.
 */
function addAd( id: string ): HTMLElement {
	const wrapper = document.createElement( 'div' );

	wrapper.className = 'newspack_global_ad rolling_coverage_entry';
	wrapper.innerHTML = `<div id="${ id }"><iframe title="Ad"></iframe></div>`;
	document.body.append( wrapper );

	return wrapper;
}

/**
 * Sends Google's render event for a slot.
 *
 * @param {string}                   id   The slot's container ID.
 * @param {number[] | string | null} size The ad's size, or null for an empty slot.
 * @return {void}
 */
function rendered( id: string, size: number[] | string | null ): void {
	listeners.forEach( ( listener ) =>
		listener( {
			slot: { getSlotElementId: () => id },
			isEmpty: ! size,
			size,
		} )
	);
}

beforeAll( () => {
	window.googletag = {
		pubads: () => ( {
			addEventListener: ( _name: string, listener: Listener ) =>
				listeners.push( listener ),
		} ),
	};
} );

const sizeMap = { 300: [ [ 300, 250 ] ] };

test( 'an empty slot is hidden, and shown again once a refresh fills it', () => {
	const wrapper = addAd( 'slot-empty' );

	hideWhenEmpty( 'slot-empty', false, sizeMap );
	expect( wrapper.style.display ).toBe( '' );

	rendered( 'slot-empty', null );
	expect( wrapper.style.display ).toBe( 'none' );

	rendered( 'slot-empty', [ 300, 250 ] );
	expect( wrapper.style.display ).toBe( '' );
} );

test( 'a slot with no size that fits is hidden without waiting', () => {
	const wrapper = addAd( 'slot-wide' );

	hideWhenEmpty( 'slot-wide', false, { 99999: [ [ 99999, 250 ] ] } );
	expect( wrapper.style.display ).toBe( 'none' );
} );

test( 'the widest size entry that fits decides, as for Google', () => {
	const wrapper = addAd( 'slot-off-on-desktop' );

	hideWhenEmpty( 'slot-off-on-desktop', false, { ...sizeMap, 1000: [] } );
	expect( wrapper.style.display ).toBe( 'none' );
} );

test.each( [
	[ 'zeros', [ 0, 0 ] ],
	[ 'a name', 'fluid' ],
] )( 'a fluid ad sized as %s fills its container', ( name, size ) => {
	const id = `slot-fluid-${ name }`;
	const wrapper = addAd( id );

	hideWhenEmpty( id, true, {} );
	expect( wrapper.style.display ).toBe( '' );

	rendered( id, size );
	expect( wrapper.querySelector( 'iframe' )?.style.width ).toBe( '100%' );
} );

test( 'an ad with a set size keeps its width', () => {
	const wrapper = addAd( 'slot-fixed' );

	hideWhenEmpty( 'slot-fixed', true, sizeMap );
	rendered( 'slot-fixed', [ 300, 250 ] );
	expect( wrapper.querySelector( 'iframe' )?.style.width ).toBe( '' );
} );

test( "slots the feed didn't add are left to Newspack Ads", () => {
	const wrapper = addAd( 'slot-other' );

	rendered( 'slot-other', null );
	expect( wrapper.style.display ).toBe( '' );
	expect( listeners ).toHaveLength( 1 );
} );
