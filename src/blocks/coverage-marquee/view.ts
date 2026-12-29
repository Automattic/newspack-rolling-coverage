/**
 * Internal dependencies
 */
import { MARQUEE_SELECTOR, start } from './updates';
import './style.scss';

const started = new WeakSet< HTMLElement >();

/**
 * Starts the marquees on the page that aren't running yet.
 */
function startAll(): void {
	document
		.querySelectorAll< HTMLElement >( MARQUEE_SELECTOR )
		.forEach( ( root ) => {
			if ( ! started.has( root ) ) {
				started.add( root );
				start( root );
			}
		} );
}

startAll();

// A marquee in a feed's layout comes back with the feed when the reader jumps
// from a shared entry to the live feed.
new MutationObserver( ( records ) => {
	if (
		records.some( ( { addedNodes } ) =>
			Array.from( addedNodes ).some(
				( node ) =>
					node instanceof Element &&
					( node.matches( MARQUEE_SELECTOR ) ||
						node.querySelector( MARQUEE_SELECTOR ) )
			)
		)
	) {
		startAll();
	}
} ).observe( document.body, { childList: true, subtree: true } );
