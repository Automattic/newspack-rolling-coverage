/**
 * How a Coverage Marquee keeps its entries current on an open page: when it
 * asks the server, which replies it takes, and when it goes away.
 */
import { CHECK_EVENT } from '../../src/blocks/shared/check-event';
import { POLL_EVENT } from '../../src/blocks/shared/poll-event';

const RENDERED = 1000;
const mockSetItems = jest.fn();
const mockDestroy = jest.fn();

jest.mock( '../../src/blocks/coverage-marquee/marquee', () => ( {
	createMarquee: () => ( {
		setItems: mockSetItems,
		destroy: mockDestroy,
		hold: () => {},
	} ),
} ) );

const reply = ( changes = {} ) => ( {
	html: '<li>New</li>',
	version: 'new',
	rendered: RENDERED + 1,
	marker: 'm2',
	status: 'active',
	minPollInterval: 0,
	...changes,
} );
const gone = ( changes = {} ) => ( {
	code: 'rolling_coverage_coverage_not_found',
	data: { status: 404, rendered: RENDERED + 1 },
	...changes,
} );

let isHidden = false;
let answer: () => { status: number; body: unknown };
const fetchMock = jest.fn< Promise< unknown >, [ string, RequestInit ] >(
	async () => {
		const { status, body } = answer();
		const response = {
			status,
			ok: status === 200,
			json: async () => body,
			clone: () => response,
		};

		return response;
	}
);

const flush = async ( ms = 0 ) => {
	jest.advanceTimersByTime( ms );

	for ( let i = 0; i < 20; i++ ) {
		await Promise.resolve();
	}
};
const answers = ( body: unknown, status = 200 ) => {
	answer = () => ( { status, body } );
};
const marquee = () =>
	document.querySelector< HTMLElement >(
		'.wp-block-newspack-rolling-coverage-coverage-marquee'
	);
const bar = () =>
	document.querySelector< HTMLElement >(
		'.newspack-rolling-coverage-marquee-bar'
	);
const poll = ( detail = {} ) =>
	document.dispatchEvent(
		new CustomEvent( POLL_EVENT, {
			detail: {
				coverageId: 7,
				status: 'active',
				newestEntry: null,
				marker: 'm1',
				...detail,
			},
		} )
	);
const check = ( outcome: string ) =>
	document.dispatchEvent(
		new CustomEvent( CHECK_EVENT, {
			detail: { coverageId: 7, state: 'waiting', result: { outcome } },
		} )
	);

const BLOCK = `<div class="wp-block-newspack-rolling-coverage-coverage-marquee" data-coverage-id="7" data-status="active" data-marker="m1" data-version="old" data-rendered="${ RENDERED }"></div>`;

/**
 * Starts the marquees of a page as its script does.
 *
 * @param {Object}  page        What the page holds.
 * @param {boolean} page.feed   Whether a feed of the liveblog polls on it.
 * @param {string}  page.blocks The marquees in the bar.
 */
function open( { feed = false, blocks = BLOCK } = {} ) {
	document.body.innerHTML = `
		<div class="newspack-rolling-coverage-marquee-bar">${ blocks }</div>
		${
			feed
				? '<div class="wp-block-newspack-rolling-coverage-rolling-coverage" data-coverage-id="7" data-check-state="waiting"></div>'
				: ''
		}`;
	jest.isolateModules( () => {
		const { MARQUEE_SELECTOR, start } =
			// eslint-disable-next-line @typescript-eslint/no-require-imports
			require( '../../src/blocks/coverage-marquee/updates' );

		document
			.querySelectorAll< HTMLElement >( MARQUEE_SELECTOR )
			.forEach( start );
	} );
}

beforeAll( () => {
	Object.defineProperty( document, 'hidden', { get: () => isHidden } );
	window.fetch = fetchMock as never;
	window.newspackCoverageMarquee = {
		restUrl: 'https://example.com/wp-json/rolling-coverage/v1/coverages/',
	};
} );

beforeEach( () => {
	jest.useFakeTimers();
	jest.clearAllMocks();
	isHidden = false;
	answers( reply() );
} );

afterEach( async () => {
	// Blocks off the page stop at their next check, so none outlives its test.
	document.body.innerHTML = '';
	isHidden = false;
	await flush( 600000 );
	jest.useRealTimers();
} );

describe( 'replies', () => {
	it( 'shows a changed one, and leaves an unchanged one', async () => {
		open();
		await flush();
		expect( mockSetItems ).toHaveBeenCalledWith( '<li>New</li>' );

		await flush( 30000 );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( mockSetItems ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [ 'active', 'archived' ] )(
		'ignores an %s one from before the page',
		async ( status ) => {
			answers( reply( { status, rendered: RENDERED - 1 } ) );
			open();
			await flush();

			expect( mockSetItems ).not.toHaveBeenCalled();
			expect( bar() ).not.toBeNull();

			answers( reply( { html: '<li>Edited</li>' } ) );
			await flush( 30000 );
			expect( mockSetItems ).toHaveBeenCalledWith( '<li>Edited</li>' );
		}
	);

	it( 'ignores one from before the last one it took', async () => {
		answers( reply( { rendered: RENDERED + 5 } ) );
		open();
		await flush();

		answers( reply( { version: 'old', rendered: RENDERED + 2 } ) );
		await flush( 30000 );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( mockSetItems ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'removes the block and its bar once the liveblog ended', async () => {
		answers( reply( { status: 'archived' } ) );
		open();
		await flush();

		expect( mockDestroy ).toHaveBeenCalled();
		expect( bar() ).toBeNull();
		await flush( 60000 );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'hides the bar while there are no entries, and shows it again', async () => {
		answers( reply( { html: '', version: 'none' } ) );
		open();
		await flush();
		expect( marquee()!.hidden ).toBe( true );
		expect( bar()!.hidden ).toBe( true );

		answers( reply( { version: 'back', rendered: RENDERED + 2 } ) );
		await flush( 30000 );
		expect( marquee()!.hidden ).toBe( false );
		expect( bar()!.hidden ).toBe( false );
	} );

	it( 'keeps a bar that shows another marquee', async () => {
		answers( reply( { status: 'archived' } ) );
		open( {
			blocks:
				BLOCK +
				BLOCK.replace(
					'data-coverage-id="7"',
					'data-coverage-id="8"'
				).replace( 'data-status="active"', 'data-status="paused"' ),
		} );
		await flush();

		expect( bar() ).not.toBeNull();
		expect( marquee()!.dataset.coverageId ).toBe( '8' );
	} );
} );

describe( 'failures', () => {
	it( 'goes away with a liveblog that is gone', async () => {
		answers( gone(), 404 );
		open();
		await flush();
		expect( bar() ).toBeNull();
	} );

	it.each( [
		[ 'a missing route', gone( { code: 'rest_no_route' } ), 404 ],
		[ 'an old reply', gone( { data: { rendered: RENDERED - 1 } } ), 404 ],
		[ 'a page that is no JSON', null, 404 ],
		[ 'a server error', null, 500 ],
	] )( 'stays for %s, and asks again', async ( _, body, status ) => {
		answers( body, status );
		open();
		await flush();
		expect( bar() ).not.toBeNull();

		answers( reply() );
		await flush( 60000 );
		expect( mockSetItems ).toHaveBeenCalledWith( '<li>New</li>' );
	} );

	it( 'backs off beside a feed too, then catches up', async () => {
		answers( null, 500 );
		open( { feed: true } );
		await flush();
		expect( fetchMock ).not.toHaveBeenCalled();

		poll( { marker: 'm2' } );
		await flush();
		poll( { marker: 'm2' } );
		await flush();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );

		answers( reply() );
		await flush( 60000 );
		expect( mockSetItems ).toHaveBeenCalledWith( '<li>New</li>' );
	} );

	it( 'remembers that the site refuses requests without credentials', async () => {
		answers( null, 401 );
		open();
		await flush();
		await flush( 60000 );

		expect(
			fetchMock.mock.calls.map( ( [ , init ] ) => init.credentials )
		).toEqual( [ 'omit', 'same-origin', 'same-origin' ] );
	} );
} );

describe( 'a feed on the page', () => {
	it( 'saves the marquee its timed requests', async () => {
		open( { feed: true } );
		await flush();
		await flush( 300000 );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'makes it ask only when the coverage changed', async () => {
		open( { feed: true } );
		await flush();
		poll();
		poll( { coverageId: 8, marker: 'm2' } );
		await flush();
		expect( fetchMock ).not.toHaveBeenCalled();

		poll( { marker: 'm2' } );
		await flush();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );

		poll( { marker: 'm2' } );
		await flush();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'makes it check whether the liveblog ended', async () => {
		answers( reply( { status: 'archived' } ) );
		open( { feed: true } );
		await flush();
		poll( { status: 'archived' } );
		await flush();
		expect( bar() ).toBeNull();
	} );

	it( 'leaves the asking to the marquee while its polls fail', async () => {
		answers( gone(), 404 );
		open( { feed: true } );
		await flush();
		check( 'failed' );
		await flush( 30000 );
		expect( bar() ).toBeNull();
	} );
} );

describe( 'the page', () => {
	it( 'holds requests while its tab is hidden', async () => {
		isHidden = true;
		open();
		await flush( 120000 );
		expect( fetchMock ).not.toHaveBeenCalled();

		isHidden = false;
		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await flush();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'stops them once the block is off it', async () => {
		open();
		await flush();
		document.body.innerHTML = '';
		await flush( 120000 );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( mockDestroy ).toHaveBeenCalled();
	} );
} );
