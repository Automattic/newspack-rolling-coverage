/**
 * A liveblog's status changes from its row actions, so each status must offer
 * the moves out of it and none it is already in.
 */
import { getCoverageActions } from '../../src/admin/actions/coverage-actions';
import type { AdminConfig, Coverage } from '../../src/admin/types';

const STATUS_ACTIONS = [
	'pause-coverage',
	'resume-coverage',
	'end-coverage',
	'reopen-coverage',
];

const offered = ( status: string | undefined, canManageTerms = true ) => {
	const config = {
		restBaseUrls: { restNamespace: '', coverages: '' },
		taxMeta: { statusKey: 'status' },
		capabilities: { canManageTerms },
		slack: { isConfigured: false },
	} as unknown as AdminConfig;
	const noop = () => {};
	const coverage = { id: 1, meta: { status } } as unknown as Coverage;

	return getCoverageActions( config, noop, noop, noop, noop, noop, noop )
		.filter(
			( action ) =>
				STATUS_ACTIONS.includes( action.id ) &&
				action.isEligible?.( coverage )
		)
		.map( ( action ) => action.id );
};

describe( 'Liveblog status actions', () => {
	it.each( [
		[ 'active', [ 'pause-coverage', 'end-coverage' ] ],
		[ undefined, [ 'pause-coverage', 'end-coverage' ] ],
		[ 'paused', [ 'resume-coverage', 'end-coverage' ] ],
		[ 'archived', [ 'reopen-coverage' ] ],
		[ 'trash', [] ],
	] )( 'offers the right moves from %s', ( status, expected ) => {
		expect( offered( status ) ).toEqual( expected );
	} );

	it( 'offers none to users who cannot manage liveblogs', () => {
		expect( offered( 'active', false ) ).toEqual( [] );
	} );
} );
