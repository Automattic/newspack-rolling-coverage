/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { escapeHTML } from '@wordpress/escape-html';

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
}

interface CoreActions {
	finishResolution: ( selector: string, args: unknown[] ) => void;
	receiveEntityRecords: (
		kind: string,
		name: string,
		records: EntityRecord[]
	) => void;
}

interface Registry {
	select: ( store: unknown ) => unknown;
	resolveSelect: ( store: unknown ) => unknown;
	dispatch: ( store: unknown ) => unknown;
}

/**
 * Whether WordPress says the user can't edit a record. A record it says
 * nothing about counts as editable, so it is asked for on its own instead.
 *
 * @param {Object} record The record, with the links REST sends.
 * @return {boolean} Whether editing is refused.
 */
function isReadOnly( record: EntityRecord ): boolean {
	const links = record._links as
		{ self?: { targetHints?: { allow?: string[] } }[] } | undefined;
	const allow = links?.self?.[ 0 ]?.targetHints?.allow;

	return Boolean(
		allow && ! allow.some( ( method ) => /^(PUT|PATCH)$/.test( method ) )
	);
}

/**
 * A record read in the view context, shaped as the blocks expect of one they
 * read for editing: with raw values, which the public text stands in for, and
 * for an entry the excerpt that only the edit context generates.
 *
 * @param {Object} record The record.
 * @return {Object} The record for the store.
 */
function asStored( record: EntityRecord ): EntityRecord {
	const stored = Object.fromEntries(
		Object.entries( record ).map( ( [ key, value ] ) => {
			const rendered = ( value as { rendered?: string } | null )
				?.rendered;
			return typeof rendered === 'string'
				? [ key, { raw: rendered, ...( value as object ) } ]
				: [ key, value ];
		} )
	) as EntityRecord;
	const content = record.content as { rendered?: string } | undefined;

	if ( content?.rendered && ! stored.excerpt ) {
		// Breaks and closing tags become spaces, so the words on either side
		// don't run together.
		const spaced = content.rendered.replace(
			/<br\b[^>]*>|<\/(p|li|h[1-6]|div|figcaption|blockquote|pre|td|th)>/gi,
			'$& '
		);
		const words = (
			new window.DOMParser().parseFromString( spaced, 'text/html' ).body
				.textContent ?? ''
		)
			.replace( /\s+/g, ' ' )
			.trim();
		stored.excerpt = {
			raw: words,
			rendered: `<p>${ escapeHTML( words ) }</p>`,
			protected: false,
		};
	}

	return stored;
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
 * @param {Function} extra    Fields to add to a public copy, by record ID, that REST only gives editors.
 * @return {Promise<void>} Resolves once every record has loaded or failed.
 */
async function loadRecords(
	registry: Registry,
	kind: string,
	name: string,
	ids: number[],
	query?: Query,
	extra: ( id: number ) => object = () => ( {} )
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
	const { finishResolution, receiveEntityRecords } = registry.dispatch(
		coreStore
	) as CoreActions;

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
		// A record can be missing because the request failed, so only those
		// WordPress says are read-only take their public copy.
		const viewable = (
			await fetchAll( missing, { context: 'view' } )
		).filter( isReadOnly );

		if ( viewable.length ) {
			receiveEntityRecords(
				kind,
				name,
				viewable.map( ( record ) => ( {
					...asStored( record ),
					...extra( record.id ),
				} ) )
			);
			viewable.forEach( ( { id } ) =>
				[
					'getEntityRecord',
					'getEditedEntityRecord',
					'getRawEntityRecord',
				].forEach( ( selector ) =>
					finishResolution( selector, [ kind, name, id ] )
				)
			);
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
