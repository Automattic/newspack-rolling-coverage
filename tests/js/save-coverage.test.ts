/**
 * Saving a liveblog from All Liveblogs sends only the settings that changed,
 * so a main page saved in another request while the list was open (when a
 * page is published) isn't replaced by the value the list loaded with.
 */
import apiFetch from '@wordpress/api-fetch';

import { saveCoverage } from '../../src/admin/utils/coverage-api';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve( {} ) ),
} ) );

const mockApiFetch = apiFetch as unknown as jest.Mock;

const loaded = {
	name: 'Storm',
	description: '',
	status: 'active',
	canonicalUrl: '',
	adsDisabled: false,
};

const sentMeta = () => mockApiFetch.mock.calls[ 0 ][ 0 ].data.meta;

beforeEach( () => mockApiFetch.mockClear() );

test( 'an edit leaves out the main page when it was not changed', async () => {
	await saveCoverage(
		'/coverages',
		'status',
		'url',
		'ads',
		{ ...loaded, status: 'paused' },
		7,
		loaded
	);

	expect( sentMeta() ).toEqual( { status: 'paused' } );
} );

test( 'an edit sends a main page that was changed, even to empty', async () => {
	const withPage = { ...loaded, canonicalUrl: 'https://example.test/live/' };

	await saveCoverage(
		'/coverages',
		'status',
		'url',
		'ads',
		{ ...withPage, canonicalUrl: '' },
		7,
		withPage
	);

	expect( sentMeta() ).toEqual( { url: '' } );
} );

test( 'a new liveblog sends every setting', async () => {
	await saveCoverage( '/coverages', 'status', 'url', 'ads', loaded );

	expect( sentMeta() ).toEqual( { status: 'active', url: '', ads: false } );
} );
