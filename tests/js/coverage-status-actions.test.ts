/**
 * A liveblog's status changes only from its row actions, so each status must
 * offer the moves out of it, each move must save the right status, and End
 * must wait for its confirmation.
 */
import apiFetch from '@wordpress/api-fetch';

import { getCoverageActions } from '../../src/admin/actions/coverage-actions';
import type {
	AdminConfig,
	ConfirmRequest,
	Coverage,
} from '../../src/admin/types';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve( {} ) ),
} ) );

const mockApiFetch = apiFetch as unknown as jest.Mock;

const STATUS_ACTIONS = [
	'pause-coverage',
	'resume-coverage',
	'end-coverage',
	'reopen-coverage',
];

const requestConfirm = jest.fn();

const statusActions = ( canManageTerms = true ) => {
	const config = {
		restBaseUrls: { restNamespace: '', coverages: '/coverages' },
		taxMeta: { statusKey: 'status' },
		capabilities: { canManageTerms },
		slack: { isConfigured: false },
	} as unknown as AdminConfig;
	const noop = () => {};

	return getCoverageActions(
		config,
		noop,
		noop,
		noop,
		noop,
		requestConfirm,
		noop
	).filter( ( action ) => STATUS_ACTIONS.includes( action.id ) );
};

const liveblog = ( status?: string ) =>
	( { id: 7, meta: { status } } ) as unknown as Coverage;

const offered = ( status?: string, canManageTerms = true ) =>
	statusActions( canManageTerms )
		.filter( ( action ) => action.isEligible?.( liveblog( status ) ) )
		.map( ( action ) => action.id );

const run = async ( id: string, status: string ) => {
	const action = statusActions().find( ( item ) => item.id === id ) as {
		callback: ( items: Coverage[] ) => unknown;
	};
	await action.callback( [ liveblog( status ) ] );
};

const savedStatuses = () =>
	mockApiFetch.mock.calls.map( ( [ request ] ) => [
		request.url,
		request.data.meta.status,
	] );

beforeEach( () => {
	mockApiFetch.mockClear();
	requestConfirm.mockClear();
} );

test.each( [
	[ 'active', [ 'pause-coverage', 'end-coverage' ] ],
	[ undefined, [ 'pause-coverage', 'end-coverage' ] ],
	[ 'paused', [ 'resume-coverage', 'end-coverage' ] ],
	[ 'archived', [ 'reopen-coverage' ] ],
	[ 'trash', [] ],
] )(
	'a liveblog with status %s offers the moves out of it',
	( status, expected ) => {
		expect( offered( status ) ).toEqual( expected );
	}
);

test( 'users who cannot manage liveblogs get no status actions', () => {
	expect( offered( 'active', false ) ).toEqual( [] );
} );

test.each( [
	[ 'pause-coverage', 'active', 'paused' ],
	[ 'resume-coverage', 'paused', 'active' ],
	[ 'reopen-coverage', 'archived', 'active' ],
] )( '%s saves its status', async ( id, from, saved ) => {
	await run( id, from );
	expect( savedStatuses() ).toEqual( [ [ '/coverages/7', saved ] ] );
} );

test( 'End saves nothing until it is confirmed', async () => {
	await run( 'end-coverage', 'active' );
	expect( savedStatuses() ).toEqual( [] );

	const request: ConfirmRequest = requestConfirm.mock.calls[ 0 ][ 0 ];
	await request.onConfirm();
	expect( savedStatuses() ).toEqual( [ [ '/coverages/7', 'archived' ] ] );
} );
