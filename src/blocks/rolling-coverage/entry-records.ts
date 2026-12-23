/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';

/**
 * The most IDs one request asks for: the REST API's own limit for a page.
 */
const BATCH_SIZE = 100;

type Query = Record< string, unknown >;

type EntityRecord = { id: number } & Record< string, unknown >;

interface CoreResolvers {
	getEntityRecord: (
		kind: string,
		name: string,
		id: number,
		query?: Query
	) => Promise< unknown >;
	getEntityRecords: (
		kind: string,
		name: string,
		query: Query
	) => Promise< EntityRecord[] | null >;
}

interface CoreSelectors {
	hasFinishedResolution: ( selector: string, args: unknown[] ) => boolean;
	getCurrentUser: () => { id?: number } | undefined;
}

interface CoreActions {
	finishResolution: ( selector: string, args: unknown[] ) => void;
	receiveEntityRecords: (
		kind: string,
		name: string,
		records: EntityRecord[]
	) => void;
	receiveUserPermission: ( key: string, isAllowed: boolean ) => void;
}

interface Registry {
	select: ( store: unknown ) => unknown;
	resolveSelect: ( store: unknown ) => unknown;
	dispatch: ( store: unknown ) => unknown;
}

/**
 * A record read in the view context, with the raw values the store expects
 * of a title, content or excerpt. The public text stands in for them, since
 * nothing saves a record the user can't edit.
 *
 * @param {Object} record The record.
 * @return {Object} The record, with raw values.
 */
function withRawFields( record: EntityRecord ): EntityRecord {
	return Object.fromEntries(
		Object.entries( record ).map( ( [ key, value ] ) => {
			const rendered = ( value as { rendered?: string } | null )
				?.rendered;
			return typeof rendered === 'string'
				? [ key, { raw: rendered, ...( value as object ) } ]
				: [ key, value ];
		} )
	) as EntityRecord;
}

/**
 * Loads records into the core store in one request, so the blocks that read
 * them one by one find them there. Records the user can't edit, which the
 * blocks' own request would be refused, are stored as anyone can view them.
 * Any still missing are asked for one by one, as the blocks would.
 *
 * @param {Object}   registry Data registry.
 * @param {string}   kind     Entity kind.
 * @param {string}   name     Entity name.
 * @param {number[]} ids      Record IDs.
 * @param {Object}   query    Query the blocks read the records with, if any.
 * @return {Promise<void>} Resolves once every record has loaded or failed.
 */
async function loadRecords(
	registry: Registry,
	kind: string,
	name: string,
	ids: number[],
	query?: Query
): Promise< void > {
	const { getEntityRecord, getEntityRecords } = registry.resolveSelect(
		coreStore
	) as CoreResolvers;
	const args = query ? [ query ] : [];
	const { hasFinishedResolution, getCurrentUser } = registry.select(
		coreStore
	) as CoreSelectors;
	const unique = [ ...new Set( ids ) ];
	const wanted = unique.filter(
		( id ) =>
			! hasFinishedResolution( 'getEntityRecord', [
				kind,
				name,
				id,
				...args,
			] )
	);
	const { finishResolution, receiveEntityRecords, receiveUserPermission } =
		registry.dispatch( coreStore ) as CoreActions;

	const fetchAll = async (
		include: number[],
		context?: Query
	): Promise< EntityRecord[] > => {
		const batches: number[][] = [];
		for ( let start = 0; start < include.length; start += BATCH_SIZE ) {
			batches.push( include.slice( start, start + BATCH_SIZE ) );
		}

		const results = await Promise.all(
			batches.map( ( batch ) =>
				getEntityRecords( kind, name, {
					...context,
					include: batch,
					per_page: BATCH_SIZE,
				} ).catch( () => null )
			)
		);
		return results.flatMap( ( records ) => records ?? [] );
	};
	const without = ( from: number[], records: EntityRecord[] ) => {
		const loaded = new Set( records.map( ( { id } ) => id ) );
		return from.filter( ( id ) => ! loaded.has( id ) );
	};

	const editable = await fetchAll( wanted, query );
	let missing = without( wanted, editable );

	if ( ! query && missing.length ) {
		// The user's own record is left to its own request, which isn't
		// refused, so a public copy never stands in for it.
		const ownId = kind === 'root' ? getCurrentUser()?.id : undefined;
		const viewable = await fetchAll(
			missing.filter( ( id ) => id !== ownId ),
			{ context: 'view' }
		);

		if ( viewable.length ) {
			receiveEntityRecords( kind, name, viewable.map( withRawFields ) );
			viewable.forEach( ( { id } ) => {
				[
					'getEntityRecord',
					'getEditedEntityRecord',
					'getRawEntityRecord',
				].forEach( ( selector ) =>
					finishResolution( selector, [ kind, name, id ] )
				);
				receiveUserPermission(
					`update/${ kind }/${ name }/${ id }`,
					false
				);
				finishResolution( 'canUser', [ 'update', { kind, name, id } ] );
			} );
			missing = without( missing, viewable );
		}
	}

	editable.forEach( ( { id } ) =>
		finishResolution( 'getEntityRecord', [ kind, name, id, ...args ] )
	);
	await Promise.all(
		missing.map( ( id ) =>
			getEntityRecord( kind, name, id, ...args ).catch( () => undefined )
		)
	);

	// Core's author blocks read users through getUser(), which keeps its own
	// record of what has loaded, whoever loaded the user first.
	if ( kind === 'root' && name === 'user' ) {
		unique.forEach( ( id ) =>
			finishResolution( 'getUser', [ id, ...args ] )
		);
	}
}

export { loadRecords };
