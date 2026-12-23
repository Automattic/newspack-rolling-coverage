/**
 * The server's copies of the built-in layouts, `includes/blocks/layouts/`,
 * match the templates the editor builds the layouts from. When a template
 * changes, `npm run build:layouts` writes them again.
 *
 * What the editor takes from the site is written as a token, which
 * `Layout_Templates` fills in for the site the layout renders on:
 *
 * - `{{i18n:Text}}`: a word or phrase the editor translates.
 * - `{{all_updates}}`: the link to the coverage page, in the site's name for
 *   entries.
 * - `{{time_format}}`: the site's time format.
 * - `{{date_format}}`: the site's date format.
 * - `{{muted_color}}`: the theme's muted text color, or none.
 * - `{{font_size:preferred|fallback}}`: the theme's font size preset.
 */
import './editor-config';

import { parse } from '@wordpress/block-serialization-default-parser';
import { getBlockType } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';
import * as fs from 'fs';
import * as path from 'path';

import { getBuiltInLayouts } from '../../src/blocks/rolling-coverage/layouts';
import {
	ACCENT,
	ACCENT_TINT,
	BREAKOUT_BOX_CLASS,
	PINNED_BACKGROUND,
	isBreakoutEntry,
	isNewLabel,
	isPinnedCard,
	isRegularEntry,
} from '../../src/blocks/rolling-coverage/template';
import type { TemplateItem } from '../../src/blocks/rolling-coverage/types';
import {
	registerBlocks,
	serializeLayouts,
	TEMPLATES_DIR,
} from './layout-templates';
import {
	NEWSPACK_AUTHOR_BLOCK_NAMES,
	registerNewspackAuthorBlocks,
	unregisterNewspackAuthorBlocks,
} from './newspack-author-block-stubs';

const MUTED_SENTINEL = 'rc-token-muted';

const mockFontSizes: string[] = [];

jest.mock( '../../src/blocks/shared/muted-color', () => ( {
	...jest.requireActual( '../../src/blocks/shared/muted-color' ),
	mutedTextColor: () => 'rc-token-muted',
} ) );

jest.mock( '../../src/blocks/shared/theme-font-size', () => ( {
	themeFontSize: (
		_sizes: string[],
		preferred: string,
		fallback: string
	) => {
		const pair = `${ preferred }|${ fallback }`;

		if ( ! mockFontSizes.includes( pair ) ) {
			mockFontSizes.push( pair );
		}

		return `rc-token-size-${ mockFontSizes.indexOf( pair ) }`;
	},
} ) );

/**
 * The texts the link to the coverage page starts with, without and with the
 * site's name for entries (`allUpdatesText()` in `template.ts`).
 */
const ALL_UPDATES_TEXTS = [ 'See all entries', 'See all %s' ];

const DOMAIN = 'newspack-rolling-coverage';

// Before the filters below, which only the templates go through: registering
// translates the blocks' titles, and listing the layouts their names.
registerBlocks();
const LAYOUTS = getBuiltInLayouts();

addFilter(
	`i18n.gettext_${ DOMAIN }`,
	`${ DOMAIN }/layout-templates`,
	( _translation: string, text: string ) => {
		if ( ALL_UPDATES_TEXTS.includes( text ) ) {
			return '{{all_updates}}';
		}

		// The token goes into markup and block attributes as it is.
		if ( /[{}|<>&"\\]/.test( text ) || text.includes( '--' ) ) {
			throw new Error( `"${ text }" can't be written as a token.` );
		}

		return `{{i18n:${ text }}}`;
	}
);

for ( const hook of [
	'gettext_with_context',
	'ngettext',
	'ngettext_with_context',
] ) {
	addFilter(
		`i18n.${ hook }_${ DOMAIN }`,
		`${ DOMAIN }/layout-templates`,
		() => {
			throw new Error(
				`The layout templates have no token for ${ hook }(); add one to Layout_Templates.`
			);
		}
	);
}

/**
 * Swaps the stand-ins for the theme's muted color and font sizes for their
 * tokens.
 *
 * @param {string} markup Serialized layout.
 * @return {string} The markup with tokens.
 */
function withTokens( markup: string ): string {
	const tokenized = markup
		.split( MUTED_SENTINEL )
		.join( '{{muted_color}}' )
		.replace(
			/rc-token-size-(\d+)/g,
			( _match, index ) =>
				`{{font_size:${ mockFontSizes[ Number( index ) ] }}}`
		);

	expect( tokenized ).not.toContain( 'rc-token' );

	return tokenized;
}

/**
 * The HTML the blocks save, without their comment delimiters.
 *
 * @param {Array} blocks Parsed blocks.
 * @return {string} The blocks' saved HTML.
 */
function savedHtml( blocks: ReturnType< typeof parse > ): string {
	return blocks
		.map(
			( block ) =>
				block.innerContent.filter( Boolean ).join( '' ) +
				savedHtml( block.innerBlocks )
		)
		.join( '' );
}

test( 'the server copies of the built-in layouts match their templates (npm run build:layouts writes them)', () => {
	const layouts = serializeLayouts(
		{
			palette: [],
			fontSizes: [],
			timeFormat: '{{time_format}}',
			dateFormat: '{{date_format}}',
		},
		LAYOUTS
	);
	const outOfDate: string[] = [];

	for ( const [ slug, markup ] of Object.entries( layouts ) ) {
		const tokenized = withTokens( markup );
		const file = path.join( TEMPLATES_DIR, `${ slug }.html` );

		// The server can fill in a color attribute, but not the classes a
		// static block saves from it.
		expect( savedHtml( parse( tokenized ) ) ).not.toContain(
			'{{muted_color}}'
		);

		if ( process.env.UPDATE_LAYOUT_TEMPLATES ) {
			fs.writeFileSync( file, tokenized );
		}

		if (
			! fs.existsSync( file ) ||
			fs.readFileSync( file, 'utf8' ) !== tokenized
		) {
			outOfDate.push( slug );
		}
	}

	expect( outOfDate ).toEqual( [] );

	const files = fs
		.readdirSync( TEMPLATES_DIR )
		.filter( ( file ) => file.endsWith( '.html' ) );

	expect( files.sort() ).toEqual(
		Object.keys( layouts )
			.map( ( slug ) => `${ slug }.html` )
			.sort()
	);
} );

type TemplateNode = {
	name: string;
	attributes: {
		className?: string;
		textColor?: string;
		style?: {
			color?: { text?: string; background?: string };
			border?: { color?: string; style?: string; width?: string };
		};
		[ key: string ]: unknown;
	};
	innerBlocks: TemplateNode[];
};

/**
 * A layout's template as nested blocks, without creating them.
 *
 * @param {Array} items Template items.
 * @return {Object[]} The blocks.
 */
function templateNodes( items: TemplateItem[] ): TemplateNode[] {
	return items.map( ( [ name, attributes = {}, inner = [] ] ) => ( {
		name,
		attributes: attributes as TemplateNode[ 'attributes' ],
		innerBlocks: templateNodes( inner as TemplateItem[] ),
	} ) );
}

/**
 * Every block in a tree that matches, at any depth.
 *
 * @param {Object[]} nodes   The blocks.
 * @param {Function} matches Whether a block is wanted.
 * @return {Object[]} The matching blocks.
 */
function findNodes(
	nodes: TemplateNode[],
	matches: ( node: TemplateNode ) => boolean
): TemplateNode[] {
	return nodes.flatMap( ( node ) => [
		...( matches( node ) ? [ node ] : [] ),
		...findNodes( node.innerBlocks, matches ),
	] );
}

/**
 * A built-in layout's blocks.
 *
 * @param {string} slug The layout's slug.
 * @return {Object[]} The blocks.
 */
function layoutNodes( slug: string ): TemplateNode[] {
	const layout = LAYOUTS.find( ( item ) => item.slug === slug );

	if ( ! layout ) {
		throw new Error( `No built-in layout "${ slug }".` );
	}

	return templateNodes( layout.template() );
}

/**
 * A layout's blocks as `Rolling_Coverage_Block::with_newspack_author_blocks()`
 * gives them on a site where newspack-plugin registers its author blocks:
 * core's author name and avatar swapped for Newspack's, with no prefix, the
 * entry's text color unless the name has one, Newspack's Overlapped style on
 * an avatar without a block style, core's link setting, which is off unless
 * set, and no link target. A linked name that sets only a hover color also
 * takes the entry's text color on its link.
 *
 * @param {Object[]} nodes The layout's blocks.
 * @return {Object[]} The blocks with Newspack's author blocks.
 */
function withNewspackAuthorBlocks( nodes: TemplateNode[] ): TemplateNode[] {
	return nodes.map( ( node ) => {
		const { isLink, linkTarget, ...attributes } = node.attributes;
		const linkToAuthorArchive = Boolean( isLink ?? false );

		if ( node.name === 'core/post-author-name' ) {
			const style = ( attributes.style ?? {} ) as {
				color?: Record< string, unknown >;
				elements?: {
					link?: {
						color?: Record< string, unknown >;
						':hover'?: { color?: Record< string, unknown > };
					};
				};
			};
			const linkColor =
				linkToAuthorArchive &&
				style.elements?.link?.[ ':hover' ]?.color?.text &&
				! style.elements.link.color?.text
					? {
							elements: {
								...style.elements,
								link: {
									...style.elements?.link,
									color: {
										...style.elements?.link?.color,
										text: 'currentColor',
									},
								},
							},
						}
					: {};
			const textColor =
				attributes.textColor || style.color?.text
					? {}
					: { color: { ...style.color, text: 'currentColor' } };

			return {
				name: 'newspack/byline',
				attributes: {
					...attributes,
					...( Object.keys( { ...textColor, ...linkColor } ).length
						? { style: { ...style, ...textColor, ...linkColor } }
						: {} ),
					prefix: '',
					linkToAuthorArchive,
				},
				innerBlocks: [],
			};
		}

		if ( node.name === 'core/avatar' ) {
			const className = String( attributes.className ?? '' );

			return {
				name: 'newspack/avatar',
				attributes: {
					...attributes,
					...( /(^|\s)is-style-/.test( className )
						? {}
						: {
								className:
									`${ className } is-style-overlapped`.trim(),
							} ),
					linkToAuthorArchive,
				},
				innerBlocks: [],
			};
		}

		return {
			...node,
			innerBlocks: withNewspackAuthorBlocks( node.innerBlocks ),
		};
	} );
}

test( "with newspack-plugin's author blocks registered, the editor builds each layout as the server renders it", () => {
	const coreLayouts = LAYOUTS.map( ( { slug } ) => ( {
		slug,
		nodes: layoutNodes( slug ),
	} ) );
	const names = NEWSPACK_AUTHOR_BLOCK_NAMES;

	for ( const name of names ) {
		expect( getBlockType( name ) ).toBeUndefined();
	}

	registerNewspackAuthorBlocks();

	try {
		for ( const { slug, nodes } of coreLayouts ) {
			expect( layoutNodes( slug ) ).toEqual(
				withNewspackAuthorBlocks( nodes )
			);
		}

		expect(
			findNodes( layoutNodes( 'byline' ), ( node ) =>
				names.includes( node.name )
			).length
		).toBeGreaterThan( 0 );
	} finally {
		unregisterNewspackAuthorBlocks();
	}
} );

const isEntryVariant = ( node: TemplateNode ) =>
	isPinnedCard( node ) || isRegularEntry( node ) || isBreakoutEntry( node );

const hasClass = ( node: TemplateNode, className: string ) =>
	String( node.attributes.className ?? '' )
		.split( ' ' )
		.includes( className );

test( "Split's Pinned group sticks, but is not sticky where it stacks on tablets and phones", () => {
	const [ stack ] = findNodes( layoutNodes( 'split' ), ( node ) =>
		hasClass( node, 'newspack-rolling-coverage-pinned-stack' )
	);
	const style = stack.attributes.style as Record<
		string,
		{ type?: string } | undefined
	> & { position?: { type?: string } };

	expect( style.position?.type ).toBe( 'sticky' );

	for ( const viewport of [ '@tablet', '@mobile' ] ) {
		const position = (
			style[ viewport ] as { position?: { type?: string } } | undefined
		 )?.position;

		expect( position ).toBeDefined();
		expect( [ 'sticky', 'fixed' ] ).not.toContain( position?.type );
	}
} );

test( 'every built-in layout except Alert and Flash places the New label in each entry variant', () => {
	const missing: string[] = [];

	for ( const { slug } of LAYOUTS ) {
		const nodes = layoutNodes( slug );
		const labels = findNodes( nodes, isNewLabel );

		if ( slug === 'alert' || slug === 'flash' ) {
			expect( labels ).toEqual( [] );
			continue;
		}

		const variants = findNodes( nodes, isEntryVariant );
		expect( variants.length ).toBeGreaterThanOrEqual( 2 );

		for ( const variant of variants ) {
			const own = findNodes(
				variant.innerBlocks.filter(
					( node ) => ! isEntryVariant( node )
				),
				isNewLabel
			);

			if ( own.length !== 1 ) {
				missing.push(
					`${ slug }: ${ variant.attributes.className } has ${ own.length }`
				);
			}
		}
	}

	expect( missing ).toEqual( [] );
} );

test( "Minute's New label is for screen readers only", () => {
	const labels = findNodes( layoutNodes( 'minute' ), isNewLabel );

	expect( labels.length ).toBeGreaterThan( 0 );

	for ( const label of labels ) {
		expect( label.attributes.visuallyHidden ).toBe( true );
	}
} );

test( 'no other layout hides its New label', () => {
	for ( const { slug } of LAYOUTS ) {
		if ( slug === 'minute' ) {
			continue;
		}

		for ( const label of findNodes( layoutNodes( slug ), isNewLabel ) ) {
			expect( label.attributes.visuallyHidden ).toBeFalsy();
		}
	}
} );

test( 'Bulletin, Minute and Rail pinned entries use the gray background', () => {
	for ( const slug of [ 'default', 'minute', 'rail' ] ) {
		const [ card ] = findNodes( layoutNodes( slug ), isPinnedCard );
		const backgrounds = findNodes(
			[ card ],
			( node ) => !! node.attributes.style?.color?.background
		).map( ( node ) => node.attributes.style?.color?.background );

		expect( backgrounds ).toContain( PINNED_BACKGROUND );
		expect( JSON.stringify( card ) ).not.toContain( 'accent-contrast' );
		expect(
			findNodes(
				[ card ],
				( node ) => node.attributes.style?.color?.background === ACCENT
			)
		).toEqual( [] );
	}
} );

test( 'the accent tint falls back to transparent, so the block theme lets the card follow a dark page', () => {
	expect( ACCENT_TINT ).toMatch( /, transparent\)$/ );
} );

test( 'Bulletin and Minute Full story cards use the accent tint and border', () => {
	for ( const slug of [ 'default', 'minute' ] ) {
		const boxes = findNodes( layoutNodes( slug ), ( node ) =>
			hasClass( node, BREAKOUT_BOX_CLASS )
		);

		expect( boxes.length ).toBeGreaterThan( 0 );

		for ( const box of boxes ) {
			expect( box.attributes.style?.color?.background ).toBe(
				ACCENT_TINT
			);
			expect( box.attributes.style?.border ).toMatchObject( {
				style: 'solid',
				width: '1px',
			} );
			expect( box.attributes.style?.border?.color ).toContain(
				'--newspack-rolling-coverage-accent'
			);
		}
	}
} );

/**
 * Each visible New label with the block that directly holds it, and that
 * block's parent.
 *
 * @param {Object[]} nodes The blocks.
 * @return {Object[]} The labels with their parent and grandparent.
 */
function visibleLabelsWithParents(
	nodes: TemplateNode[]
): { label: TemplateNode; parent: TemplateNode; grandparent?: TemplateNode }[] {
	const found: {
		label: TemplateNode;
		parent: TemplateNode;
		grandparent?: TemplateNode;
	}[] = [];
	const walk = ( node: TemplateNode, parent?: TemplateNode ) => {
		for ( const child of node.innerBlocks ) {
			if ( isNewLabel( child ) && ! child.attributes.visuallyHidden ) {
				found.push( {
					label: child,
					parent: node,
					grandparent: parent,
				} );
			}

			walk( child, node );
		}
	};

	nodes.forEach( ( node ) => walk( node ) );

	return found;
}

const layoutOf = ( node?: TemplateNode ) =>
	( node?.attributes.layout ?? {} ) as {
		type?: string;
		orientation?: string;
		justifyContent?: string;
		flexWrap?: string;
	};

const isFlexColumn = ( node: TemplateNode ) =>
	layoutOf( node ).type === 'flex' &&
	layoutOf( node ).orientation === 'vertical';

const isFlexRow = ( node: TemplateNode ) =>
	layoutOf( node ).type === 'flex' &&
	layoutOf( node ).orientation !== 'vertical';

test( 'a New label on a line of its own sits directly in a vertical flex group, so clearing it closes the gap', () => {
	const wrong: string[] = [];

	for ( const { slug } of LAYOUTS ) {
		for ( const { parent } of visibleLabelsWithParents(
			layoutNodes( slug )
		) ) {
			if ( ! isFlexColumn( parent ) && ! isFlexRow( parent ) ) {
				wrong.push(
					`${ slug }: in ${ parent.name } with ${ JSON.stringify(
						parent.attributes.layout ?? null
					) }`
				);
			}
		}
	}

	expect( wrong ).toEqual( [] );
} );

test( 'a New label that shares a line is the last item on it, in a row that never wraps, so clearing it moves nothing', () => {
	const wrong: string[] = [];

	for ( const { slug } of LAYOUTS ) {
		for ( const { label, parent, grandparent } of visibleLabelsWithParents(
			layoutNodes( slug )
		) ) {
			if ( ! isFlexRow( parent ) ) {
				continue;
			}

			const isLast = parent.innerBlocks.at( -1 ) === label;
			// A row packed at the far end of a space-between row keeps what follows the label where it is.
			const packedAtEnd =
				!! grandparent &&
				isFlexRow( grandparent ) &&
				layoutOf( grandparent ).justifyContent === 'space-between' &&
				grandparent.innerBlocks.at( -1 ) === parent;

			if ( ! isLast && ! packedAtEnd ) {
				wrong.push(
					`${ slug }: followed by ${ parent.innerBlocks
						.slice( parent.innerBlocks.indexOf( label ) + 1 )
						.map( ( node ) => node.name )
						.join( ', ' ) }`
				);
			}

			if ( layoutOf( parent ).flexWrap !== 'nowrap' ) {
				wrong.push(
					`${ slug }: in a row that wraps, under ${ parent.attributes.metadata?.name }`
				);
			}
		}
	}

	expect( wrong ).toEqual( [] );
} );

const EARLIER_DAY_DATE_CLASS = 'newspack-rolling-coverage-earlier-day-date';

const isPostDate = ( node: TemplateNode ) => node.name === 'core/post-date';

const isEarlierDayDate = ( node: TemplateNode ) =>
	isPostDate( node ) && hasClass( node, EARLIER_DAY_DATE_CLASS );

const isRelativeDate = ( node: TemplateNode ) =>
	isPostDate( node ) && node.attributes.format === 'human-diff';

const isClockTime = ( node: TemplateNode ) =>
	isPostDate( node ) &&
	! isEarlierDayDate( node ) &&
	! isRelativeDate( node );

/**
 * A variant's own blocks, without the variants nested in it, such as the
 * groups in Split's Pinned group.
 *
 * @param {Object} variant The entry variant.
 * @return {Object[]} Its blocks.
 */
const ownNodes = ( variant: TemplateNode ) =>
	variant.innerBlocks.filter( ( node ) => ! isEntryVariant( node ) );

/**
 * The block that directly holds a block, in a tree.
 *
 * @param {Object[]} nodes The blocks.
 * @param {Object}   child The block to find.
 * @return {Object|undefined} Its parent.
 */
function parentOf(
	nodes: TemplateNode[],
	child: TemplateNode
): TemplateNode | undefined {
	return findNodes( nodes, ( node ) =>
		node.innerBlocks.includes( child )
	)[ 0 ];
}

const TIME_ONLY_LAYOUTS = [
	'default',
	'byline',
	'clock',
	'margin',
	'rail',
	'split',
	'wire',
];

test( 'every entry variant that shows the time also shows the earlier-day date right after it', () => {
	const wrong: string[] = [];

	for ( const slug of TIME_ONLY_LAYOUTS ) {
		const variants = findNodes( layoutNodes( slug ), isEntryVariant );

		expect( variants.length ).toBeGreaterThanOrEqual( 2 );

		for ( const variant of variants ) {
			const own = ownNodes( variant );
			const times = findNodes( own, isClockTime );
			const dates = findNodes( own, isEarlierDayDate );
			const name = `${ slug }: ${ variant.attributes.className }`;

			if ( times.length !== dates.length || times.length > 1 ) {
				wrong.push(
					`${ name } has ${ times.length } times and ${ dates.length } earlier-day dates`
				);
				continue;
			}

			if ( ! dates.length ) {
				continue;
			}

			const [ time ] = times;
			const [ date ] = dates;
			const parent = parentOf( [ variant ], date );
			const before =
				parent?.innerBlocks[ parent.innerBlocks.indexOf( date ) - 1 ];

			if (
				! before ||
				( before !== time &&
					! findNodes( [ before ], ( node ) => node === time )
						.length )
			) {
				wrong.push( `${ name }: the date doesn't follow the time` );
			}
		}
	}

	expect( wrong ).toEqual( [] );
} );

test( "Bulletin's pinned entry shows the clock time, like its other entries", () => {
	const [ card ] = findNodes( layoutNodes( 'default' ), isPinnedCard );

	expect( findNodes( [ card ], isRelativeDate ) ).toEqual( [] );
	expect( findNodes( [ card ], isClockTime ) ).toHaveLength( 1 );
	expect( findNodes( [ card ], isEarlierDayDate ) ).toHaveLength( 1 );
} );

test( 'Stream and Ticker keep their relative dates', () => {
	for ( const slug of [ 'stream', 'ticker' ] ) {
		const nodes = layoutNodes( slug );

		expect( findNodes( nodes, isRelativeDate ).length ).toBeGreaterThan(
			0
		);
		expect( findNodes( nodes, isClockTime ) ).toEqual( [] );
	}
} );
