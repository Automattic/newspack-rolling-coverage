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

// A marquee can arrive after the page loads, such as in a feed nested in an
// entry that polling adds.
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
