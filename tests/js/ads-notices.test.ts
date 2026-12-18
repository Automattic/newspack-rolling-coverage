/**
 * Tests for when the Ads panel says the post itself has ads turned off.
 */

import './editor-config';
import { isPostWithoutAds } from '../../src/blocks/rolling-coverage/ads-notices';

test( 'a post with no Newspack Ads settings can show ads', () => {
	expect( isPostWithoutAds( undefined ) ).toBe( false );
	expect(
		isPostWithoutAds( {
			newspack_ads_suppress_ads: false,
			newspack_ads_suppress_ads_placements: [],
		} )
	).toBe( false );
} );

test( 'a post with all ads turned off shows none', () => {
	expect( isPostWithoutAds( { newspack_ads_suppress_ads: true } ) ).toBe(
		true
	);
} );

test( 'only the Rolling Coverage placement counts among the ones turned off', () => {
	expect(
		isPostWithoutAds( {
			newspack_ads_suppress_ads_placements: [ 'sticky' ],
		} )
	).toBe( false );
	expect(
		isPostWithoutAds( {
			newspack_ads_suppress_ads_placements: [
				'sticky',
				'rolling_coverage_entry',
			],
		} )
	).toBe( true );
} );
