/**
 * Hides the space of a Google Ad Manager slot that shows no ad, for the slots
 * the feed adds after the page has loaded. Newspack Ads does this for the
 * slots it defines, and ignores these.
 */

type RenderEvent = {
	slot: { getSlotElementId: () => string };
	isEmpty: boolean;
	size: number[] | string | null;
};

/** The watched slots' container IDs, and whether each one takes fluid ads. */
const watched = new Map< string, boolean >();
let isListening = false;

/**
 * Shows or hides an ad's wrapper, which holds its padding and any reserved
 * height.
 *
 * @param {HTMLElement} container The slot's container element.
 * @param {boolean}     isShown   Whether to show it.
 * @return {void}
 */
function toggleWrapper( container: HTMLElement, isShown: boolean ): void {
	const wrapper = container.closest< HTMLElement >( '.newspack_global_ad' );

	if ( isShown ) {
		wrapper?.style.removeProperty( 'display' );
	} else {
		wrapper?.style.setProperty( 'display', 'none' );
	}
}

/**
 * Hides a watched slot that came back empty, and shows it again if a later
 * refresh fills it. Google gives a fluid ad's iframe a width of 0, so it's set
 * to its container's.
 *
 * @param {RenderEvent} event The slot's render event.
 * @return {void}
 */
function onRenderEnded( event: RenderEvent ): void {
	const id = event.slot.getSlotElementId();
	const container = watched.has( id ) ? document.getElementById( id ) : null;

	if ( ! container ) {
		return;
	}

	toggleWrapper( container, ! event.isEmpty );

	const isFluidAd = ! event.size || Number( event.size[ 0 ] ) === 0;

	if ( ! event.isEmpty && watched.get( id ) && isFluidAd ) {
		container
			.querySelector( 'iframe' )
			?.style.setProperty( 'width', '100%' );
	}
}

/**
 * Keeps a slot from leaving a blank gap. Call it before the slot is
 * displayed, from Google's command queue.
 *
 * A slot with no size that fits the viewport is hidden at once: Google never
 * requests an ad for it, so it gets no render event.
 *
 * @param {string}                     containerId The slot's container element ID.
 * @param {boolean}                    isFluid     Whether the slot takes fluid ads.
 * @param {Record<string, number[][]>} sizeMap     The slot's sizes, keyed by the viewport width they start at.
 * @return {void}
 */
export function hideWhenEmpty(
	containerId: string,
	isFluid: boolean,
	sizeMap: Record< string, number[][] >
): void {
	watched.set( containerId, isFluid );

	if ( ! isListening ) {
		isListening = true;
		window.googletag
			.pubads()
			.addEventListener( 'slotRenderEnded', onRenderEnded );
	}

	const container = document.getElementById( containerId );
	const hasSize =
		isFluid ||
		Object.keys( sizeMap ).some(
			( width ) => parseInt( width, 10 ) <= window.innerWidth
		);

	if ( container && ! hasSize ) {
		toggleWrapper( container, false );
	}
}
