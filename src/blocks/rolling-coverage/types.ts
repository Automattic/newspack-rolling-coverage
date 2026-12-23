/**
 * TypeScript types for the Rolling Coverage block.
 */

/**
 * Internal dependencies
 */
import type { EVENTS } from './analytics';
import type { BuiltInLayoutSlug } from './layouts';
import type { Score } from '../shared/score';
import type { SiteTimezone } from '../shared/earlier-day-dates';

/**
 * A coverage term, as shown in the editor's coverage combobox.
 */
interface CoverageOption {
	value: string;
	label: string;
	status: string;
	canonicalUrl: string;
	pageUrl: string;
	adsDisabled: boolean;
}

/**
 * Attributes saved on the Rolling Coverage block.
 */
interface RollingCoverageAttributes {
	coverageId: number;
	pollInterval: number;
	entriesPerPage: number;
	olderEntries: 'scroll' | 'button' | 'none';
	enableAds: boolean;
	adsInterval: number;
	archivedNoticeShow: boolean;
	archivedNotice: string;
	archivedNoticeShowLink: boolean;
	archivedNoticeLinkUrl: string;
	archivedNoticeLinkLabel: string;
	layoutId: number;
	latestOnly: boolean;
	latestCount: number;
	allUpdatesLink: boolean;
	allUpdatesLinkText: string;
	hideWhenEnded: boolean;
	showAuthor: boolean;
	showAvatar: boolean;
	align?: string;
	[ key: string ]: unknown;
}

/**
 * Props for the Rolling Coverage block's Edit component.
 */
interface EditProps {
	clientId: string;
	isSelected: boolean;
	attributes: RollingCoverageAttributes;
	setAttributes: ( attrs: Partial< RollingCoverageAttributes > ) => void;
}

/**
 * Config localised by wp_localize_script in Rolling_Coverage_Block::register_block().
 */
interface BlockConfig {
	coveragesRestBase: string;
	statusMetaKey: string;
	canonicalUrlMetaKey: string;
	onesignalConfigured: boolean;
	minPollInterval: number;
	statusLabels: Record< string, string >;
	adsDisabledMetaKey: string;
	entriesPreviewRestBase: string;
	aiEndpoint: string;
	aiAvailable: boolean;
	aiSettingsUrl: string;
	newspackAdsAvailable: boolean;
	newspackAdsPlacementIsReady: boolean;
	newspackAdsPlacementsUrl: string;
	layoutIds: Record< BuiltInLayoutSlug, number >;
	layoutsRestBase: string;
	adminUrl: string;
	isBlockTheme: boolean;
	newspackAuthorBlocks?: boolean;
	canEditThemeOptions: boolean;
	canManageCoverages: boolean;
	layoutCategoryId: number;
	entryPostType: string;
	entryPlural: string;
	sampleAvatarUrls?: Record< string, string >;
	sampleImageUrls?: { entry: string; breakout: string };
	breakoutLabel?: string;
}

/**
 * Frontend config localised by wp_localize_script in
 * Rolling_Coverage_Block::localize_frontend_config().
 */
interface FrontendConfig {
	readerAnalyticsEnabled: string;
	siteKitGa4Enabled: string;
	canEditPosts: string;
	timezone?: SiteTimezone;
}

/**
 * Arbitrary event parameters attached to a tracked event.
 */
type EventParams = Record< string, unknown >;

/**
 * Analytics event names emitted by the rolling coverage frontend, derived
 * from the EVENTS object in analytics.ts.
 */
type EventName = ( typeof EVENTS )[ keyof typeof EVENTS ];

/**
 * What the editor's Full Story Entry preview shows for an entry's published
 * breakout post, as plain text, from the entries preview route (see
 * Rolling_Coverage_Block::breakout_preview()). `imageId` is 0 for a post
 * without a featured image.
 */
interface BreakoutPreview {
	title: string;
	summary: string;
	url: string;
	label: string;
	imageId: number;
}

/**
 * Block context for a single real entry, used by the editor's per-entry
 * template preview (see edit.tsx). `breakout` describes its published
 * breakout post, null without one.
 */
interface EntryContext {
	postId: number;
	postType: string;
	queryId: number;
	pinned?: boolean;
	hasBreakout?: boolean;
	hasTitle?: boolean;
	isBotAuthored?: boolean;
	hasAlternativeByline?: boolean;
	fallbackTitle?: string;
	authorId?: number;
	authorInfo?: object[];
	breakout?: BreakoutPreview | null;
	summary?: boolean;
}

/**
 * A single entry in a poll response. A removal names an entry taken down
 * since the cursor and carries no markup.
 */
interface PollEntry {
	id: number;
	html: string;
	type: 'insert' | 'update' | 'remove';
	adHtml: string | null;
	adSlot: AdSlot | null;
}

/**
 * The coverage's Summary in a poll reply, for the summary card: its ID, last
 * edit, the "Updated" line as the server writes it, and the rendered card.
 */
interface PollSummary {
	id: number;
	modified: string;
	updated: string;
	html: string;
}

/**
 * REST response containing newly-published, edited or removed entries.
 * A feed whose layout shows the summary card also gets the coverage's
 * Summary as `summary`, null while it has none.
 * With `replace`, sent only to a capped feed, the entries are the removals,
 * then the feed's newest entries, whole and in order. With `staleTemplate`,
 * the server no longer stores the page's template, so it sends no entries
 * and the page reloads.
 */
interface PollResponse {
	entries: PollEntry[];
	cursor: string;
	overflow: boolean;
	polledCount: number;
	replace?: boolean;
	staleTemplate?: boolean;
	minPollInterval: number;
	status?: string;
	newestEntry?: string | null;
	score?: Score | null;
	latestBreakoutUrl?: string | null;
	summary?: PollSummary | null;
}

/**
 * A change in a shared poll reply. Entries carry when they were first
 * published, for the page to tell new entries from edits; removals carry
 * when they were taken down.
 */
interface SharedPollChange {
	id: number;
	type: 'entry' | 'remove';
	modified: string;
	published?: string;
	unpublished?: string;
	html?: string;
	adHtml?: string | null;
	adSlot?: AdSlot | null;
}

/**
 * Reply to a shared poll: the coverage's current cursor and every change
 * since `since`, newest first. With `sharedPolling: false` the site has
 * turned shared polling off, and the page polls its cursor until a later
 * shared request gets a shared reply.
 */
interface SharedPollResponse {
	since: string;
	cursor: string;
	changes: SharedPollChange[];
	overflow: boolean;
	adsInterval?: number;
	staleTemplate?: boolean;
	sharedPolling?: boolean;
	minPollInterval: number;
	status?: string;
	newestEntry?: string | null;
	score?: Score | null;
	latestBreakoutUrl?: string | null;
	summary?: PollSummary | null;
}

/**
 * A single GPT ad slot: container ID, ad unit path, sizes, targeting, and
 * the bounds/fixed-height data needed to size it against its real container.
 */
interface AdSlot {
	containerId: string;
	path: string;
	sizes: number[][];
	fluid: boolean;
	targeting: Record< string, string | string[] >;
	sizeMap: Record< string, number[][] >;
	boundsSelectors: string[];
	boundsBleed: number;
	fixedHeight: {
		active: boolean;
		useMaxHeight: boolean;
		maxHeight: number;
	};
}

/**
 * REST response containing a page of older entries.
 */
interface PageResponse {
	html: string;
	before: string | null;
	hasMore: boolean;
	count: number;
	adSlots: AdSlot[];
	staleTemplate?: boolean;
}

/**
 * A new entry paired with the ad slot that follows it, if any, and the
 * already-parsed element for that ad's wrapper markup. `isNew` is true for an
 * entry published since the page loaded, which shows marked as new, and false
 * for one published again or restored.
 */
type PendingEntry = {
	el: HTMLElement;
	adSlot: AdSlot | null;
	adEl: HTMLElement | null;
	isNew: boolean;
};

/**
 * Shape of a single InnerBlocks template tuple: [ blockName, attributes,
 * innerBlocksTemplate ].
 */
type TemplateItem = [ string, Record< string, unknown >?, TemplateItem[]? ];

/**
 * A per-entry template's block instances, as read from the block-editor
 * store.
 */
type TemplateBlocks = { name: string; [ key: string ]: unknown }[];

export type {
	CoverageOption,
	RollingCoverageAttributes,
	EditProps,
	BlockConfig,
	FrontendConfig,
	EventParams,
	EventName,
	BreakoutPreview,
	EntryContext,
	PollEntry,
	PollResponse,
	PollSummary,
	SharedPollChange,
	SharedPollResponse,
	AdSlot,
	PageResponse,
	PendingEntry,
	TemplateItem,
	TemplateBlocks,
};
