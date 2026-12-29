/**
 * What a feed tells the page's other blocks after a poll. The Coverage
 * Marquee block asks for its entries only when the marker changes.
 */
import { POLL_EVENT } from '../../src/blocks/shared/poll-event';

it( 'carries the change marker of the reply', async () => {
	const url =
		window.location.origin +
		'/wp-json/rolling-coverage/v1/coverages/7/entries';

	window.matchMedia = ( () => ( {
		matches: false,
		addEventListener: () => {},
	} ) ) as never;
	document.elementsFromPoint = () => [];
	window.IntersectionObserver = class {
		observe() {}
		unobserve() {}
		disconnect() {}
	} as never;
	window.fetch = ( async () => {
		const response = {
			ok: true,
			status: 200,
			url,
			headers: { get: () => 'application/json' },
			json: async () => ( {
				since: '',
				cursor: '5:2026-12-29 10:00:00@after',
				changes: [],
				overflow: false,
				status: 'active',
				newestEntry: null,
				score: null,
				minPollInterval: 0,
			} ),
			clone: () => response,
		};

		return response;
	} ) as never;
	document.body.innerHTML = `
		<div class="wp-block-newspack-rolling-coverage-rolling-coverage" data-coverage-id="7" data-status="active" data-poll="shared" data-cursor="5:2026-12-29 09:00:00@before" data-template-key="key" data-has-more="0" data-rest-url="${ url }">
			<div class="newspack-rolling-coverage-entries"></div>
		</div>`;

	const detail = new Promise( ( resolve ) =>
		document.addEventListener(
			POLL_EVENT,
			( event ) => resolve( ( event as CustomEvent ).detail ),
			{ once: true }
		)
	);

	// eslint-disable-next-line @typescript-eslint/no-require-imports
	require( '../../src/blocks/rolling-coverage/view' );

	const shown = await detail;

	// Stops the feed, which would go on after the test.
	document.body.innerHTML = '';
	await new Promise( ( resolve ) => setTimeout( resolve, 50 ) );

	expect( shown ).toMatchObject( { coverageId: 7, marker: 'after' } );
} );
