/**
 * External dependencies
 */
import type {
	JSX,
	MutableRefObject,
	Dispatch,
	SetStateAction,
	ReactNode,
} from 'react';

/**
 * WordPress dependencies
 */
import type { View, ViewTable, Field, Action } from '@wordpress/dataviews';

interface AdminConfig {
	page: string;
	adminTitleSuffix: string;
	availableAdapters?: Record< string, string >;
	restBase: {
		entries: string;
		slack: string;
	};
	restBaseUrls: {
		coverages: string;
		slack: string;
		breakout: string;
		entriesView: string;
		restNamespace: string;
		aiSettings: string;
		statusLabels: string;
		latestLabel: string;
		readerAnalytics: string;
		breakoutLabel: string;
		entryName: string;
		posts: string;
	};
	nonce: string;
	capabilities: {
		canEditPosts: boolean;
		canEditEntries: boolean;
		canChangeAuthors: boolean;
		canAssignCategories: boolean;
		canCreateCategories: boolean;
		canAssignTags: boolean;
		canCreateTags: boolean;
		canManageTerms: boolean;
		canManageOptions: boolean;
		canManageSettings: boolean;
	};
	supportsHandoff: boolean;
	/** True from WordPress 7.2, whose post editor summary shows its rows as DataForm panel fields. */
	usesSummaryFields: boolean;
	/** True when Co-Authors Plus is active and on for entries, so it sets their authors. */
	hasCoauthorsPlus: boolean;
	adminUrls: {
		coverages: string;
		settings: string;
		slackConnection: string;
		editEntry: string;
		editUser: string;
		editTerm: string;
		connectorApprovals: string;
		aiSettings: string;
		aiPlugin: string;
	};
	postType: string;
	taxonomy: string;
	taxMeta: {
		statusKey: string;
		lastModifiedKey: string;
		canonicalUrlKey: string;
		adsDisabledKey: string;
	};
	aiSettings: AiSettings | null;
	aiDefaultSettings: AiSettings;
	aiAvailable: boolean;
	/** True when AI is unavailable only because the plugin isn't approved for a connector. */
	aiNeedsApproval: boolean;
	aiPluginActive: boolean;
	aiMaxPromptLength: number;
	statusLabels: StatusLabels;
	statusLabelDefaults: StatusLabels;
	statusLabelMaxLength: number;
	latestLabelDefault: string;
	latestLabelMaxLength: number;
	breakoutLabelDefault: string;
	breakoutLabelMaxLength: number;
	entryNameDefaults: EntryName;
	entryNameMaxLength: number;
	slack: {
		isConfigured: boolean;
	};
	pushNotifications: {
		isConfigured: boolean;
	};
	blockEditorSettings: Record< string, unknown >;
}

interface Context {
	selectedCoverage: Coverage | null;
	refreshKey: number;
}

type ContextExports = [
	context: Context,
	setContext: React.Dispatch< React.SetStateAction< Context > >,
	refresh: () => void,
	setHeader: ( header: HeaderState ) => void,
];

interface HeaderState {
	actions?: ReactNode;
	count?: number;
	isEmpty?: boolean;
	subTitle?: ReactNode;
	tabbedNavigation?: ReactNode;
}

type TabHeader = Pick< HeaderState, 'count' | 'isEmpty' >;

/**
 * A published place that shows a coverage, from the coverage's
 * `placements` REST field.
 */
interface Placement {
	id: string;
	title: string;
	type: string;
	blocks: string[];
	viewUrl: string;
	editUrl: string;
	isMain: boolean;
	breakout: boolean;
}

interface Coverage {
	id: number;
	name: string;
	slug: string;
	taxonomy: string;
	description: string;
	count: number;
	pageUrl?: string;
	placements?: Placement[];
	meta: {
		rolling_coverage_status?: 'active' | 'paused' | 'archived' | 'trash';
		rolling_coverage_canonical_url?: string;
		rolling_coverage_ads_disabled?: boolean;
		created_at?: string;
		modified_at?: string;
		rolling_coverage_last_modified?: string;
		rolling_coverage_slack_channel_id?: string;
		rolling_coverage_slack_channel_name?: string;
		[ key: string ]: unknown;
	};
}

type PostStatus =
	| 'publish'
	| 'draft'
	| 'pending'
	| 'future'
	| 'private'
	| 'trash'
	| 'archived';

/** Someone the entries list's Author filter offers: credited for an entry of the coverage. */
interface CoverageAuthor {
	slug: string;
	name: string;
}

/**
 * Someone credited for an entry: a user, or a Co-Authors Plus guest
 * author, whose ID is its profile's and can match a user's.
 */
interface EntryAuthor {
	id: number;
	/** The nicename, which the Author filter matches on. */
	slug: string;
	name: string;
	avatar_urls?: Record< string, string >;
}

interface Entry {
	id: number;
	date: string;
	date_gmt: string;
	modified: string;
	modified_gmt: string;
	slug: string;
	status: PostStatus;
	type: string;
	link: string;
	title: {
		rendered: string;
		raw?: string;
	};
	/** First words of the content when the entry has no title. */
	summary?: string;
	content: {
		rendered: string;
		raw?: string;
	};
	author: number;
	meta: Record< string, unknown >;
	pinned?: boolean;
	/** Whether the entry is its coverage's Summary, shown above the feed rather than in it. */
	isSummary?: boolean;
	coverageStatus?: 'active' | 'paused' | 'archived' | 'trash' | '';
	archivedAt?: number;
	/** Whether the current user may edit this entry (core `edit_post` meta cap). */
	canEdit?: boolean;
	/** Whether the current user may publish this entry (core `publish_post` meta cap). */
	canPublish?: boolean;
	/** Whether the current user authored this entry. */
	isOwn?: boolean;
	rolling_coverage_breakout_post_id?: number;
	rolling_coverage_breakout_status?: PostStatus | null;
	_embedded?: {
		/** The entry's WordPress author (`post_author`). */
		author?: EntryAuthor[];
		/** Everyone credited, in byline order: the co-authors with Co-Authors Plus, otherwise the author. */
		authors?: EntryAuthor[];
		'wp:term'?: Array<
			Array< {
				id: number;
				name: string;
				slug: string;
				parent?: number;
				taxonomy: string;
				link: string;
			} >
		>;
	};
	_links?: Record< string, Array< { href: string } > >;
}

type EntryEditWarning =
	'entry-archived' | 'coverage-archived' | 'coverage-paused' | null;

type ViewState = ViewTable;

interface PaginationInfo {
	totalItems: number;
	totalPages: number;
}

/** What a linked Slack channel does with its messages. */
type PublishMode = 'publish' | 'draft' | 'reaction';

interface ChannelMapping {
	channel_id: string;
	channel_name: string;
	term_id: number;
	term_name: string;
	publish_mode: PublishMode;
	last_sync_ts: string;
}

type ChannelRow = ChannelMapping & {
	id: string;
	/** Whether a publish mode change for this channel is still saving. */
	is_updating?: boolean;
};

interface ApiResult {
	success: boolean;
	error?: string;
	message?: string;
}

interface TogglePinResult extends ApiResult {
	pinned?: boolean;
}

interface CreateEntryResult extends ApiResult {
	id?: number;
}

interface SlackConnectResult {
	success: boolean;
	error?: string;
	channel_id?: string;
	channel_name?: string;
}

interface SlackVerifyResult {
	success: boolean;
	team?: string;
	error?: string;
}

interface SlackChannelsResult {
	success: boolean;
	channels: ChannelMapping[];
	error?: string;
}

interface SettingsNotice {
	type: 'success' | 'error' | 'info';
	message: string;
}

interface AdminTab {
	name: string;
	title: string;
}

interface DataViewsWrapperProps< T > {
	data: T[];
	fields: Field< T >[];
	view: View;
	onChangeView: ( view: View ) => void;
	actions: Action< T >[];
	paginationInfo: PaginationInfo;
	isLoading: boolean;
	onClickItem?: ( item: T ) => void;
	/** Which items `onClickItem` applies to; all of them when left out. */
	isItemClickable?: ( item: T ) => boolean;
	header?: JSX.Element;
	defaultLayouts?: Record< string, unknown >;
	config?: { perPageSizes: number[] };
	/** Columns sized to their content rather than an even share. */
	fitColumns?: string[];
	/** Names the footer count, e.g. "9 liveblogs". */
	countLabel?: ( count: number, formattedCount: string ) => string;
}

interface CoverageDrawerProps {
	isOpen: boolean;
	coverage: Coverage | null;
	onClose: () => void;
	onSaved: () => void;
}

interface CoverageFormData {
	name: string;
	description: string;
	status: 'active' | 'paused' | 'archived';
	canonicalUrl: string;
	adsDisabled: boolean;
}

interface BulkRestoreEntryResult {
	entryId: number;
	restored: boolean;
	coverageId?: number;
	coverageStatus?: string;
	coverageCreated?: boolean;
	entryStatus?: string;
	error?: string;
}

interface BulkRestoreResult extends ApiResult {
	results?: BulkRestoreEntryResult[];
}

/**
 * A term picked in the Reassign drawer. New terms, which the server
 * creates on save, have an `id` of 0.
 */
interface PickedTerm {
	id: number;
	name: string;
	/** The parent term's ID, in a hierarchical taxonomy; 0 for none. */
	parent?: number;
}

/**
 * The terms a Reassign save sets in one taxonomy: existing terms by
 * ID, and terms by name, which the server finds or creates.
 */
interface EntryTermChanges {
	ids: number[];
	names: string[];
}

/**
 * The details a Reassign save changes. Only the keys present are saved.
 * With `append`, terms are added to each entry's own instead of replacing
 * them. `slug` and `date` (the site's local time, `YYYY-MM-DDTHH:mm:ss`)
 * apply to a single entry only.
 */
interface EntryDetailsChanges {
	author_id?: number;
	categories?: EntryTermChanges;
	tags?: EntryTermChanges;
	slug?: string;
	date?: string;
	append?: boolean;
}

interface EntryDetailsEntryResult {
	entryId: number;
	updated: boolean;
	error?: string;
	/** The slug the entry ended up with, when the save set one. */
	slug?: string;
}

interface EntryDetailsResult extends ApiResult {
	results?: EntryDetailsEntryResult[];
}

interface EntryDetailsDrawerProps {
	isOpen: boolean;
	items: Entry[];
	onClose: () => void;
	onChanged?: () => void;
}

interface PlacementsDrawerProps {
	isOpen: boolean;
	coverage: Coverage | null;
	onClose: () => void;
}

interface ConfirmModalContentProps {
	message: string;
	confirmLabel?: string;
	cancelLabel?: string;
	isDestructive?: boolean;
	onConfirm: () => Promise< void >;
	onClose: () => void;
}

interface UseCoveragesOptions {
	perPage?: number;
	page?: number;
	search?: string;
	refreshKey?: number;
}

interface UseEntriesOptions {
	coverageId: number | null;
	page: number;
	perPage?: number;
	search?: string;
	orderBy?: string;
	order?: 'asc' | 'desc';
	status?: string;
	statusExclude?: string;
	source?: string;
	sourceExclude?: string;
	author?: string;
	title?: string;
	postId?: string;
	breakoutStatus?: string;
	breakoutStatusExclude?: string;
	archived?: string;
	categorySearch?: string;
	tagSearch?: string;
	dateFilter?: string;
	modifiedFilter?: string;
	refreshKey?: number;
}

interface UseEntriesResult {
	rows: EntryViewRow[] | null;
	isResolving: boolean;
	hasResolved: boolean;
	totalItems: number;
	totalPages: number;
	syncNotices: SyncNotice[];
	error: string | null;
	/** The coverage's saved Summary outside the trash; 0 for none, null until the first page loads. */
	summaryId: number | null;
	/** Everyone credited for an entry of the coverage, whatever the view's filters. */
	authors: CoverageAuthor[];
}

interface SaveCoverageData {
	name: string;
	description: string;
	status: string;
	canonicalUrl: string;
	adsDisabled: boolean;
}

interface CreateBreakoutResponse {
	breakoutPostId: number;
	editLink: string;
	status: string;
}

interface CreateBreakoutResult extends ApiResult {
	data?: CreateBreakoutResponse;
}

interface SlackMonitorLogEntry {
	timestamp: string;
	level: string;
	message: string;
	context: Record< string, unknown >;
}

type SlackMonitorEvent = SlackMonitorLogEntry & { id: number };

interface SlackMonitorLogsResult extends ApiResult {
	lines?: SlackMonitorLogEntry[];
	offset?: number;
}

interface AiSettings {
	key_takeaways_prompt: string;
}

interface AiSettingsResult extends ApiResult {
	data?: AiSettings;
}

/**
 * The Coverage Status block's text for each coverage status.
 */
interface StatusLabels {
	active: string;
	paused: string;
	archived: string;
}

interface StatusLabelsResult extends ApiResult {
	data?: StatusLabels;
}

/**
 * One of the site's labels, such as the "Jump to latest" button's text,
 * empty where the site sets none.
 */
interface LabelSetting {
	label: string;
}

interface LabelSettingResult extends ApiResult {
	data?: LabelSetting;
}

/**
 * Whether the site reports reader events to its analytics.
 */
interface ReaderAnalyticsSetting {
	enabled: boolean;
}

interface ReaderAnalyticsResult extends ApiResult {
	data?: ReaderAnalyticsSetting;
}

/**
 * What readers see entries called, each word as it reads mid-sentence, both
 * empty where the site sets none.
 */
interface EntryName {
	singular: string;
	plural: string;
}

interface EntryNameResult extends ApiResult {
	data?: EntryName;
}

type StatusName =
	| 'active'
	| 'done'
	| 'scheduled'
	| 'draft'
	| 'pending'
	| 'attention'
	| 'error'
	| 'progress'
	| 'cancelled'
	| 'ended'
	| 'private'
	| 'trash';

interface BreadcrumbItem {
	label: string;
	url?: string;
	count?: number;
}

interface ConfirmRequest {
	title: string;
	description?: string;
	confirmLabel: string;
	intent?: 'default' | 'irreversible';
	onConfirm: () => Promise< void | { error?: string } >;
}

type RequestConfirm = ( request: ConfirmRequest ) => void;

interface SlackConnectionDrawerProps {
	isOpen: boolean;
	coverage: Coverage | null;
	onClose: () => void;
	onSaved: () => void;
}
type QuickEditModalProps = {
	onClose: () => void;
	/** Called after each successful save: with the entry's ID while Quick Edit stays open, without one once the save closes it. */
	onSaved: ( id?: number ) => void;
	/** The entry's row in the list, refreshed after saves and menu actions; null for a new entry until its first save. */
	entry?: Entry | null;
	/** The list's row actions, offered in the sidebar's actions menu. */
	actions?: Action< Entry >[];
} & (
	| {
			/** The entry to edit. */
			entryId: number;
			coverageId?: never;
			isSummary?: never;
	  }
	| {
			/** No entry yet: a new one is added to `coverageId`. */
			entryId: null;
			coverageId: number;
			/** Whether the new entry is the coverage's Summary. */
			isSummary?: boolean;
	  }
);

interface ErrorNoticeProps {
	message?: string | null;
	className?: string;
}

interface ConnectedChannelViewProps {
	channelName: string;
	channelId: string;
	lastSyncTs: string | null;
	publishMode: PublishMode;
	onPublishModeChange: ( value: PublishMode ) => void;
	isUpdatingPublishMode: boolean;
	error?: string | null;
}

interface ConnectChannelFormProps {
	channel: string;
	onChannelChange: ( value: string ) => void;
	publishMode: PublishMode;
	onPublishModeChange: ( value: PublishMode ) => void;
	isConnecting: boolean;
	error?: string | null;
}

interface PublishModeSelectProps {
	label: string;
	value: PublishMode;
	onChange: ( value: PublishMode ) => void;
	disabled?: boolean;
	/** Hides the label and help, for a table cell; screen readers still get the label. */
	isCompact?: boolean;
}

interface SlackBotUserInfo {
	id: number;
	login: string;
	display_name: string;
	email: string;
	roles: string[];
	edit_url: string;
}

interface SlackSettingsInfo {
	connected: boolean;
	workspace_name: string;
	workspace_id: string;
	ignore_prefix: string;
	publish_reaction: string;
	draft_reaction: string;
	/** Heading level a message's shallowest heading gets in an entry, from 2 to 6, or 0 for off. */
	top_heading_level: number;
	bot_user_id: number;
	slack_bot_user_id?: string;
	masked_token: string;
	/** False when the Slack app lacks the `files:read` scope that images need. */
	can_read_files: boolean;
	/** False when the Slack app lacks the `reactions:read` or `reactions:write` scope. */
	can_use_reactions: boolean;
	bot_user?: SlackBotUserInfo;
}

interface ConnectionStatusDrawerProps {
	isOpen: boolean;
	onClose: () => void;
	workspaceInfo: SlackSettingsInfo | null;
	manifestJson: string;
	onDisconnect: () => void;
}

interface ConnectSlackProps {
	manifestJson: string;
	botToken: string;
	setBotToken: ( v: string ) => void;
	signingSecret: string;
	setSigningSecret: ( v: string ) => void;
	isVerifying: boolean;
	onVerify: () => void;
}

interface IngestionSettingsTabProps {
	ignorePrefix: string;
	setIgnorePrefix: ( v: string ) => void;
	publishReaction: string;
	setPublishReaction: ( v: string ) => void;
	draftReaction: string;
	setDraftReaction: ( v: string ) => void;
	topHeadingLevel: number;
	setTopHeadingLevel: ( v: number ) => void;
	workspaceInfo: SlackSettingsInfo | null;
	editUserUrl: string;
}

interface ChannelsTabProps {
	channels: ChannelMapping[];
	hasLoadedChannels: boolean;
	onUnlink: ( channelId: string ) => Promise< boolean >;
	onPublishModeChange: (
		channelId: string,
		publishMode: PublishMode
	) => Promise< void >;
	onHeaderChange: ( header: TabHeader ) => void;
}

interface IncomingMessage {
	source: string;
	/** Platform-native message id (Slack `ts`, Telegram `message_id`, WhatsApp `wamid`). */
	source_ref: string;
	conversation_ref: string;
	author_external_id: string | null;
	author_display_name: string | null;
	content_html: string;
	thread_ref: string | null;
	external_timestamp: string;
	raw_payload: unknown;
}

interface SettingField {
	key: string;
	label: string;
	type: 'text' | 'password' | 'boolean';
	secret?: boolean;
	help?: string;
}
interface QuickEditSaveBarProps {
	/** Whether the entry is new, which offers Save Draft and Publish instead of Save. */
	isNew: boolean;
	onClose: () => void;
	onSaved: () => void;
}

interface QuickEditCanvasProps {
	styles: unknown[];
	supportsLayout: boolean;
	/** The theme's `layout` setting: its content and wide sizes. */
	themeLayout?: { contentSize?: string; wideSize?: string };
	/** Receives `PostTitle`'s handle, to focus a new entry's title. */
	titleRef: ( postTitle: { focus: () => void } | null ) => void;
}

interface QuickEditCommentLayoutProps {
	canvas: ReactNode;
	isNew: boolean;
	onClose: () => void;
	onSaved: () => void;
}

interface QuickEditEditorLayoutProps {
	canvas: ReactNode;
	/** The entry's row in the list; null for a new entry until its first save. */
	entry: Entry | null;
	actions: Action< Entry >[];
	/** False for an entry locked by Archive Mode, whose status stays as it is. */
	canChangeStatus: boolean;
	/** Whether push notifications are set up. */
	canNotify: boolean;
	onClose: () => void;
	/** Called after each successful save. */
	onSaved: () => void;
}

interface QuickEditEditorHeaderProps {
	canChangeStatus: boolean;
	isSidebarOpen: boolean;
	onToggleSidebar: () => void;
	onClose: () => void;
	/** Called after each successful save. */
	onSaved: () => void;
}

interface QuickEditSidebarProps {
	entry: Entry | null;
	actions: Action< Entry >[];
	canChangeStatus: boolean;
	canNotify: boolean;
}

interface QuickEditEntryPanelProps {
	entry: Entry | null;
	actions: Action< Entry >[];
	canChangeStatus: boolean;
}

interface QuickEditEntryActionsProps {
	entry: Entry;
	actions: Action< Entry >[];
}

interface EntityRecord {
	id: number;
	type: string;
	title?: { raw?: string };
	content?: { raw?: string };
	status?: string;
	/** REST links; the REST API adds `wp:action-publish` only for users who can publish. */
	_links?: Record< string, unknown[] >;
}

/** Selectors from the block editor store that Quick Edit's toolbar reads. */
interface BlockEditorSelectors {
	getBlockSelectionStart: () => string | null | undefined;
}

/** Selectors from the editor store, typed for the sub-registry. */
type EditorSelectors = {
	__unstableIsEditorReady?: () => boolean;
	hasEditorUndo: () => boolean;
	hasEditorRedo: () => boolean;
	isEditedPostDirty: () => boolean;
	isEditedPostSaveable: () => boolean;
	isSavingPost: () => boolean;
	didPostSaveRequestFail: () => boolean;
	hasNonPostEntityChanges: () => boolean;
	getCurrentPost: () => EntityRecord;
	getCurrentPostType: () => string;
	getCurrentPostId: () => number;
};

/** Selectors from the notices store. */
type NoticesSelectors = {
	getNotices: () => { id: string; status: string; content: string }[];
};

/** Selectors from the core-data store. */
type CoreSelectors = {
	getLastEntitySaveError: (
		kind: string,
		name: string,
		recordId: number
	) => { message?: string } | undefined;
	__experimentalGetDirtyEntityRecords: () => {
		kind: string;
		name: string;
		key: string | number;
	}[];
	hasEditsForEntityRecord: (
		kind: string,
		name: string,
		recordId: number
	) => boolean;
};

interface EntryViewRow {
	id: number;
	/** The entry's title as plain text: tags removed, entities decoded. */
	title: string;
	/** The entry's slug (`post_name`); empty for a draft that has none yet. */
	slug: string;
	/** First words of the content when the entry has no title, else ''. */
	summary: string;
	date: string;
	modified: string;
	status: PostStatus;
	pinned: boolean;
	/** Whether the entry is its coverage's Summary. */
	is_summary: boolean;
	archived_at: number;
	coverage_status: 'active' | 'paused' | 'archived' | 'trash' | '';
	author: EntryAuthor | null;
	/** Everyone credited, in byline order. */
	authors: EntryAuthor[];
	source: 'wordpress' | 'slack';
	categories: Array< {
		id: number;
		name: string;
		slug: string;
		parent: number;
		link: string;
	} >;
	tags: Array< {
		id: number;
		name: string;
		slug: string;
		parent: number;
		link: string;
	} >;
	breakout_post_id: number;
	breakout_status: PostStatus | null;
	/** Whether the current user may edit this entry (core `edit_post` meta cap). */
	can_edit: boolean;
	/** Whether the current user may publish this entry (core `publish_post` meta cap). */
	can_publish: boolean;
	/** Whether the current user authored this entry. */
	is_own: boolean;
	/** Set by the sync endpoint: 'new' = inserted after cursor, 'update' = edited. Absent on page-mode rows. */
	change_type?: 'new' | 'update';
}

interface EntryPageResponse {
	entries: EntryViewRow[];
	totalItems: number;
	totalPages: number;
	page: number;
	cursor: string;
	/** The coverage's saved Summary outside the trash, whatever the view's filters; 0 for none. */
	summaryId: number;
	/** Everyone credited for an entry of the coverage, whatever the view's filters. */
	authors?: CoverageAuthor[];
}

interface EntrySyncDelta {
	changed: EntryViewRow[];
	cursor: string;
	overflow: boolean;
}

interface SyncNoticeEntry {
	id: number;
	title: string;
	status: PostStatus;
	source: 'wordpress' | 'slack';
}

interface SyncNotice {
	type: 'added' | 'updated' | 'removed';
	count: number;
	entries: SyncNoticeEntry[];
}

interface SyncPollContext {
	baseUrl: string;
	perPage: number;
	cursorRef: MutableRefObject< string | null >;
	coverageIdRef: MutableRefObject< number | null >;
	rowsRef: MutableRefObject< EntryViewRow[] | null >;
	pageRef: MutableRefObject< number >;
	/**
	 * The view the list last loaded: the one-entry page a poll fetches to
	 * recount it, and the page size to count pages by. Each page fetch that
	 * lands stores a new object, so a recount in flight can tell it was replaced.
	 */
	totalsViewRef: MutableRefObject< { url: string; perPage: number } | null >;
	isMountedRef: MutableRefObject< boolean >;
	setRows: Dispatch< SetStateAction< EntryViewRow[] | null > >;
	setTotalItems: Dispatch< SetStateAction< number > >;
	setTotalPages: Dispatch< SetStateAction< number > >;
	setSyncNotices: Dispatch< SetStateAction< SyncNotice[] > >;
	setSummaryId: Dispatch< SetStateAction< number | null > >;
}

export type {
	AdminConfig,
	StatusLabels,
	StatusLabelsResult,
	LabelSetting,
	LabelSettingResult,
	ReaderAnalyticsSetting,
	ReaderAnalyticsResult,
	EntryName,
	EntryNameResult,
	Context,
	ContextExports,
	Coverage,
	Entry,
	CoverageAuthor,
	EntryAuthor,
	EntryViewRow,
	EntryPageResponse,
	EntrySyncDelta,
	EntryEditWarning,
	PostStatus,
	ViewState,
	View,
	Field,
	Action,
	PaginationInfo,
	ApiResult,
	CreateEntryResult,
	ChannelMapping,
	PublishMode,
	DataViewsWrapperProps,
	CoverageDrawerProps,
	CoverageFormData,
	UseCoveragesOptions,
	UseEntriesOptions,
	UseEntriesResult,
	CreateBreakoutResponse,
	CreateBreakoutResult,
	ConfirmModalContentProps,
	SaveCoverageData,
	BulkRestoreEntryResult,
	BulkRestoreResult,
	PickedTerm,
	EntryTermChanges,
	EntryDetailsChanges,
	EntryDetailsEntryResult,
	EntryDetailsResult,
	EntryDetailsDrawerProps,
	Placement,
	PlacementsDrawerProps,
	AiSettings,
	AiSettingsResult,
	BreadcrumbItem,
	HeaderState,
	TabHeader,
	StatusName,
	ConfirmRequest,
	RequestConfirm,
	SlackConnectionDrawerProps,
	ErrorNoticeProps,
	ConnectedChannelViewProps,
	ConnectChannelFormProps,
	PublishModeSelectProps,
	ConnectionStatusDrawerProps,
	ChannelsTabProps,
	ChannelRow,
	ConnectSlackProps,
	IngestionSettingsTabProps,
	SlackSettingsInfo,
	SlackBotUserInfo,
	IncomingMessage,
	SettingField,
	SlackConnectResult,
	SlackVerifyResult,
	SlackChannelsResult,
	SlackMonitorLogEntry,
	SlackMonitorEvent,
	SlackMonitorLogsResult,
	SettingsNotice,
	AdminTab,
	SyncNotice,
	SyncNoticeEntry,
	SyncPollContext,
	QuickEditModalProps,
	QuickEditSaveBarProps,
	QuickEditCanvasProps,
	QuickEditCommentLayoutProps,
	QuickEditEditorLayoutProps,
	QuickEditEditorHeaderProps,
	QuickEditSidebarProps,
	QuickEditEntryPanelProps,
	QuickEditEntryActionsProps,
	EntityRecord,
	EditorSelectors,
	CoreSelectors,
	NoticesSelectors,
	BlockEditorSelectors,
	TogglePinResult,
};
