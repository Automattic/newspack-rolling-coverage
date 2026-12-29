/**
 * A button block saved as a locked core Buttons > Button loads as the single
 * block it is now, with everything set on it, and with nothing to mark the
 * post as changed. `tests/test-button-block.php` renders the same cases
 * (`tests/fixtures/button-block-cases.json`) and checks that the HTML stays
 * as it was.
 */
import './editor-config';

import { registerCoreBlocks } from '@wordpress/block-library';
import { getBlockType, parse, serialize } from '@wordpress/blocks';

import cases from '../fixtures/button-block-cases.json';

// Both reach packages Jest can't transform, and loading a block doesn't use them.
jest.mock( '@wordpress/editor', () => ( {} ) );
jest.mock( '../../src/blocks/shared/coverage-choice', () => () => null );

const BLOCKS = [ 'coverage-follow', 'check-updates', 'load-more' ];
const PREFIX = 'newspack-rolling-coverage/';

beforeAll( () => {
	registerCoreBlocks();
	require( '../../src/blocks/coverage-follow' );
	require( '../../src/blocks/check-updates' );
	require( '../../src/blocks/load-more' );
} );

const saved = (
	slug: string,
	buttons: Record< string, unknown >,
	button: Record< string, unknown >,
	own: Record< string, unknown > = {}
) =>
	`<!-- wp:${ PREFIX }${ slug } ${ JSON.stringify( own ) } -->
<!-- wp:buttons ${ JSON.stringify( buttons ) } -->
<div class="wp-block-buttons"><!-- wp:button ${ JSON.stringify( {
		tagName: 'button',
		...button,
	} ) } -->
<div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button">Press</button></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
<!-- /wp:${ PREFIX }${ slug } -->`;

const attributesOf = ( markup: string ) => {
	const [ block ] = parse( markup );

	expect( block.isValid ).toBe( true );
	expect( block.innerBlocks ).toEqual( [] );

	return block.attributes as Record< string, unknown >;
};

test.each( cases.map( ( item ) => [ item.name, item ] as const ) )(
	'%s loads as the single block',
	( _name, item ) => {
		const [ block, ...others ] = parse( item.saved );

		expect( others ).toEqual( [] );
		expect( block.isValid ).toBe( true );
		expect( block.innerBlocks ).toEqual( [] );
		expect( serialize( block ) ).toBe( item.current );
	}
);

test.each( cases.map( ( item ) => [ item.name, item ] as const ) )(
	'%s loads as it was saved once it is the single block',
	( _name, item ) => {
		const [ block ] = parse( item.current );

		expect( block.isValid ).toBe( true );
		expect( serialize( block ) ).toBe( item.current );
	}
);

test.each( BLOCKS )( '%s keeps dark colors', ( slug ) => {
	const newspackDark = { text: '#ffffff', background: '#000000' };

	expect( getBlockType( PREFIX + slug )?.supports ).toMatchObject( {
		newspackDarkColors: 'button',
	} );

	(
		getBlockType( 'core/button' )?.attributes as Record< string, unknown >
	 ).newspackDark = { type: 'object' };

	expect(
		attributesOf( saved( slug, {}, { newspackDark } ) ).newspackDark
	).toEqual( newspackDark );
} );

test( 'the block keeps its own settings', () => {
	expect(
		attributesOf(
			saved(
				'coverage-follow',
				{},
				{},
				{
					coverageId: 12,
					lock: { move: true },
					metadata: { name: 'Mine' },
				}
			)
		)
	).toMatchObject( {
		coverageId: 12,
		lock: { move: true },
		metadata: { name: 'Mine' },
	} );
} );

test( 'names, notes and hidden screen sizes move to the block', () => {
	expect(
		attributesOf(
			saved(
				'check-updates',
				{
					metadata: {
						name: 'Check for Updates',
						blockVisibility: { viewport: { mobile: false } },
					},
				},
				{
					metadata: {
						name: 'Refresh',
						noteId: 7,
						blockVisibility: {
							viewport: { tablet: false, desktop: true },
						},
					},
				}
			)
		).metadata
	).toEqual( {
		name: 'Refresh',
		noteId: 7,
		blockVisibility: { viewport: { mobile: false, tablet: false } },
	} );
} );

test( 'a button hidden everywhere stays hidden', () => {
	expect(
		attributesOf(
			saved( 'load-more', {}, { metadata: { blockVisibility: false } } )
		).metadata
	).toEqual( { blockVisibility: false } );
} );

test( 'a setting the block does not have is kept for the button', () => {
	(
		getBlockType( 'core/button' )?.attributes as Record< string, unknown >
	 ).fromAnotherPlugin = { type: 'string' };

	expect(
		attributesOf( saved( 'load-more', {}, { fromAnotherPlugin: 'yes' } ) )
	).toMatchObject( { buttonAttributes: { fromAnotherPlugin: 'yes' } } );
} );

test( 'a block whose button was deleted gets its default button', () => {
	expect(
		serialize(
			parse(
				`<!-- wp:${ PREFIX }load-more --><!-- wp:buttons --><div class="wp-block-buttons"></div><!-- /wp:buttons --><!-- /wp:${ PREFIX }load-more -->`
			)
		)
	).toBe( `<!-- wp:${ PREFIX }load-more /-->` );
} );

test( 'the three blocks share one set of button settings', () => {
	const [ first, ...others ] = BLOCKS.map( ( slug ) => {
		const {
			attributes: { coverageId, ...attributes },
			supports: { className, ...supports },
			styles,
		} = require( `../../src/blocks/${ slug }/block.json` );

		return { attributes, supports, styles };
	} );

	others.forEach( ( other ) => expect( other ).toEqual( first ) );
} );
