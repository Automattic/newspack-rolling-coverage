/**
 * The editor preview loads a page of entries, and their authors, in one
 * request each. The blocks then read every record on its own, so each one
 * must count as loaded, and one the batch leaves out must still be asked for.
 */
import { loadRecords } from '../../src/blocks/rolling-coverage/entry-records';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

type Query = { include: number[]; context?: string };

const setUp = ( {
	batch = async ( { include }: Query ): Promise< object[] | null > =>
		include.map( ( id ) => ( { id } ) ),
	loaded = [] as number[],
} = {} ) => {
	const getEntityRecords = jest.fn(
		( _kind: string, _name: string, query: Query ) => batch( query )
	);
	const getEntityRecord = jest.fn( () => Promise.resolve( {} ) );
	const finishResolution = jest.fn();
	const receiveEntityRecords = jest.fn();
	const registry = {
		select: () => ( {
			hasFinishedResolution: ( _selector: string, args: unknown[] ) =>
				loaded.includes( args[ 2 ] as number ),
		} ),
		resolveSelect: () => ( { getEntityRecord, getEntityRecords } ),
		dispatch: () => ( {
			finishResolution,
			receiveEntityRecords,
		} ),
	};

	return {
		registry,
		getEntityRecords,
		getEntityRecord,
		finishResolution,
		receiveEntityRecords,
	};
};

const requestedIds = ( mock: jest.Mock ) =>
	mock.mock.calls.map( ( call ) => call[ 2 ].include );

test( 'records load in one request and count as loaded', async () => {
	const { registry, getEntityRecords, getEntityRecord, finishResolution } =
		setUp();

	await loadRecords( registry, 'postType', 'entry', [ 1, 2, 2, 3 ] );

	expect( requestedIds( getEntityRecords ) ).toEqual( [ [ 1, 2, 3 ] ] );
	expect( getEntityRecord ).not.toHaveBeenCalled();
	expect( finishResolution ).toHaveBeenCalledWith( 'getEntityRecord', [
		'postType',
		'entry',
		3,
	] );
} );

test( 'a record the batch leaves out is asked for on its own', async () => {
	const { registry, getEntityRecord } = setUp( {
		batch: async ( { context } ) =>
			context === 'view' ? [] : [ { id: 1 } ],
	} );

	await loadRecords( registry, 'postType', 'entry', [ 1, 2 ] );

	expect( getEntityRecord.mock.calls ).toEqual( [
		[ 'postType', 'entry', 2 ],
	] );
} );

const viewed = ( id: number, allow: string[], fields = {} ) => ( {
	id,
	_links: { self: [ { targetHints: { allow } } ] },
	...fields,
} );

test( 'an entry the user cannot edit is stored as anyone can view it', async () => {
	const { registry, getEntityRecord, receiveEntityRecords } = setUp( {
		batch: async ( { include, context } ) =>
			context === 'view'
				? include.map( ( id ) =>
						viewed( id, [ 'GET' ], {
							title: { rendered: 'Bridge closed' },
							content: {
								rendered:
									'<p>Closed &amp;<br>quiet.</p><p>Detour.</p>',
							},
						} )
					)
				: [ { id: 1 } ],
	} );

	await loadRecords( registry, 'postType', 'entry', [ 1, 2 ] );

	const [ , , [ stored ] ] = receiveEntityRecords.mock.calls[ 0 ];
	expect( stored.id ).toBe( 2 );
	expect( stored.title.raw ).toBe( 'Bridge closed' );
	expect( stored.excerpt ).toEqual( {
		raw: 'Closed & quiet. Detour.',
		rendered: '<p>Closed &amp; quiet. Detour.</p>',
		protected: false,
	} );
	expect( getEntityRecord ).not.toHaveBeenCalled();
} );

test( 'a public copy carries the co-authors REST leaves out of it', async () => {
	const { registry, receiveEntityRecords } = setUp( {
		batch: async ( { include, context } ) =>
			context === 'view'
				? include.map( ( id ) => viewed( id, [ 'GET' ] ) )
				: [],
	} );
	const authors = [ { display_name: 'Ada' }, { display_name: 'Grace' } ];

	await loadRecords(
		registry,
		'postType',
		'entry',
		[ 2 ],
		undefined,
		() => ( {
			newspack_author_info: authors,
		} )
	);

	const [ , , [ stored ] ] = receiveEntityRecords.mock.calls[ 0 ];
	expect( stored.newspack_author_info ).toEqual( authors );
} );

test( 'a password-protected entry gets no excerpt', async () => {
	const { registry, receiveEntityRecords } = setUp( {
		batch: async ( { include, context } ) =>
			context === 'view'
				? include.map( ( id ) =>
						viewed( id, [ 'GET' ], {
							content: { rendered: '', protected: true },
						} )
					)
				: [],
	} );

	await loadRecords( registry, 'postType', 'entry', [ 2 ] );

	const [ , , [ stored ] ] = receiveEntityRecords.mock.calls[ 0 ];
	expect( stored.excerpt ).toBeUndefined();
} );

test( 'a failed request never swaps an editable entry for its public copy', async () => {
	const { registry, getEntityRecord, receiveEntityRecords } = setUp( {
		batch: async ( { include, context } ) =>
			context === 'view'
				? include.map( ( id ) => viewed( id, [ 'GET', 'PUT' ] ) )
				: null,
	} );

	await loadRecords( registry, 'postType', 'entry', [ 2 ] );

	expect( receiveEntityRecords ).not.toHaveBeenCalled();
	expect( getEntityRecord.mock.calls ).toEqual( [
		[ 'postType', 'entry', 2 ],
	] );
} );

test( 'a refused batch falls back to one request per record', async () => {
	const { registry, getEntityRecord } = setUp( {
		batch: () => Promise.reject( new Error( 'Forbidden' ) ),
	} );

	await loadRecords( registry, 'root', 'user', [ 1, 2 ], {
		context: 'view',
	} );

	expect( getEntityRecord.mock.calls ).toEqual( [
		[ 'root', 'user', 1, { context: 'view' } ],
		[ 'root', 'user', 2, { context: 'view' } ],
	] );
} );

test( 'records already in the store are not requested again', async () => {
	const { registry, getEntityRecords } = setUp( { loaded: [ 1 ] } );

	await loadRecords( registry, 'postType', 'entry', [ 1, 2, 3 ] );

	expect( requestedIds( getEntityRecords ) ).toEqual( [ [ 2, 3 ] ] );
} );

test( 'every user counts as loaded for the author blocks, already loaded or not', async () => {
	const { registry, finishResolution } = setUp( { loaded: [ 1 ] } );

	await loadRecords( registry, 'root', 'user', [ 1, 2, 3 ], {
		context: 'view',
	} );

	const markedForGetUser = finishResolution.mock.calls
		.filter( ( [ selector ] ) => selector === 'getUser' )
		.map( ( [ , args ] ) => args );
	expect( markedForGetUser ).toEqual( [
		[ 1, { context: 'view' } ],
		[ 2, { context: 'view' } ],
		[ 3, { context: 'view' } ],
	] );
} );

test( 'more than 100 records split into requests the REST API accepts', async () => {
	const { registry, getEntityRecords } = setUp();

	await loadRecords(
		registry,
		'postType',
		'entry',
		Array.from( { length: 102 }, ( _, index ) => index + 1 )
	);

	expect(
		requestedIds( getEntityRecords ).map( ( ids ) => ids.length )
	).toEqual( [ 100, 2 ] );
} );
