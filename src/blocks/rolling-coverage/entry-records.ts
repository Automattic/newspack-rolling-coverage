/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';

/**
 * The most IDs one request asks for: the REST API's own limit for a page.
 */
const BATCH_SIZE = 100;

type Query = Record< string, unknown >;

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
	) => Promise< Array< { id: number } > | null >;
}

interface CoreSelectors {
	hasFinishedResolution: ( selector: string, args: unknown[] ) => boolean;
}

interface Registry {
	select: ( store: unknown ) => unknown;
	resolveSelect: ( store: unknown ) => unknown;
	dispatch: ( store: unknown ) => unknown;
}

/**
 * Loads records into the core store in one request, so the blocks that read
 * them one by one find them there. A record the batch leaves out, such as one
 * the user can't edit, is asked for on its own, as the blocks would.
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
	const { hasFinishedResolution } = registry.select(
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
	const found = new Set< number >();

	if ( wanted.length > 1 ) {
		const batches: number[][] = [];
		for ( let start = 0; start < wanted.length; start += BATCH_SIZE ) {
			batches.push( wanted.slice( start, start + BATCH_SIZE ) );
		}

		await Promise.all(
			batches.map( ( include ) =>
				getEntityRecords( kind, name, {
					...query,
					include,
					per_page: BATCH_SIZE,
				} )
					.then( ( records ) =>
						records?.forEach( ( { id } ) => found.add( id ) )
					)
					.catch( () => undefined )
			)
		);
	}

	const { finishResolution } = registry.dispatch( coreStore ) as {
		finishResolution: ( selector: string, args: unknown[] ) => void;
	};

	await Promise.all(
		wanted.map( ( id ) => {
			if ( found.has( id ) ) {
				finishResolution( 'getEntityRecord', [
					kind,
					name,
					id,
					...args,
				] );
				return undefined;
			}
			return getEntityRecord( kind, name, id, ...args ).catch(
				() => undefined
			);
		} )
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
