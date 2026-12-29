/**
 * A refresh rebuilds the entry fields, which remounts their cells, so a list of
 * names the reader opened has to stay open.
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { createElement } from '@wordpress/element';

import { getEntryFields } from '../../src/admin/fields/entries';
import type { AdminConfig, Entry } from '../../src/admin/types';

const entry = {
	id: 7,
	_embedded: {
		'wp:term': [
			[ 'News', 'Sport', 'News', 'Weather' ].map( ( name, index ) => ( {
				id: index + 1,
				name,
				taxonomy: 'category',
			} ) ),
		],
	},
} as unknown as Entry;

/**
 * The Categories cell, from a fresh set of fields.
 *
 * @param {Set<string>} expanded The cells the reader has opened.
 * @return {Element} The cell.
 */
function categoriesCell( expanded: Set< string > ) {
	const field = getEntryFields(
		{} as AdminConfig,
		[],
		undefined,
		expanded
	).find( ( { id } ) => id === 'categories' );
	const Cell = field?.render as ( props: { item: Entry } ) => JSX.Element;

	return createElement( Cell, { item: entry } );
}

test( 'an opened list of categories stays open when the fields are rebuilt', () => {
	const expanded = new Set< string >();
	const { rerender } = render( categoriesCell( expanded ) );
	expect( screen.queryByText( 'Weather' ) ).toBeNull();

	fireEvent.click( screen.getByRole( 'button', { name: 'Show 2 more' } ) );
	rerender( categoriesCell( expanded ) );

	expect( screen.getByText( 'Weather' ) ).toBeTruthy();
	expect( screen.getByRole( 'button', { name: 'Show less' } ) ).toBeTruthy();
} );
