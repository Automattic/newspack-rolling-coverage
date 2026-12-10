/**
 * WordPress dependencies
 */
import { getBlockType, sanitizeBlockAttributes } from '@wordpress/blocks';

type Attributes = Record< string, unknown >;

type AuthorBlock = { name: string; [ key: string ]: unknown };

/**
 * Core's author blocks and the Newspack blocks that stand in for them.
 */
const NEWSPACK_AUTHOR_BLOCKS: Record< string, string > = {
	'core/post-author-name': 'newspack/byline',
	'core/avatar': 'newspack/avatar',
};

/**
 * Whether a block is a core author block that newspack-plugin has a
 * registered stand-in for. An avatar set to a chosen user shows that person
 * rather than the entry's author, so it stays core's.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {string|null} The Newspack block's name, or null.
 */
function newspackNameFor(
	name: string,
	attributes: Attributes
): string | null {
	const newspackName = NEWSPACK_AUTHOR_BLOCKS[ name ];

	if ( ! newspackName || ! getBlockType( newspackName ) ) {
		return null;
	}

	if (
		name === 'core/avatar' &&
		attributes.userId !== undefined &&
		attributes.userId !== null
	) {
		return null;
	}

	return newspackName;
}

/**
 * A core author name or avatar as Newspack's block, when newspack-plugin has
 * registered it, mirroring Rolling_Coverage_Block::with_newspack_author_blocks().
 * The name takes no prefix. Newspack's blocks link to the author's archive
 * unless told not to, and core's do not, so the link follows core's setting
 * and stays off when it is unset. An avatar without a size keeps core's
 * default rather than taking Newspack's. Only attributes the Newspack block
 * can store are kept.
 *
 * @param {string} name       The block's name.
 * @param {Object} attributes The block's attributes.
 * @return {Object|null} Newspack's block name and attributes, or null when
 *                       the block has no registered Newspack equivalent.
 */
export function newspackAuthorBlock(
	name: string,
	attributes: Attributes
): { name: string; attributes: Attributes } | null {
	const newspackName = newspackNameFor( name, attributes );

	if ( ! newspackName ) {
		return null;
	}

	const { isLink, ...settings } = attributes;
	const size =
		newspackName === 'newspack/avatar'
			? ( settings.size ??
				getBlockType( name )?.attributes?.size?.default )
			: undefined;

	return {
		name: newspackName,
		attributes: sanitizeBlockAttributes( newspackName, {
			...settings,
			...( size !== undefined ? { size } : {} ),
			...( newspackName === 'newspack/byline' ? { prefix: '' } : {} ),
			linkToAuthorArchive: isLink === true,
		} ),
	};
}

/**
 * Whether blocks hold a core author block that newspackAuthorBlock() would
 * swap, at any depth outside synced patterns.
 *
 * @param {Object[]} blocks The blocks.
 * @return {boolean} Whether any block would convert.
 */
export function hasConvertibleAuthorBlocks( blocks: AuthorBlock[] ): boolean {
	return blocks.some(
		( block ) =>
			block.name !== 'core/block' &&
			( newspackNameFor(
				block.name,
				( block.attributes ?? {} ) as Attributes
			) !== null ||
				( Array.isArray( block.innerBlocks ) &&
					hasConvertibleAuthorBlocks(
						block.innerBlocks as AuthorBlock[]
					) ) )
	);
}

/**
 * Blocks with every core author name and avatar swapped for Newspack's
 * block by newspackAuthorBlock(), at any depth. A synced pattern is its own
 * content, so its blocks stay as they are. Each block keeps its other
 * properties, its client ID among them, and a block with nothing to swap is
 * returned as it was.
 *
 * @param {Object[]} blocks The blocks.
 * @return {Object[]} The blocks.
 */
export function withNewspackAuthorBlocks< T extends AuthorBlock >(
	blocks: T[]
): T[] {
	let changed = false;
	const converted = blocks.map( ( block ) => {
		if ( block.name === 'core/block' ) {
			return block;
		}

		const newspack = newspackAuthorBlock(
			block.name,
			( block.attributes ?? {} ) as Attributes
		);
		const innerBlocks = Array.isArray( block.innerBlocks )
			? withNewspackAuthorBlocks( block.innerBlocks as T[] )
			: block.innerBlocks;

		if ( ! newspack && innerBlocks === block.innerBlocks ) {
			return block;
		}

		changed = true;

		return { ...block, ...( newspack ?? {} ), innerBlocks };
	} );

	return changed ? converted : blocks;
}

/**
 * The inner blocks to put in place of a layout's own, so the blocks the
 * editor holds match what the site renders, or null when nothing converts.
 *
 * @param {Object[]} blocks The layout's inner blocks.
 * @return {Object[]|null} The converted blocks, or null.
 */
export function newspackAuthorBlocksReplacement< T extends AuthorBlock >(
	blocks: T[]
): T[] | null {
	if ( ! hasConvertibleAuthorBlocks( blocks ) ) {
		return null;
	}

	return withNewspackAuthorBlocks( blocks );
}
