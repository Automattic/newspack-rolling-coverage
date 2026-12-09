/**
 * Reassign sets one author on every entry picked. Where Co-Authors Plus
 * sets an entry's authors, that would replace a shared byline, so the
 * entries list must not offer it there.
 */
import { getEntryActions } from '../../src/admin/actions/entry-actions';
import type { AdminConfig, Entry } from '../../src/admin/types';

const entry = { id: 1, status: 'publish', canEdit: true } as unknown as Entry;

const reassignIsOffered = ( hasCoauthorsPlus: boolean ) => {
	const config = {
		hasCoauthorsPlus,
		capabilities: { canEditEntries: true },
	} as unknown as AdminConfig;
	const noop = () => {};
	const reassign = getEntryActions(
		config,
		noop,
		noop as never,
		noop,
		noop
	).find( ( action ) => action.id === 'reassign' );

	return Boolean( reassign?.isEligible?.( entry ) );
};

describe( 'Reassign', () => {
	it( 'is offered for an entry the user can edit', () => {
		expect( reassignIsOffered( false ) ).toBe( true );
	} );

	it( 'is not offered where Co-Authors Plus sets the authors', () => {
		expect( reassignIsOffered( true ) ).toBe( false );
	} );
} );
