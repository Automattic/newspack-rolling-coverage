/**
 * WordPress dependencies
 */
import apiFetch, { type APIFetchMiddleware } from '@wordpress/api-fetch';
import { store as coreStore } from '@wordpress/core-data';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { handleApiError } from './api-error';
import type {
	CreateEntryResult,
	Entry,
	EntryPageResponse,
	EntrySyncDelta,
	EntryViewRow,
	SyncNotice,
	SyncNoticeEntry,
	SyncPollContext,
	TogglePinResult,
	ApiResult,
	EntryEditWarning,
	AdminConfig,
	BulkRestoreResult,
	BulkRestoreEntryResult,
	EntryDetailsChanges,
	EntryDetailsEntryResult,
	EntryDetailsResult,
} from '../types';

const SYNC_INTERVAL_MS = 10000;

let newEntryPreload: APIFetchMiddleware | null = null;
let isNewEntryPreloadRegistered = false;

/**
 * Hands the latest new entry's response to api-fetch's preloading
 * middleware. api-fetch can't remove a middleware, so one is registered for
 * the page's lifetime and each new entry replaces what it serves.
 *
 * @param {Record<string, unknown>} preload - Responses keyed by request path.
 */
function preloadNewEntry( preload: Record< string, unknown > ): void {
	newEntryPreload = apiFetch.createPreloadingMiddleware( preload );
	if ( isNewEntryPreloadRegistered ) {
		return;
	}
	isNewEntryPreloadRegistered = true;
	apiFetch.use( ( options, next ) =>
		newEntryPreload ? newEntryPreload( options, next ) : next( options )
	);
}

/**
 * Starts a new entry in a coverage for Quick Edit to open: an empty
 * auto-draft, which the first save turns into a draft or publishes. With
 * `isSummary`, it starts a new auto-draft of the coverage's Summary
 * instead, which the server refuses while the coverage has a saved one.
 * The response carries the new entry as the core entries route returns it,
 * which is handed to api-fetch's preloading middleware so the editor opens
 * it without a second round trip.
 *
 * @param {string}  restNamespace - REST namespace URL (from config.restBaseUrls.restNamespace).
 * @param {number}  coverageId    - The coverage term ID the entry is added to.
 * @param {boolean} isSummary     - Whether to start the coverage's Summary.
 * @return {Promise<CreateEntryResult>} Result with the new entry's ID, or the error.
 */
async function createEntry(
	restNamespace: string,
	coverageId: number,
	isSummary = false
): Promise< CreateEntryResult > {
	try {
		const entry = await apiFetch< {
			id: number;
			preload?: Record< string, unknown >;
		} >( {
			url: `${ restNamespace }coverages/${ coverageId }/entries`,
			method: 'POST',
			...( isSummary ? { data: { summary: true } } : {} ),
		} );

		if ( entry.preload && Object.keys( entry.preload ).length ) {
			preloadNewEntry( entry.preload );
		}

		return { success: true, id: entry.id };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Maps an `EntryViewRow` (the flat shape returned by the entries-view endpoint)
 * back into the legacy `Entry` shape expected by the field definitions and
 * action handlers, which are not modified for this change.
 *
 * @param {EntryViewRow} row The flat row from the endpoint.
 * @return {Entry} A legacy-shaped entry with embedded/meta fields reconstructed.
 */
function toEntry( row: EntryViewRow ): Entry {
	return {
		id: row.id,
		date: row.date,
		date_gmt: row.date,
		modified: row.modified,
		modified_gmt: row.modified,
		slug: row.slug,
		status: row.status,
		type: 'rolling_cov_entry',
		link: '',
		// Plain text, unlike the HTML core's `title.rendered` holds: show it as text.
		title: { rendered: row.title },
		summary: row.summary,
		content: { rendered: '' },
		author: row.author?.id ?? 0,
		pinned: row.pinned,
		isSummary: row.is_summary,
		archivedAt: row.archived_at,
		coverageStatus: row.coverage_status,
		canEdit: row.can_edit,
		canPublish: row.can_publish,
		isOwn: row.is_own,
		meta: {
			rolling_coverage_entry_source: row.source,
		},
		rolling_coverage_breakout_post_id: row.breakout_post_id || undefined,
		rolling_coverage_breakout_status: row.breakout_status,
		_embedded: {
			author: row.author ? [ row.author ] : undefined,
			authors: row.authors,
			'wp:term': [
				row.categories.map( ( c ) => ( {
					...c,
					taxonomy: 'category',
				} ) ),
				row.tags.map( ( t ) => ( { ...t, taxonomy: 'post_tag' } ) ),
			],
		},
	};
}

/**
 * Builds the page-mode REST URL with query parameters.
 *
 * @param {string} baseUrl                 The entries-view base URL.
 * @param {number} coverageId              The coverage term ID.
 * @param {number} page                    The page number.
 * @param {number} perPage                 Items per page.
 * @param {string} orderBy                 Sort field.
 * @param {string} order                   Sort direction.
 * @param {string} search                  Optional search term.
 * @param {string} [status]                Optional CSV of post statuses to include.
 * @param {string} [statusExclude]         Optional CSV of post statuses to exclude.
 * @param {string} [source]                Optional source slug to include.
 * @param {string} [sourceExclude]         Optional source slug to exclude.
 * @param {string} [author]                Optional author name to search.
 * @param {string} [title]                 Optional title substring to search.
 * @param {string} [postId]                Optional post ID to match.
 * @param {string} [breakoutStatus]        Optional breakout status to include.
 * @param {string} [breakoutStatusExclude] Optional breakout status to exclude.
 * @param {string} [archived]              Optional '1'/'0' to include only archived/not-archived entries.
 * @param {string} [categorySearch]        Optional category name substring to match.
 * @param {string} [tagSearch]             Optional tag name substring to match.
 * @param {string} [dateFilter]            Optional JSON-encoded date column filter.
 * @param {string} [modifiedFilter]        Optional JSON-encoded modified column filter.
 * @return {string} The full REST URL.
 */
function buildPageUrl(
	baseUrl: string,
	coverageId: number,
	page: number,
	perPage: number,
	orderBy: string,
	order: string,
	search: string,
	status?: string,
	statusExclude?: string,
	source?: string,
	sourceExclude?: string,
	author?: string,
	title?: string,
	postId?: string,
	breakoutStatus?: string,
	breakoutStatusExclude?: string,
	archived?: string,
	categorySearch?: string,
	tagSearch?: string,
	dateFilter?: string,
	modifiedFilter?: string
): string {
	const params = new URLSearchParams();
	params.set( 'page', String( page ) );
	params.set( 'per_page', String( perPage ) );
	params.set( 'orderby', orderBy );
	params.set( 'order', order );

	// Optional filters: only set params for present values.
	const optionalParams: Array< [ string, string | undefined ] > = [
		[ 'search', search ],
		[ 'status', status ],
		[ 'status_exclude', statusExclude ],
		[ 'source', source ],
		[ 'source_exclude', sourceExclude ],
		[ 'author', author ],
		[ 'title', title ],
		[ 'post_id', postId ],
		[ 'breakout_status', breakoutStatus ],
		[ 'breakout_status_exclude', breakoutStatusExclude ],
		[ 'archived', archived ],
		[ 'category_search', categorySearch ],
		[ 'tag_search', tagSearch ],
		[ 'date_filter', dateFilter ],
		[ 'modified_filter', modifiedFilter ],
	];

	for ( const [ key, value ] of optionalParams ) {
		if ( value ) {
			params.set( key, value );
		}
	}
	return `${ baseUrl }/${ coverageId }/entries-view?${ params.toString() }`;
}

/**
 * Builds the sync-mode REST URL with the cursor.
 *
 * @param {string} baseUrl    The entries-view base URL.
 * @param {number} coverageId The coverage term ID.
 * @param {string} cursor     The since cursor (Y-m-d H:i:s GMT, prefixed with entry ID).
 * @param {number} perPage    The per_page limit.
 * @return {string} The full REST URL.
 */
function buildSyncUrl(
	baseUrl: string,
	coverageId: number,
	cursor: string,
	perPage: number
): string {
	const params = new URLSearchParams();
	params.set( 'since', cursor );
	params.set( 'per_page', String( perPage ) );
	return `${ baseUrl }/${ coverageId }/entries-view?${ params.toString() }`;
}

/**
 * Extracts the minimal fields needed for snackbar display from a row.
 *
 * @param {EntryViewRow} row The full row from the endpoint.
 * @return {SyncNoticeEntry} The trimmed notice entry.
 */
function toNoticeEntry( row: EntryViewRow ): SyncNoticeEntry {
	return {
		id: row.id,
		title: row.title || row.summary,
		status: row.status,
		source: row.source,
	};
}

/**
 * Classifies sync delta into added/updated notice groups.
 *
 * The server stamps each row with `change_type: 'new'|'update'`.
 *
 * @param {EntrySyncDelta} delta The sync delta from the endpoint.
 * @return {SyncNotice[]} Notice groups with zero-count types omitted.
 */
function buildSyncNotices( delta: EntrySyncDelta ): SyncNotice[] {
	const added: SyncNoticeEntry[] = [];
	const updated: SyncNoticeEntry[] = [];
	for ( const row of delta.changed ) {
		if ( row.change_type === 'new' ) {
			added.push( toNoticeEntry( row ) );
		} else {
			updated.push( toNoticeEntry( row ) );
		}
	}

	const notices: SyncNotice[] = [];
	if ( added.length > 0 ) {
		notices.push( { type: 'added', count: added.length, entries: added } );
	}
	if ( updated.length > 0 ) {
		notices.push( {
			type: 'updated',
			count: updated.length,
			entries: updated,
		} );
	}
	return notices;
}

/**
 * Merges a sync delta into existing rows: replaces updated entries in place,
 * and prepends new entries on page 1 only.
 *
 * On page > 1, new entries are dropped from the result (they belong on
 * an earlier page under date-DESC sort) — the snackbar still informs the user.
 *
 * @param {EntryViewRow[] | null} prev  The current rows (null = not loaded).
 * @param {EntrySyncDelta}        delta The sync delta from the endpoint.
 * @param {number}                page  The current page number.
 * @return {EntryViewRow[] | null} The merged rows.
 */
function mergeSyncDelta(
	prev: EntryViewRow[] | null,
	delta: EntrySyncDelta,
	page: number
): EntryViewRow[] | null {
	if ( prev === null ) {
		return prev;
	}

	const mergedById = new Map< number, EntryViewRow >();
	for ( const row of prev ) {
		mergedById.set( row.id, row );
	}

	const added: EntryViewRow[] = [];
	let changedOnThisPage = false;
	for ( const row of delta.changed ) {
		if ( mergedById.has( row.id ) ) {
			mergedById.set( row.id, row );
			changedOnThisPage = true;
		} else {
			added.push( row );
		}
	}

	// On deep pages, don't mutate visible rows for changes on other pages.
	if ( page > 1 ) {
		return changedOnThisPage ? [ ...mergedById.values() ] : prev;
	}
	if ( added.length === 0 && ! changedOnThisPage ) {
		return prev;
	}

	// The Summary leads the list, as the server orders it, ahead of new entries.
	const merged = [ ...added, ...mergedById.values() ];

	return [
		...merged.filter( ( row ) => row.is_summary ),
		...merged.filter( ( row ) => ! row.is_summary ),
	];
}

/**
 * Recounts the list after a poll that changed entries. A poll reports every
 * changed entry in the coverage whatever the list's filters, so only the
 * server can tell how many the list counts now: a new entry the search
 * leaves out, an entry trashed out of view, one that lands on another page.
 * A one-entry page of the same view carries the count without the rows.
 *
 * @param {SyncPollContext} ctx The shared context for the poll.
 * @return {Promise<void>} Resolves when the totals are set, or left as they were.
 */
async function refreshTotals( ctx: SyncPollContext ): Promise< void > {
	const {
		totalsViewRef,
		isMountedRef,
		setTotalItems,
		setTotalPages,
		setSummaryId,
	} = ctx;

	const view = totalsViewRef.current;

	if ( ! view ) {
		return;
	}

	try {
		const response = await apiFetch< EntryPageResponse >( {
			url: view.url,
			method: 'GET',
		} );

		// A page fetch landed meanwhile, for another view or the same one
		// again. Its totals match the rows it put on screen, and its cursor has
		// the next poll bring back any change it predates.
		if ( ! isMountedRef.current || totalsViewRef.current !== view ) {
			return;
		}

		setTotalItems( response.totalItems );
		setTotalPages(
			Math.max( 1, Math.ceil( response.totalItems / view.perPage ) )
		);
		setSummaryId( response.summaryId ?? 0 );
	} catch {
		// Silent: the next poll that changes entries recounts.
	}
}

/**
 * Executes a single sync poll: fetches the delta from the endpoint, merges
 * it into the rows state, dispatches snackbar notices, and recounts the
 * list when anything changed.
 *
 * @param {SyncPollContext} ctx The shared context for the poll.
 * @return {Promise<void>} Resolves when the poll completes or is skipped.
 */
async function pollSync( ctx: SyncPollContext ): Promise< void > {
	const {
		baseUrl,
		perPage,
		cursorRef,
		coverageIdRef,
		rowsRef,
		pageRef,
		isMountedRef,
		setRows,
		setSyncNotices,
	} = ctx;

	const currentCoverageId = coverageIdRef.current;
	const currentCursor = cursorRef.current;

	if ( currentCoverageId === null || ! currentCursor ) {
		return;
	}

	const url = buildSyncUrl(
		baseUrl,
		currentCoverageId,
		currentCursor,
		perPage
	);

	try {
		const delta = await apiFetch< EntrySyncDelta >( {
			url,
			method: 'GET',
		} );

		if ( ! isMountedRef.current ) {
			return;
		}

		cursorRef.current = delta.cursor;

		// Reload the page when too many entries changed since the last poll.
		if ( delta.overflow ) {
			window.location.reload();
			return;
		}

		if ( delta.changed.length === 0 ) {
			return;
		}

		const notices = buildSyncNotices( delta );

		setRows( ( prev ) => {
			const next = mergeSyncDelta( prev, delta, pageRef.current );
			rowsRef.current = next;
			return next;
		} );

		setSyncNotices( notices );

		await refreshTotals( ctx );
	} catch {
		// Silent: transient sync errors are retried on the next interval.
	}
}
/**
 * Bulk restores trashed entries in a single request so that recovery
 * term creation is atomic — entries from the same deleted coverage
 * share one recovery term.
 *
 * @param {string}   restNamespace - REST namespace URL.
 * @param {number[]} entryIds      - Array of entry post IDs.
 * @return {Promise<BulkRestoreResult>} Result with per-entry outcomes or error.
 */
async function bulkRestoreEntries(
	restNamespace: string,
	entryIds: number[]
): Promise< BulkRestoreResult > {
	try {
		const response = await apiFetch< {
			results: BulkRestoreEntryResult[];
		} >( {
			url: `${ restNamespace }entries/restore`,
			method: 'POST',
			data: { entry_ids: entryIds },
		} );

		return { success: true, results: response.results };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Reassigns entries in a single request: their author, categories or
 * tags, and for a single entry its slug or date. Only the details in
 * `changes` are saved.
 *
 * @param {string}              restNamespace - REST namespace URL.
 * @param {number[]}            entryIds      - Entry post IDs.
 * @param {EntryDetailsChanges} changes       - The details to save.
 * @return {Promise<EntryDetailsResult>} Result with per-entry outcomes or error.
 */
async function editEntriesDetails(
	restNamespace: string,
	entryIds: number[],
	changes: EntryDetailsChanges
): Promise< EntryDetailsResult > {
	try {
		const response = await apiFetch< {
			results: EntryDetailsEntryResult[];
		} >( {
			url: `${ restNamespace }entries/details`,
			method: 'POST',
			data: { entry_ids: entryIds, ...changes },
		} );

		return { success: true, results: response.results };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Toggles the pinned status of an entry.
 *
 * @param {string} restNamespace - REST namespace URL (from config.restBaseUrls.restNamespace).
 * @param {number} entryId       - The entry ID to toggle.
 * @return {Promise<TogglePinResult>} Result indicating success (with new pinned state) or failure.
 */
async function togglePinEntry(
	restNamespace: string,
	entryId: number
): Promise< TogglePinResult > {
	try {
		const response = await apiFetch< { pinned: boolean } >( {
			url: `${ restNamespace }entries/${ entryId }/pin`,
			method: 'POST',
		} );

		return { success: true, pinned: response.pinned };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Returns true when the entry has an active (non-trashed) breakout post.
 *
 * @param {Entry} entry The entry to check.
 * @return {boolean} Whether the entry has an active breakout post.
 */
function hasBreakout( entry: Entry ): boolean {
	return (
		Boolean( entry.rolling_coverage_breakout_status ) &&
		entry.rolling_coverage_breakout_status !== 'trash'
	);
}

/**
 * Returns true when the entry has a breakout post that is in the trash.
 *
 * @param {Entry} entry The entry to check.
 * @return {boolean} Whether the entry has a trashed breakout post.
 */
function hasTrashedBreakout( entry: Entry ): boolean {
	return entry.rolling_coverage_breakout_status === 'trash';
}

/**
 * Returns true when the entry is individually archived.
 *
 * @param {Entry} entry The entry to check.
 * @return {boolean} Whether the entry is archived.
 */
function isEntryArchived( entry: Entry ): boolean {
	return !! entry.archivedAt;
}

/**
 * Returns true when the entry is locked by Archive Mode: individually
 * archived, or assigned to an archived coverage.
 *
 * @param {Entry} entry The entry to check.
 * @return {boolean} Whether the entry is locked.
 */
function isEntryLocked( entry: Entry ): boolean {
	return isEntryArchived( entry ) || entry.coverageStatus === 'archived';
}

/**
 * Returns why editing this entry needs confirmation, or null when
 * unrestricted.
 *
 * @param {Entry} entry The entry to check.
 * @return {EntryEditWarning} The reason, or null.
 */
function getEntryEditWarning( entry: Entry ): EntryEditWarning {
	if ( isEntryArchived( entry ) ) {
		return 'entry-archived';
	}

	if ( entry.coverageStatus === 'archived' ) {
		return 'coverage-archived';
	}

	if ( entry.coverageStatus === 'paused' ) {
		return 'coverage-paused';
	}

	return null;
}

/**
 * Sends a DELETE request for a single entry, returning a normalised
 * ApiResult. When `force` is truthy the entry is permanently deleted;
 * otherwise it is moved to the trash. Quick Edit also uses it, with
 * `force`, to drop the auto-draft of a new entry cancelled before its
 * first save.
 *
 * @param {AdminConfig} config  Admin config providing the entries REST base.
 * @param {number}      entryId The entry being deleted.
 * @param {boolean}     force   Whether to bypass the trash (permanent delete).
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function deleteEntry(
	config: AdminConfig,
	entryId: number,
	force: boolean
): Promise< ApiResult > {
	const query = force ? '?force=true' : '';
	try {
		await apiFetch( {
			path: `/wp/v2/${ config.restBase.entries }/${ entryId }${ query }`,
			method: 'DELETE',
		} );
		return { success: true };
	} catch ( error ) {
		return {
			success: false,
			error: handleApiError( error as Error ),
		};
	}
}

/**
 * Runs a bulk trash or permanent-delete against the supplied entries,
 * aggregating per-item results. Used by both the RenderModal `onConfirm`
 * and the action `callback` so the two code paths stay in lock-step.
 *
 * @param {AdminConfig} config Admin config providing the entries REST base.
 * @param {Entry[]}     items  The selected entry rows.
 * @param {boolean}     force  Whether to bypass the trash (permanent delete).
 * @return {Promise<{ failed: ApiResult[], succeeded: boolean }>} Aggregated outcome.
 */
async function runEntryBulk(
	config: AdminConfig,
	items: Entry[],
	force: boolean
): Promise< { failed: ApiResult[]; succeeded: boolean } > {
	const results = await Promise.all(
		items.map( ( entry ) => deleteEntry( config, entry.id, force ) )
	);
	const failed = results.filter( ( r ) => ! r.success );
	return { failed, succeeded: failed.length === 0 };
}

/**
 * Archives or unarchives a single entry via the dedicated Archive Mode
 * REST route.
 *
 * @param {string}  restNamespace - REST namespace URL.
 * @param {number}  entryId       - Entry post ID.
 * @param {boolean} archived      - Whether to archive (true) or unarchive (false).
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function setEntryArchived(
	restNamespace: string,
	entryId: number,
	archived: boolean
): Promise< ApiResult > {
	try {
		await apiFetch( {
			url: `${ restNamespace }entries/${ entryId }/archive`,
			method: 'POST',
			data: { archived },
		} );
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Runs a bulk archive or unarchive against the supplied entries,
 * aggregating per-item results.
 *
 * @param {string}  restNamespace - REST namespace URL.
 * @param {Entry[]} items         - The selected entry rows.
 * @param {boolean} archived      - Whether to archive (true) or unarchive (false).
 * @return {Promise<{ failed: ApiResult[], succeeded: boolean }>} Aggregated outcome.
 */
async function runArchiveBulk(
	restNamespace: string,
	items: Entry[],
	archived: boolean
): Promise< { failed: ApiResult[]; succeeded: boolean } > {
	const results = await Promise.all(
		items.map( ( entry ) =>
			setEntryArchived( restNamespace, entry.id, archived )
		)
	);
	const failed = results.filter( ( r ) => ! r.success );
	return { failed, succeeded: failed.length === 0 };
}

/**
 * Publishes a single entry or moves it to draft. Goes through the core
 * entries route so WordPress checks the user's publish and edit
 * capabilities, and the status hooks behind reader feeds and push
 * notifications run as they do for a save in the editor.
 *
 * @param {AdminConfig}         config Admin config providing the entries REST base.
 * @param {Entry}               entry  The entry row being operated on.
 * @param {'publish' | 'draft'} status The status to set.
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function setEntryStatus(
	config: AdminConfig,
	entry: Entry,
	status: 'publish' | 'draft'
): Promise< ApiResult > {
	try {
		const saved = await apiFetch( {
			path: `/wp/v2/${ config.restBase.entries }/${ entry.id }`,
			method: 'POST',
			data: { status },
		} );
		// Quick Edit opens entries from core-data's cache, which this request
		// bypasses. Store the saved entry so Quick Edit shows its new status.
		dispatch( coreStore ).receiveEntityRecords(
			'postType',
			config.postType,
			[ saved ]
		);
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Runs a bulk publish or move to draft against the supplied entries,
 * aggregating per-item results.
 *
 * @param {AdminConfig}         config Admin config providing the entries REST base.
 * @param {Entry[]}             items  The selected entry rows.
 * @param {'publish' | 'draft'} status The status to set.
 * @return {Promise<{ failed: ApiResult[], succeeded: boolean }>} Aggregated outcome.
 */
async function runStatusBulk(
	config: AdminConfig,
	items: Entry[],
	status: 'publish' | 'draft'
): Promise< { failed: ApiResult[]; succeeded: boolean } > {
	const results = await Promise.all(
		items.map( ( entry ) => setEntryStatus( config, entry, status ) )
	);
	const failed = results.filter( ( r ) => ! r.success );
	return { failed, succeeded: failed.length === 0 };
}

export {
	createEntry,
	togglePinEntry,
	bulkRestoreEntries,
	editEntriesDetails,
	hasBreakout,
	hasTrashedBreakout,
	isEntryArchived,
	isEntryLocked,
	getEntryEditWarning,
	deleteEntry,
	runEntryBulk,
	toEntry,
	buildPageUrl,
	buildSyncUrl,
	buildSyncNotices,
	mergeSyncDelta,
	pollSync,
	SYNC_INTERVAL_MS,
	setEntryArchived,
	runArchiveBulk,
	setEntryStatus,
	runStatusBulk,
};
