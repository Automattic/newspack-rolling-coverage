/**
 * The editor draws a button block in the elements and classes the site
 * renders it in, from the same cases the migration and the server are tested
 * with (`tests/fixtures/button-block-cases.json`).
 */
import './editor-config';

import { render } from '@testing-library/react';
import { parse, type Block } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { dispatch } from '@wordpress/data';
import { createElement } from '@wordpress/element';

import ButtonBlockEdit from '../../src/blocks/shared/button-block-edit';
import cases from '../fixtures/button-block-cases.json';
import { registerBlocks } from './layout-templates';

jest.mock( '@wordpress/block-editor', () => ( {
	...jest.requireActual( '@wordpress/block-editor' ),
	BlockControls: () => null,
	useBlockEditingMode: () => 'default',
	useBlockProps: ( props: Record< string, unknown > ) => props,
} ) );

beforeAll( registerBlocks );

/**
 * A case's Buttons element, the button's wrapper, and the button.
 *
 * @param {string} name The case.
 * @return {HTMLElement[]} The three elements.
 */
function drawCase( name: string ): HTMLElement[] {
	const item = cases.find( ( { name: caseName } ) => caseName === name );
	const [ { attributes } ] = parse( item?.current ?? '' ) as Block[];
	const { container } = render(
		createElement( ButtonBlockEdit, {
			attributes,
			setAttributes: () => {},
			label: 'Default',
		} )
	);
	const root = container.firstElementChild;

	expect( root ).toHaveClass( 'wp-block-button' );

	return [
		'.wp-block-buttons',
		'.wp-block-buttons > .wp-block-button',
		'.wp-block-button > .wp-block-button__link',
	].map( ( selector ) => {
		const element = root?.querySelector< HTMLElement >( selector );

		if ( ! element ) {
			throw new Error( `No ${ selector }.` );
		}

		return element;
	} );
}

test( 'an untouched button shows its text, at the start of the line', () => {
	const [ buttons, , button ] = drawCase( 'untouched Load More' );

	expect( button ).toHaveTextContent( 'Load more' );
	expect( buttons.className ).not.toContain( 'is-content-justification' );
} );

test( 'justification and margins are on the container', () => {
	const [ buttons, wrapper, button ] = drawCase(
		'justified right with margins'
	);

	expect( buttons ).toHaveClass( 'is-content-justification-right' );
	expect( buttons.style.marginBottom ).toBe( '10px' );
	expect( wrapper.style.marginBottom ).toBe( '' );
	expect( button.style.marginBottom ).toBe( '' );
} );

test( 'a percentage width takes the classes core sizes buttons by', () => {
	const [ , wrapper ] = drawCase( 'half width' );

	expect( wrapper ).toHaveClass(
		'has-custom-width',
		'wp-block-button__width',
		'wp-block-button__width-50'
	);
	expect(
		wrapper.style.getPropertyValue( '--wp--block-button--width' )
	).toBe( '50' );
} );

test( 'a fixed width is on the wrapper', () => {
	const [ , wrapper ] = drawCase( 'fixed width' );

	expect( wrapper ).toHaveClass( 'has-custom-width' );
	expect( wrapper ).not.toHaveClass( 'wp-block-button__width' );
	expect( wrapper.style.width ).toBe( '240px' );
} );

test( 'Outline takes the styles the site has for it on core Button', () => {
	const store = dispatch( coreStore ) as unknown as {
		receiveCurrentTheme: ( theme: { stylesheet: string } ) => void;
		receiveEntityRecords: (
			kind: string,
			name: string,
			records: { stylesheet: string }[]
		) => void;
		__experimentalReceiveThemeBaseGlobalStyles: (
			stylesheet: string,
			styles: Record< string, unknown >
		) => void;
	};

	store.receiveEntityRecords( 'root', 'theme', [ { stylesheet: 'theme' } ] );
	store.receiveCurrentTheme( { stylesheet: 'theme' } );
	store.__experimentalReceiveThemeBaseGlobalStyles( 'theme', {
		styles: {
			blocks: {
				'core/button': {
					variations: {
						outline: { spacing: { padding: { top: '11px' } } },
					},
				},
			},
		},
	} );

	const [ , wrapper, button ] = drawCase(
		'outline with a class and an anchor'
	);

	expect( wrapper ).toHaveClass( 'is-style-outline', 'my-class' );
	expect( button.style.paddingTop ).toBe( '11px' );
	expect( drawCase( 'untouched Load More' )[ 2 ].style.paddingTop ).toBe(
		''
	);
} );
