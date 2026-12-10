/**
 * Every layout swaps core's author name and avatar for newspack-plugin's
 * blocks while it registers them: each block keeps its ID and the settings
 * the Newspack block can store, and links to the author's archive only when
 * core's block did. A synced pattern and an avatar set to a chosen user stay
 * as they are.
 */
import './editor-config';

import {
	getBlockType,
	registerBlockType,
	unregisterBlockType,
} from '@wordpress/blocks';

import {
	hasConvertibleAuthorBlocks,
	newspackAuthorBlocksReplacement,
	withNewspackAuthorBlocks,
} from '../../src/blocks/rolling-coverage/newspack-author-blocks';
import {
	registerNewspackAuthorBlocks,
	unregisterNewspackAuthorBlocks,
} from './newspack-author-block-stubs';

type Block = {
	name: string;
	clientId: string;
	attributes: Record< string, unknown >;
	innerBlocks: Block[];
};

function block(
	name: string,
	clientId: string,
	attributes: Record< string, unknown > = {},
	innerBlocks: Block[] = []
): Block {
	return { name, clientId, attributes, innerBlocks };
}

describe( 'with Newspack author blocks registered', () => {
	beforeEach( () => registerNewspackAuthorBlocks() );
	afterEach( unregisterNewspackAuthorBlocks );

	test( 'an author name becomes a byline with no prefix, keeping its ID and the settings a byline stores', () => {
		const blocks = withNewspackAuthorBlocks( [
			block( 'core/post-author-name', 'name-1', {
				className: 'use-header-font',
				fontSize: 'small',
				style: { typography: { fontWeight: '700' } },
				textAlign: 'center',
				byline: 'By',
			} ),
		] );

		expect( blocks ).toEqual( [
			block( 'newspack/byline', 'name-1', {
				className: 'use-header-font',
				fontSize: 'small',
				style: { typography: { fontWeight: '700' } },
				prefix: '',
				linkToAuthorArchive: false,
			} ),
		] );
	} );

	test( "an avatar keeps its size and style, and drops what Newspack's avatar can't store", () => {
		const blocks = withNewspackAuthorBlocks( [
			block( 'core/avatar', 'avatar-1', {
				size: 40,
				style: { border: { radius: '50%' } },
				fontSize: 'small',
			} ),
		] );

		expect( blocks ).toEqual( [
			block( 'newspack/avatar', 'avatar-1', {
				size: 40,
				style: { border: { radius: '50%' } },
				linkToAuthorArchive: false,
			} ),
		] );
	} );

	test( "an avatar without a size keeps core's default rather than Newspack's", () => {
		registerBlockType(
			{
				apiVersion: 3,
				name: 'core/avatar',
				title: 'Avatar',
				category: 'theme',
				attributes: { size: { type: 'number', default: 96 } },
			},
			{ edit: () => null, save: () => null }
		);

		try {
			const [ avatar ] = withNewspackAuthorBlocks( [
				block( 'core/avatar', 'avatar' ),
			] );

			expect( avatar.name ).toBe( 'newspack/avatar' );
			expect( avatar.attributes.size ).toBe( 96 );
		} finally {
			unregisterBlockType( 'core/avatar' );
		}
	} );

	test.each( [
		[ 'core/post-author-name', 'newspack/byline' ],
		[ 'core/avatar', 'newspack/avatar' ],
	] )( 'a linked %s links to the author archive', ( from, to ) => {
		const [ converted ] = withNewspackAuthorBlocks( [
			block( from, 'linked', { isLink: true, linkTarget: '_blank' } ),
		] );

		expect( converted.name ).toBe( to );
		expect( converted.attributes.linkToAuthorArchive ).toBe( true );
		expect( converted.attributes ).not.toHaveProperty( 'isLink' );
		expect( converted.attributes ).not.toHaveProperty( 'linkTarget' );
	} );

	test.each( [
		[ 'core/post-author-name', { isLink: false } ],
		[ 'core/post-author-name', {} ],
		[ 'core/avatar', { isLink: false } ],
		[ 'core/avatar', {} ],
	] )( 'a %s with link setting %p stays unlinked', ( from, attributes ) => {
		const [ converted ] = withNewspackAuthorBlocks( [
			block( from, 'unlinked', attributes ),
		] );

		expect( converted.attributes.linkToAuthorArchive ).toBe( false );
		expect( converted.attributes ).not.toHaveProperty( 'isLink' );
	} );

	test( 'nested author blocks convert and other blocks stay as they are', () => {
		const date = block( 'core/post-date', 'date', { format: 'g:i a' } );
		const blocks = withNewspackAuthorBlocks( [
			block( 'core/group', 'outer', { tagName: 'div' }, [
				block( 'core/columns', 'columns', {}, [
					block( 'core/column', 'column', {}, [
						block( 'core/avatar', 'avatar', { size: 24 } ),
					] ),
					block( 'core/column', 'text', {}, [
						block( 'core/post-author-name', 'name' ),
						date,
					] ),
				] ),
			] ),
		] );

		expect( blocks ).toEqual( [
			block( 'core/group', 'outer', { tagName: 'div' }, [
				block( 'core/columns', 'columns', {}, [
					block( 'core/column', 'column', {}, [
						block( 'newspack/avatar', 'avatar', {
							size: 24,
							linkToAuthorArchive: false,
						} ),
					] ),
					block( 'core/column', 'text', {}, [
						block( 'newspack/byline', 'name', {
							prefix: '',
							linkToAuthorArchive: false,
						} ),
						date,
					] ),
				] ),
			] ),
		] );
		expect(
			blocks[ 0 ].innerBlocks[ 0 ].innerBlocks[ 1 ].innerBlocks[ 1 ]
		).toBe( date );
	} );

	test( "a synced pattern's blocks stay core's", () => {
		const pattern = block( 'core/block', 'pattern', { ref: 12 }, [
			block( 'core/avatar', 'pattern-avatar', { size: 24 } ),
			block( 'core/post-author-name', 'pattern-name' ),
		] );
		const layout = [ block( 'core/group', 'group', {}, [ pattern ] ) ];

		expect( hasConvertibleAuthorBlocks( layout ) ).toBe( false );
		expect( withNewspackAuthorBlocks( layout ) ).toBe( layout );
	} );

	test( "an avatar set to a chosen user stays core's", () => {
		const chosen = block( 'core/avatar', 'chosen', {
			userId: 7,
			size: 40,
		} );
		const layout = [ chosen, block( 'core/post-author-name', 'name' ) ];

		const blocks = withNewspackAuthorBlocks( layout );

		expect( blocks[ 0 ] ).toBe( chosen );
		expect( blocks[ 1 ].name ).toBe( 'newspack/byline' );
		expect( hasConvertibleAuthorBlocks( [ chosen ] ) ).toBe( false );
	} );

	test( 'the editor replaces a layout holding core author blocks, then leaves the result alone', () => {
		const layout = [
			block( 'core/group', 'group', {}, [
				block( 'core/avatar', 'avatar', { size: 24 } ),
				block( 'core/post-author-name', 'name' ),
			] ),
		];

		const replacement = newspackAuthorBlocksReplacement( layout );

		expect(
			replacement?.[ 0 ].innerBlocks.map( ( { name } ) => name )
		).toEqual( [ 'newspack/avatar', 'newspack/byline' ] );
		expect( replacement?.[ 0 ].clientId ).toBe( 'group' );
		expect(
			newspackAuthorBlocksReplacement( replacement ?? [] )
		).toBeNull();
	} );
} );

test( 'nothing converts when Newspack author blocks are not registered', () => {
	expect( getBlockType( 'newspack/byline' ) ).toBeUndefined();
	expect( getBlockType( 'newspack/avatar' ) ).toBeUndefined();

	const blocks = [
		block( 'core/group', 'group', {}, [
			block( 'core/avatar', 'avatar', { size: 24 } ),
			block( 'core/post-author-name', 'name', { isLink: true } ),
		] ),
	];

	expect( hasConvertibleAuthorBlocks( blocks ) ).toBe( false );
	expect( withNewspackAuthorBlocks( blocks ) ).toBe( blocks );
	expect( newspackAuthorBlocksReplacement( blocks ) ).toBeNull();
} );
