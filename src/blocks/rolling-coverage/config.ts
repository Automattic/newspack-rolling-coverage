/**
 * Internal dependencies
 */
import type { FrontendConfig, BlockConfig } from './types';

// Augment Window with globals injected by wp_localize_script and external scripts.
declare global {
	interface Window {
		newspackRollingCoverageBlock?: BlockConfig;
		newspackRollingCoverageFrontend?: FrontendConfig;
		dataLayer?: Record< string, unknown >[];
		gtag?: ( ...args: unknown[] ) => void;
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		googletag?: any;
	}
}

const config = window.newspackRollingCoverageBlock;

if ( ! config ) {
	throw new Error(
		'Rolling Coverage block config not found. Ensure PHP localization is properly enqueued.'
	);
}

const {
	coveragesRestBase: COVERAGES_REST_BASE,
	statusMetaKey: STATUS_META_KEY,
	canonicalUrlMetaKey: CANONICAL_URL_META_KEY,
	onesignalConfigured: ONESIGNAL_CONFIGURED,
	statusLabels: STATUS_LABELS,
	adsDisabledMetaKey: ADS_DISABLED_META_KEY,
	entriesPreviewRestBase: ENTRIES_PREVIEW_REST_BASE,
	aiEndpoint: AI_ENDPOINT,
	aiAvailable: AI_AVAILABLE,
	aiSettingsUrl: AI_SETTINGS_URL,
	newspackAdsAvailable: NEWSPACK_ADS_AVAILABLE,
	newspackAdsPlacementIsReady: NEWSPACK_ADS_PLACEMENT_READY,
	newspackAdsPlacementsUrl: NEWSPACK_ADS_PLACEMENTS_URL,
	layoutIds: LAYOUT_IDS,
	layoutsRestBase: LAYOUTS_REST_BASE,
	adminUrl: ADMIN_URL,
	isBlockTheme: IS_BLOCK_THEME,
	canEditThemeOptions: CAN_EDIT_THEME_OPTIONS,
	canManageCoverages: CAN_MANAGE_COVERAGES,
	layoutCategoryId: LAYOUT_CATEGORY_ID,
	entryPostType: ENTRY_POST_TYPE,
	entryPlural: ENTRY_PLURAL,
	sampleAvatarUrls: SAMPLE_AVATAR_URLS,
	sampleImageUrls: SAMPLE_IMAGE_URLS,
} = config;

// wp_localize_script() sends numbers as strings.
const MIN_POLL_INTERVAL = Number( config.minPollInterval ) || 0;

export {
	COVERAGES_REST_BASE,
	STATUS_META_KEY,
	ADS_DISABLED_META_KEY,
	ENTRIES_PREVIEW_REST_BASE,
	AI_ENDPOINT,
	AI_AVAILABLE,
	AI_SETTINGS_URL,
	NEWSPACK_ADS_AVAILABLE,
	NEWSPACK_ADS_PLACEMENT_READY,
	NEWSPACK_ADS_PLACEMENTS_URL,
	CANONICAL_URL_META_KEY,
	ONESIGNAL_CONFIGURED,
	MIN_POLL_INTERVAL,
	STATUS_LABELS,
	LAYOUT_IDS,
	LAYOUTS_REST_BASE,
	ADMIN_URL,
	IS_BLOCK_THEME,
	CAN_EDIT_THEME_OPTIONS,
	CAN_MANAGE_COVERAGES,
	LAYOUT_CATEGORY_ID,
	ENTRY_POST_TYPE,
	ENTRY_PLURAL,
	SAMPLE_AVATAR_URLS,
	SAMPLE_IMAGE_URLS,
};
