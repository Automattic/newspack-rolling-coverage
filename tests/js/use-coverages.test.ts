/**
 * A refresh of All Liveblogs keeps the loaded rows on screen until the new
 * ones arrive. Without them the rows unmount, and keyboard focus is lost each
 * time a row action changes a liveblog.
 */
import { renderHook } from '@testing-library/react';
import { useEntityRecords } from '@wordpress/core-data';

import { useCoverages } from '../../src/admin/hooks/useCoverages';

jest.mock( '@wordpress/core-data', () => ( { useEntityRecords: jest.fn() } ) );
jest.mock( '../../src/admin/hooks/useAdminContext', () => ( {
	useAdminContext: () => ( {
		taxonomy: 'rolling_coverage',
		capabilities: { canManageTerms: true },
	} ),
} ) );

const mockUseEntityRecords = useEntityRecords as unknown as jest.Mock;
const loaded = [ { id: 7, name: 'Storm' } ];

const respond = ( records: object[] | null, hasResolved: boolean ) =>
	mockUseEntityRecords.mockReturnValue( {
		records,
		hasResolved,
		isResolving: ! hasResolved,
	} );

const renderLoadedList = () => {
	respond( loaded, true );
	return renderHook( ( { refreshKey } ) => useCoverages( { refreshKey } ), {
		initialProps: { refreshKey: 0 },
	} );
};

test( 'the loaded rows stay while a refresh is under way', () => {
	const { result, rerender } = renderLoadedList();

	respond( null, false );
	rerender( { refreshKey: 1 } );

	expect( result.current.records ).toEqual( loaded );
	expect( result.current.error ).toBeNull();
} );

test( 'a failed refresh shows its error instead of the old rows', () => {
	const { result, rerender } = renderLoadedList();

	respond( null, true );
	rerender( { refreshKey: 1 } );

	expect( result.current.records ).toBeNull();
	expect( result.current.error ).not.toBeNull();
} );
