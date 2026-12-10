/**
 * WordPress dependencies
 */
import { parse as parseRawBlocks } from '@wordpress/block-serialization-default-parser';
import { getBlockType, sanitizeBlockAttributes } from '@wordpress/blocks';

type Attributes = Record< string, unknown >;

type AuthorBlock = { name: string; attributes?: object; innerBlocks?: unknown };

type ConvertedBlock = { name: string; attributes: Attributes };

type Style = {
	color?: Attributes;
	elements?: {
		link?: {
			color?: Attributes;
			':hover'?: { color?: Attributes } & Attributes;
		} & Attributes;
	} & Attributes;
} & Attributes;

/**
 * Core's author blocks and the Newspack blocks that stand in for them.
 */
const NEWSPACK_AUTHOR_BLOCKS: Record< string, string > = {
	'core/post-author-name': 'newspack/byline',
	'core/avatar': 'newspack/avatar',
};

/**
 * The text color a converted byline takes when it has none of its own: the
 * entry's, as core's author name shows it, mirroring
 * Rolling_Coverage_Block::BYLINE_TEXT_COLOR. The Newspack Block Theme mutes
 * `newspack/byline` otherwise. A linked name's link and link hover take it
 * too, by design.
 */
const BYLINE_TEXT_COLOR = 'currentColor';

/**
 * The size newspack-plugin's Avatar block shows when it sets none, mirroring
 * Rolling_Coverage_Block::NEWSPACK_AVATAR_SIZE.
 */
const NEWSPACK_AVATAR_SIZE = 48;

/**
 * The block style a converted avatar takes when it has none of its own, as
 * core stores a block style: newspack-plugin's Overlapped, which stacks
 * co-authors' avatars, mirroring Rolling_Coverage_Block::AVATAR_STYLE_CLASS.
 */
const AVATAR_STYLE_CLASS = 'is-style-overlapped';

/**
 * Whether layouts use newspack-plugin's Byline and Avatar blocks, as
 * Rolling_Coverage_Block::uses_newspack_author_blocks() decides: only a
 * newspack-plugin whose Byline renders an empty prefix as no prefix can stand
 * in for core's author name.
 *
 * @return {boolean} Whether layouts use Newspack's author blocks.
 */
export function usesNewspackAuthorBlocks(): boolean {
	return Boolean( window.newspackRollingCoverageBlock?.newspackAuthorBlocks );
}

/**
 * A core author name or avatar as Newspack's block, when the site uses
 * Newspack's and the editor has registered it, mirroring
 * Rolling_Coverage_Block::with_newspack_author_blocks(). The name takes no
 * prefix. Newspack's blocks link to the author's archive unless told not to,
 * and core's do not, so the link follows core's setting and stays off when it
 * is unset. A name without a text color takes the entry's (BYLINE_TEXT_COLOR),
 * as core's showed it. A linked name without a link color of its own takes
 * the entry's color for its link and, unless it sets a hover color, for its
 * hover too. Core's linked name took the site's link color; keeping the
 * entry's color instead of the theme's link colors is a design decision. An
 * avatar without a size keeps core's default rather than taking Newspack's,
 * and one without a block style of its own takes Overlapped
 * (AVATAR_STYLE_CLASS), so co-authors' avatars stack. Only attributes the
 * Newspack block can store are kept. An avatar set to a chosen user shows
 * that person rather than the entry's author, so it stays core's.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {Object|null} Newspack's block name and attributes, or null when
 *                       the block doesn't convert.
 */
export function newspackAuthorBlock(
	name: string,
	attributes: Attributes
): ConvertedBlock | null {
	const newspackName = NEWSPACK_AUTHOR_BLOCKS[ name ];

	if (
		! newspackName ||
		! usesNewspackAuthorBlocks() ||
		! getBlockType( newspackName ) ||
		( name === 'core/avatar' &&
			attributes.userId !== undefined &&
			attributes.userId !== null )
	) {
		return null;
	}

	const { isLink, ...settings } = attributes;
	const isByline = newspackName === 'newspack/byline';
	let style = ( settings.style ?? {} ) as Style;

	if ( isByline && ! settings.textColor && ! style.color?.text ) {
		style = {
			...style,
			color: { ...style.color, text: BYLINE_TEXT_COLOR },
		};
	}

	if ( isByline && isLink === true && ! style.elements?.link?.color?.text ) {
		const link = style.elements?.link;
		const hover = link?.[ ':hover' ];

		style = {
			...style,
			elements: {
				...style.elements,
				link: {
					...link,
					color: { ...link?.color, text: BYLINE_TEXT_COLOR },
					...( hover?.color?.text
						? {}
						: {
								':hover': {
									...hover,
									color: {
										...hover?.color,
										text: BYLINE_TEXT_COLOR,
									},
								},
							} ),
				},
			},
		};
	}

	const isAvatar = newspackName === 'newspack/avatar';
	const size = isAvatar
		? ( settings.size ?? getBlockType( name )?.attributes?.size?.default )
		: undefined;
	const className = String( settings.className ?? '' );
	const takesStyle = isAvatar && ! /(^|\s)is-style-/.test( className );

	return {
		name: newspackName,
		attributes: sanitizeBlockAttributes( newspackName, {
			...settings,
			...( size !== undefined ? { size } : {} ),
			...( takesStyle
				? {
						className:
							`${ className } ${ AVATAR_STYLE_CLASS }`.trim(),
					}
				: {} ),
			...( isByline ? { prefix: '' } : {} ),
			...( style !== settings.style && Object.keys( style ).length
				? { style }
				: {} ),
			linkToAuthorArchive: isLink === true,
		} ),
	};
}

/**
 * A Newspack Byline or Avatar block's name and attributes, whether the
 * editor knows the block or, with newspack-plugin inactive, holds it as a
 * missing block.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {Object|null} The Newspack block's name and attributes, or null.
 */
function newspackBlockOf(
	name: string,
	attributes: Attributes
): ConvertedBlock | null {
	if ( name !== 'core/missing' ) {
		return Object.values( NEWSPACK_AUTHOR_BLOCKS ).includes( name )
			? { name, attributes }
			: null;
	}

	const originalName = String( attributes.originalName ?? '' );

	if ( ! Object.values( NEWSPACK_AUTHOR_BLOCKS ).includes( originalName ) ) {
		return null;
	}

	const [ original ] = parseRawBlocks(
		String( attributes.originalContent ?? '' )
	);

	return { name: originalName, attributes: original?.attrs ?? {} };
}

/**
 * A value without the entry at a path, and without any object on the path
 * that it leaves empty.
 *
 * @param {Object}   value The value.
 * @param {string[]} path  Keys leading to the entry.
 * @return {Object|undefined} The value, or undefined when nothing is left.
 */
function withoutPath(
	value: Attributes,
	[ key, ...rest ]: string[]
): Attributes | undefined {
	const { [ key ]: child, ...kept } = value;
	let next: Attributes = kept;

	if ( rest.length && child && typeof child === 'object' ) {
		const keptChild = withoutPath( child as Attributes, rest );

		next = keptChild ? { ...kept, [ key ]: keptChild } : kept;
	} else if ( rest.length ) {
		next = value;
	}

	return Object.keys( next ).length ? next : undefined;
}

/**
 * A style without the text, link and link hover colors newspackAuthorBlock()
 * gives a byline, or undefined when nothing else is left.
 *
 * @param {Object} style The block's style.
 * @return {Object|undefined} The style.
 */
function withoutBylineColors( style: unknown ): Attributes | undefined {
	if ( ! style || typeof style !== 'object' ) {
		return undefined;
	}

	const typed = style as Style;
	let kept: Attributes | undefined = typed;

	if ( typed.color?.text === BYLINE_TEXT_COLOR ) {
		kept = withoutPath( kept, [ 'color', 'text' ] );
	}

	if ( kept && typed.elements?.link?.color?.text === BYLINE_TEXT_COLOR ) {
		kept = withoutPath( kept, [ 'elements', 'link', 'color', 'text' ] );
	}

	if (
		kept &&
		typed.elements?.link?.[ ':hover' ]?.color?.text === BYLINE_TEXT_COLOR
	) {
		kept = withoutPath( kept, [
			'elements',
			'link',
			':hover',
			'color',
			'text',
		] );
	}

	return kept && Object.keys( kept ).length ? kept : undefined;
}

/**
 * A Newspack Byline or Avatar as core's author name or avatar, when the site
 * doesn't use Newspack's (see usesNewspackAuthorBlocks()), mirroring
 * Rolling_Coverage_Block::with_core_author_blocks(). The link follows
 * Newspack's setting, which links the byline and leaves the avatar unlinked
 * when unset. An avatar without a size keeps Newspack's default. The prefix
 * goes, and so do the text, link and link hover colors the swap to Newspack's
 * gave a name, the Overlapped style it gave an avatar, and anything else core's
 * block can't store.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {Object|null} Core's block name and attributes, or null when the
 *                       block doesn't convert.
 */
export function coreAuthorBlock(
	name: string,
	attributes: Attributes
): ConvertedBlock | null {
	const newspack = newspackBlockOf( name, attributes );
	const coreName = Object.keys( NEWSPACK_AUTHOR_BLOCKS ).find(
		( key ) => NEWSPACK_AUTHOR_BLOCKS[ key ] === newspack?.name
	);

	if ( ! newspack || ! coreName || ! getBlockType( coreName ) ) {
		return null;
	}

	const { linkToAuthorArchive, style, ...settings } = newspack.attributes;
	const keptStyle = withoutBylineColors( style );
	const isAvatar = newspack.name === 'newspack/avatar';
	const size = isAvatar
		? ( settings.size ?? NEWSPACK_AVATAR_SIZE )
		: undefined;
	const { className, ...rest } = settings;
	const keptClassName = isAvatar
		? String( className ?? '' )
				.split( /\s+/ )
				.filter(
					( token ) => token !== '' && token !== AVATAR_STYLE_CLASS
				)
				.join( ' ' )
		: className;

	return {
		name: coreName,
		attributes: sanitizeBlockAttributes( coreName, {
			...rest,
			...( keptClassName ? { className: keptClassName } : {} ),
			...( keptStyle ? { style: keptStyle } : {} ),
			...( size !== undefined ? { size } : {} ),
			isLink:
				linkToAuthorArchive === undefined ||
				linkToAuthorArchive === null
					? newspack.name === 'newspack/byline'
					: linkToAuthorArchive === true,
		} ),
	};
}

/**
 * Whether either of newspack-plugin's Byline and Avatar blocks is registered,
 * which is how newspack-plugin being active shows.
 *
 * @return {boolean} Whether a Newspack author block is registered.
 */
function newspackAuthorBlocksRegistered(): boolean {
	return Object.values( NEWSPACK_AUTHOR_BLOCKS ).some( ( name ) =>
		Boolean( getBlockType( name ) )
	);
}

/**
 * A block as the author block the site renders: Newspack's when it uses
 * Newspack's, core's when Newspack's blocks aren't registered, and as it is
 * where they are registered but newspack-plugin lacks the Byline update.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {Object|null} The new name and attributes, or null when the block
 *                       stays as it is.
 */
export function siteAuthorBlock(
	name: string,
	attributes: Attributes
): ConvertedBlock | null {
	if ( usesNewspackAuthorBlocks() ) {
		return newspackAuthorBlock( name, attributes );
	}

	return newspackAuthorBlocksRegistered()
		? null
		: coreAuthorBlock( name, attributes );
}

/**
 * Blocks with each block `convert` renames changed, at any depth. A synced
 * pattern is its own content, so its blocks stay as they are. Each block
 * keeps its other properties, its client ID among them, and a block with
 * nothing to change is returned as it was.
 *
 * @param {Object[]} blocks  The blocks.
 * @param {Function} convert Gives a block's new name and attributes, or null.
 * @return {Object[]} The blocks.
 */
function mapAuthorBlocks< T extends AuthorBlock >(
	blocks: T[],
	convert: ( name: string, attributes: Attributes ) => ConvertedBlock | null
): T[] {
	let changed = false;
	const converted = blocks.map( ( block ) => {
		if ( block.name === 'core/block' ) {
			return block;
		}

		const next = convert(
			block.name,
			( block.attributes ?? {} ) as Attributes
		);
		const innerBlocks = Array.isArray( block.innerBlocks )
			? mapAuthorBlocks( block.innerBlocks as T[], convert )
			: block.innerBlocks;

		if ( ! next && innerBlocks === block.innerBlocks ) {
			return block;
		}

		changed = true;

		return { ...block, ...( next ?? {} ), innerBlocks };
	} );

	return changed ? converted : blocks;
}

/**
 * Blocks with every core author name and avatar swapped for Newspack's
 * block by newspackAuthorBlock(), at any depth.
 *
 * @param {Object[]} blocks The blocks.
 * @return {Object[]} The blocks.
 */
export function withNewspackAuthorBlocks< T extends AuthorBlock >(
	blocks: T[]
): T[] {
	return mapAuthorBlocks( blocks, newspackAuthorBlock );
}

/**
 * Blocks with every Newspack Byline and Avatar swapped for core's block by
 * coreAuthorBlock(), at any depth.
 *
 * @param {Object[]} blocks The blocks.
 * @return {Object[]} The blocks.
 */
export function withCoreAuthorBlocks< T extends AuthorBlock >(
	blocks: T[]
): T[] {
	return mapAuthorBlocks( blocks, coreAuthorBlock );
}

/**
 * Blocks with the author blocks the site renders, at any depth, mirroring
 * Rolling_Coverage_Block::with_site_author_blocks().
 *
 * @param {Object[]} blocks The blocks.
 * @return {Object[]} The blocks.
 */
export function withSiteAuthorBlocks< T extends AuthorBlock >(
	blocks: T[]
): T[] {
	return mapAuthorBlocks( blocks, siteAuthorBlock );
}

/**
 * The inner blocks to put in place of a layout's own, so the blocks the
 * editor holds match what the site renders, or null when nothing converts.
 *
 * @param {Object[]} blocks The layout's inner blocks.
 * @return {Object[]|null} The converted blocks, or null.
 */
export function siteAuthorBlocksReplacement< T extends AuthorBlock >(
	blocks: T[]
): T[] | null {
	const converted = withSiteAuthorBlocks( blocks );

	return converted === blocks ? null : converted;
}
