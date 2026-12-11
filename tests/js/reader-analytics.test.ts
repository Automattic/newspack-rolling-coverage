/**
 * The feed sends reader events only when the page it runs on was printed
 * with the site's opt-in. A page cached before the opt-in existed carries
 * only the old flag, which turned tracking on for every reader, and must
 * send nothing.
 */
import {
	EVENTS,
	trackEvent,
} from '../../src/blocks/rolling-coverage/analytics';

type AnalyticsWindow = {
	newspackRollingCoverageFrontend?: Record< string, string >;
	dataLayer?: unknown[];
	gtag?: jest.Mock;
};

const win = window as unknown as AnalyticsWindow;

function printPage( config: Record< string, string > ) {
	win.newspackRollingCoverageFrontend = config;
	win.dataLayer = [];
	win.gtag = jest.fn();
}

afterEach( () => {
	delete win.newspackRollingCoverageFrontend;
	delete win.dataLayer;
	delete win.gtag;
} );

describe( 'reader analytics', () => {
	it( 'sends events from a page printed with the opt-in', () => {
		printPage( { readerAnalyticsEnabled: '1', siteKitGa4Enabled: '1' } );

		trackEvent( EVENTS.ENTRY_SEEN, { entry_id: 1 } );

		expect( win.dataLayer ).toHaveLength( 1 );
		expect( win.gtag ).toHaveBeenCalledWith( 'event', EVENTS.ENTRY_SEEN, {
			entry_id: 1,
		} );
	} );

	it( 'sends nothing from a page cached before the opt-in existed', () => {
		printPage( { readerTrackingEnabled: '1', siteKitGa4Enabled: '1' } );

		trackEvent( EVENTS.ENTRY_SEEN, { entry_id: 1 } );

		expect( win.dataLayer ).toHaveLength( 0 );
		expect( win.gtag ).not.toHaveBeenCalled();
	} );
} );
