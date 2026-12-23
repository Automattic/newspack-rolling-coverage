/**
 * The Ads panel's notices: each setting elsewhere that keeps ads out of this
 * feed, and where to change it.
 */

/**
 * WordPress dependencies
 */
import { ExternalLink, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import {
	ADMIN_URL,
	CAN_MANAGE_COVERAGES,
	NEWSPACK_ADS_PLACEMENTS_URL,
	NEWSPACK_ADS_PLACEMENT_READY,
} from './config';

const PLACEMENT_KEY = 'rolling_coverage_entry';

/**
 * Whether Newspack Ads keeps ads, or this placement, off a post.
 *
 * @param meta The edited post's meta, if it has any.
 */
export function isPostWithoutAds( meta?: Record< string, unknown > ): boolean {
	const placements = meta?.newspack_ads_suppress_ads_placements;

	return (
		Boolean( meta?.newspack_ads_suppress_ads ) ||
		( Array.isArray( placements ) && placements.includes( PLACEMENT_KEY ) )
	);
}

function Warning( { children }: { children: ReactNode } ) {
	return (
		<Notice status="warning" isDismissible={ false }>
			{ children }
		</Notice>
	);
}

export function AdsNotices( {
	coverageId,
	isCoverageWithoutAds,
	isWithoutAds,
}: {
	coverageId: number;
	isCoverageWithoutAds: boolean;
	isWithoutAds: boolean;
} ) {
	return (
		<>
			{ ! NEWSPACK_ADS_PLACEMENT_READY && (
				<Warning>
					{ NEWSPACK_ADS_PLACEMENTS_URL ? (
						<>
							{ __(
								'To show ads, enable the Rolling Coverage: Entry placement in Newspack Ads and choose an ad unit. Then reload this page.',
								'newspack-rolling-coverage'
							) }{ ' ' }
							<ExternalLink href={ NEWSPACK_ADS_PLACEMENTS_URL }>
								{ __(
									'Open placements',
									'newspack-rolling-coverage'
								) }
							</ExternalLink>
						</>
					) : (
						__(
							'Ads show once an administrator enables the Rolling Coverage: Entry placement in Newspack Ads and chooses an ad unit.',
							'newspack-rolling-coverage'
						)
					) }
				</Warning>
			) }
			{ isCoverageWithoutAds && (
				<Warning>
					{ CAN_MANAGE_COVERAGES ? (
						<>
							{ __(
								'Ads are disabled for this liveblog everywhere it appears. To show ads, configure the liveblog and set Advertising to Enabled.',
								'newspack-rolling-coverage'
							) }{ ' ' }
							<ExternalLink
								href={ `${ ADMIN_URL }admin.php?page=rolling-coverage#/coverages?edit=${ coverageId }` }
							>
								{ __(
									'Configure liveblog',
									'newspack-rolling-coverage'
								) }
							</ExternalLink>
						</>
					) : (
						__(
							'Ads are disabled for this liveblog everywhere it appears. An editor or administrator can change this by configuring the liveblog.',
							'newspack-rolling-coverage'
						)
					) }
				</Warning>
			) }
			{ isWithoutAds && (
				<Warning>
					{ __(
						'Ads are turned off for this post or page. To show ads, change its Newspack Ads Settings.',
						'newspack-rolling-coverage'
					) }
				</Warning>
			) }
		</>
	);
}
