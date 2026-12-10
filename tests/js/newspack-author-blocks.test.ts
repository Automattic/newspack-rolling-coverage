/**
 * Layouts show the author blocks the site renders. Where it uses
 * newspack-plugin's, core's author name and avatar become Newspack's: each
 * block keeps its ID and the settings the Newspack block can store, and links
 * to the author's archive only when core's block did. Elsewhere, Newspack's
 * become core's again, linking as Newspack's did. A synced pattern and an
 * avatar set to a chosen user stay as they are.
 */
import './editor-config';

import { registerCoreBlocks } from '@wordpress/block-library';
import { parse } from '@wordpress/blocks';

import {
	siteAuthorBlocksReplacement,
	withCoreAuthorBlocks,
	withNewspackAuthorBlocks,
	withSiteAuthorBlocks,
} from '../../src/blocks/rolling-coverage/newspack-author-blocks';
import {
	registerNewspackAuthorBlocks,
	setUsesNewspackAuthorBlocks,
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

beforeAll( () => registerCoreBlocks() );

describe( 'where the site uses Newspack author blocks', () => {
	beforeEach( () => registerNewspackAuthorBlocks() );
	afterEach( unregisterNewspackAuthorBlocks );

	test( 'an author name becomes a byline with no prefix, keeping its ID, its text alignment and the settings a byline stores', () => {
		const [ byline ] = withSiteAuthorBlocks( [
			block( 'core/post-author-name', 'name-1', {
				className: 'use-header-font',
				fontSize: 'small',
				style: {
					typography: { fontWeight: '700', textAlign: 'center' },
				},
				byline: 'By',
			} ),
		] );

		expect( byline ).toEqual(
			block( 'newspack/byline', 'name-1', {
				className: 'use-header-font',
				fontSize: 'small',
				style: {
					typography: { fontWeight: '700', textAlign: 'center' },
					color: { text: 'currentColor' },
				},
				prefix: '',
				linkToAuthorArchive: false,
			} )
		);
	} );

	test.each( [
		[ 'a color preset', { textColor: 'primary' } ],
		[ 'a custom color', { style: { color: { text: '#123456' } } } ],
	] )(
		"an author name with %s keeps it rather than taking the entry's",
		( _label, color ) => {
			const [ byline ] = withSiteAuthorBlocks( [
				block( 'core/post-author-name', 'name', color ),
			] );

			expect( byline.attributes ).toMatchObject( color );
			expect( JSON.stringify( byline.attributes ) ).not.toContain(
				'currentColor'
			);
		}
	);

	test( "an avatar keeps its size and style, and drops what Newspack's avatar can't store", () => {
		const [ avatar ] = withSiteAuthorBlocks( [
			block( 'core/avatar', 'avatar-1', {
				size: 40,
				style: { border: { radius: '50%' } },
				fontSize: 'small',
			} ),
		] );

		expect( avatar ).toEqual(
			block( 'newspack/avatar', 'avatar-1', {
				size: 40,
				style: { border: { radius: '50%' } },
				className: 'is-style-overlapped',
				linkToAuthorArchive: false,
			} )
		);
	} );

	test.each( [
		[ 'no class', {}, 'is-style-overlapped' ],
		[
			'a class of its own',
			{ className: 'my-avatar' },
			'my-avatar is-style-overlapped',
		],
		[
			'a block style of its own',
			{ className: 'my-avatar is-style-rounded' },
			'my-avatar is-style-rounded',
		],
	] )(
		"an avatar with %s takes Newspack's Overlapped style only when it has no block style",
		( _label, attributes, className ) => {
			const [ avatar ] = withSiteAuthorBlocks( [
				block( 'core/avatar', 'avatar', { size: 24, ...attributes } ),
			] );

			expect( avatar.attributes.className ).toBe( className );
		}
	);

	test( "an avatar without a size keeps core's default rather than Newspack's", () => {
		const [ avatar ] = withSiteAuthorBlocks( [
			block( 'core/avatar', 'avatar' ),
		] );

		expect( avatar.name ).toBe( 'newspack/avatar' );
		expect( avatar.attributes.size ).toBe( 96 );
	} );

	test.each( [
		[ 'core/post-author-name', 'newspack/byline' ],
		[ 'core/avatar', 'newspack/avatar' ],
	] )( 'a linked %s links to the author archive', ( from, to ) => {
		const [ converted ] = withSiteAuthorBlocks( [
			block( from, 'linked', { isLink: true, linkTarget: '_blank' } ),
		] );

		expect( converted.name ).toBe( to );
		expect( converted.attributes.linkToAuthorArchive ).toBe( true );
		expect( converted.attributes ).not.toHaveProperty( 'isLink' );
		expect( converted.attributes ).not.toHaveProperty( 'linkTarget' );
	} );

	test( "a linked author name's link and hover keep the entry's color, unless it has colors of its own", () => {
		const [ linked, unlinked, own, ownHover ] = withSiteAuthorBlocks( [
			block( 'core/post-author-name', 'linked', { isLink: true } ),
			block( 'core/post-author-name', 'unlinked' ),
			block( 'core/post-author-name', 'own', {
				isLink: true,
				style: {
					elements: {
						link: { color: { text: 'var:preset|color|primary' } },
					},
				},
			} ),
			block( 'core/post-author-name', 'own-hover', {
				isLink: true,
				style: {
					elements: {
						link: { ':hover': { color: { text: '#000000' } } },
					},
				},
			} ),
		] );

		expect( linked.attributes.style ).toEqual( {
			color: { text: 'currentColor' },
			elements: {
				link: {
					color: { text: 'currentColor' },
					':hover': { color: { text: 'currentColor' } },
				},
			},
		} );
		expect( unlinked.attributes.style ).toEqual( {
			color: { text: 'currentColor' },
		} );
		expect( own.attributes.style ).toEqual( {
			color: { text: 'currentColor' },
			elements: {
				link: { color: { text: 'var:preset|color|primary' } },
			},
		} );
		expect( ownHover.attributes.style ).toEqual( {
			color: { text: 'currentColor' },
			elements: {
				link: {
					color: { text: 'currentColor' },
					':hover': { color: { text: '#000000' } },
				},
			},
		} );
	} );

	test.each( [
		[ 'core/post-author-name', { isLink: false } ],
		[ 'core/post-author-name', {} ],
		[ 'core/avatar', { isLink: false } ],
		[ 'core/avatar', {} ],
	] )( 'a %s with link setting %p stays unlinked', ( from, attributes ) => {
		const [ converted ] = withSiteAuthorBlocks( [
			block( from, 'unlinked', attributes ),
		] );

		expect( converted.attributes.linkToAuthorArchive ).toBe( false );
		expect( converted.attributes ).not.toHaveProperty( 'isLink' );
	} );

	test( 'nested author blocks convert and other blocks stay as they are', () => {
		const date = block( 'core/post-date', 'date', { format: 'g:i a' } );
		const blocks = withSiteAuthorBlocks( [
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
							className: 'is-style-overlapped',
							linkToAuthorArchive: false,
						} ),
					] ),
					block( 'core/column', 'text', {}, [
						block( 'newspack/byline', 'name', {
							prefix: '',
							style: { color: { text: 'currentColor' } },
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

		expect( withSiteAuthorBlocks( layout ) ).toBe( layout );
		expect( siteAuthorBlocksReplacement( layout ) ).toBeNull();
	} );

	test( "an avatar set to a chosen user stays core's", () => {
		const chosen = block( 'core/avatar', 'chosen', {
			userId: 7,
			size: 40,
		} );
		const layout = [ chosen, block( 'core/post-author-name', 'name' ) ];

		const blocks = withSiteAuthorBlocks( layout );

		expect( blocks[ 0 ] ).toBe( chosen );
		expect( blocks[ 1 ].name ).toBe( 'newspack/byline' );
		expect( siteAuthorBlocksReplacement( [ chosen ] ) ).toBeNull();
	} );

	test( 'the editor replaces a layout holding core author blocks, then leaves the result alone', () => {
		const layout = [
			block( 'core/group', 'group', {}, [
				block( 'core/avatar', 'avatar', { size: 24 } ),
				block( 'core/post-author-name', 'name' ),
			] ),
		];

		const replacement = siteAuthorBlocksReplacement( layout );

		expect(
			replacement?.[ 0 ].innerBlocks.map( ( { name } ) => name )
		).toEqual( [ 'newspack/avatar', 'newspack/byline' ] );
		expect( replacement?.[ 0 ].clientId ).toBe( 'group' );
		expect( siteAuthorBlocksReplacement( replacement ?? [] ) ).toBeNull();
	} );
} );

describe( "where the site doesn't use Newspack author blocks", () => {
	afterEach( unregisterNewspackAuthorBlocks );

	test( 'a newspack-plugin without the Byline update registers the blocks, and layouts leave both families as they are', () => {
		registerNewspackAuthorBlocks();
		setUsesNewspackAuthorBlocks( false );
		const name = block( 'core/post-author-name', 'name' );
		const avatar = block( 'core/avatar', 'avatar', { size: 24 } );
		const byline = block( 'newspack/byline', 'byline', { prefix: 'By' } );

		expect( withSiteAuthorBlocks( [ name, avatar ] ) ).toEqual( [
			name,
			avatar,
		] );
		expect( withSiteAuthorBlocks( [ byline ] ) ).toEqual( [ byline ] );
		expect( withNewspackAuthorBlocks( [ name, avatar ] ) ).toEqual( [
			name,
			avatar,
		] );
		expect( siteAuthorBlocksReplacement( [ name, byline ] ) ).toBeNull();
	} );

	test( "without newspack-plugin, a Newspack byline goes back to core's", () => {
		expect(
			withSiteAuthorBlocks( [
				block( 'newspack/byline', 'byline', { prefix: '' } ),
			] )[ 0 ].name
		).toBe( 'core/post-author-name' );
	} );

	test( "a saved byline the editor can't load becomes core's author name, linked as Newspack's byline links by default", () => {
		const [ missing ] = parse(
			'<!-- wp:newspack/byline {"prefix":"","fontSize":"small","style":{"typography":{"textAlign":"right"}}} /-->'
		);

		expect( missing.name ).toBe( 'core/missing' );

		const [ name ] = withSiteAuthorBlocks( [ missing ] );

		expect( name.name ).toBe( 'core/post-author-name' );
		expect( name.clientId ).toBe( missing.clientId );
		expect( name.attributes ).toEqual( {
			isLink: true,
			linkTarget: '_self',
			fontSize: 'small',
			style: { typography: { textAlign: 'right' } },
		} );
	} );

	test( "a byline goes back to core without the entry's text color the swap gave it, keeping a color of its own", () => {
		const [ inherited, own ] = withSiteAuthorBlocks(
			parse(
				'<!-- wp:newspack/byline {"prefix":"","style":{"color":{"text":"currentColor"},"typography":{"fontWeight":"700"}}} /--><!-- wp:newspack/byline {"prefix":"","style":{"color":{"text":"#123456"}}} /-->'
			)
		);

		expect( inherited.attributes.style ).toEqual( {
			typography: { fontWeight: '700' },
		} );
		expect( own.attributes.style ).toEqual( {
			color: { text: '#123456' },
		} );
	} );

	test( 'a byline goes back to core without the link and hover colors the swap gave it, keeping the rest of its link style', () => {
		const [ inherited, own ] = withSiteAuthorBlocks(
			parse(
				'<!-- wp:newspack/byline {"prefix":"","linkToAuthorArchive":true,"style":{"color":{"text":"currentColor"},"elements":{"link":{"color":{"text":"currentColor"},":hover":{"color":{"text":"#000000"}}}}}} /--><!-- wp:newspack/byline {"prefix":"","linkToAuthorArchive":true,"style":{"elements":{"link":{"color":{"text":"currentColor"},":hover":{"color":{"text":"currentColor"}}}}}} /-->'
			)
		);

		expect( inherited.attributes.isLink ).toBe( true );
		expect( inherited.attributes.style ).toEqual( {
			elements: { link: { ':hover': { color: { text: '#000000' } } } },
		} );
		expect( own.attributes ).not.toHaveProperty( 'style' );
	} );

	test( "a saved avatar without a size becomes core's avatar at Newspack's default size, unlinked as Newspack's avatar is by default", () => {
		const [ avatar ] = withSiteAuthorBlocks(
			parse(
				'<!-- wp:newspack/avatar {"style":{"border":{"radius":"50%"}}} /-->'
			)
		);

		expect( avatar.name ).toBe( 'core/avatar' );
		expect( avatar.attributes ).toEqual( {
			size: 48,
			isLink: false,
			linkTarget: '_self',
			style: { border: { radius: '50%' } },
		} );
	} );

	test( 'an avatar goes back to core without the Overlapped style, keeping its other classes', () => {
		const [ styled, classed ] = withSiteAuthorBlocks(
			parse(
				'<!-- wp:newspack/avatar {"size":24,"className":"is-style-overlapped"} /--><!-- wp:newspack/avatar {"size":24,"className":"my-avatar is-style-overlapped"} /-->'
			)
		);

		expect( styled.name ).toBe( 'core/avatar' );
		expect( styled.attributes ).not.toHaveProperty( 'className' );
		expect( classed.attributes.className ).toBe( 'my-avatar' );
	} );

	test.each( [
		[ 'newspack/byline', false ],
		[ 'newspack/avatar', true ],
	] )(
		'a %s set to link %p keeps that setting',
		( from, linkToAuthorArchive ) => {
			const [ converted ] = withCoreAuthorBlocks(
				parse(
					`<!-- wp:${ from } ${ JSON.stringify( {
						linkToAuthorArchive,
						size: 32,
					} ) } /-->`
				)
			);

			expect( converted.attributes.isLink ).toBe( linkToAuthorArchive );
			expect( converted.attributes ).not.toHaveProperty(
				'linkToAuthorArchive'
			);
		}
	);

	test( 'the editor replaces a layout holding Newspack author blocks, then leaves the result alone', () => {
		const layout = parse(
			'<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack/avatar {"size":24} /--><!-- wp:newspack/byline {"prefix":""} /--></div><!-- /wp:group -->'
		);

		const replacement = siteAuthorBlocksReplacement( layout );

		expect(
			replacement?.[ 0 ].innerBlocks.map( ( { name } ) => name )
		).toEqual( [ 'core/avatar', 'core/post-author-name' ] );
		expect( siteAuthorBlocksReplacement( replacement ?? [] ) ).toBeNull();
	} );

	test( "core's author blocks stay as they are", () => {
		const blocks = [
			block( 'core/group', 'group', {}, [
				block( 'core/avatar', 'avatar', { size: 24 } ),
				block( 'core/post-author-name', 'name', { isLink: true } ),
			] ),
		];

		expect( withSiteAuthorBlocks( blocks ) ).toBe( blocks );
		expect( siteAuthorBlocksReplacement( blocks ) ).toBeNull();
	} );
} );
