/**
 * The editor preview loads a page of entries, and their authors, in one
 * request each. The blocks then read every record on its own, so each one
 * must count as loaded, and one the batch leaves out must still be asked for.
 */
import { loadRecords } from '../../src/blocks/rolling-coverage/entry-records';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

const setUp = ( {
	batch = async ( ids: number[] ) => ids.map( ( id ) => ( { id } ) ),
	loaded = [] as number[],
} = {} ) => {
	const getEntityRecords = jest.fn(
		( _kind: string, _name: string, query: { include: number[] } ) =>
			batch( query.include )
	);
	const getEntityRecord = jest.fn( () => Promise.resolve( {} ) );
	const finishResolution = jest.fn();
	const registry = {
		select: () => ( {
			hasFinishedResolution: ( _selector: string, args: unknown[] ) =>
				loaded.includes( args[ 2 ] as number ),
		} ),
		resolveSelect: () => ( { getEntityRecord, getEntityRecords } ),
		dispatch: () => ( { finishResolution } ),
	};

	return { registry, getEntityRecords, getEntityRecord, finishResolution };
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
		batch: async () => [ { id: 1 } ],
	} );

	await loadRecords( registry, 'postType', 'entry', [ 1, 2 ] );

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
