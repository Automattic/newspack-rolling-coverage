/**
 * WordPress dependencies
 */
import type { BlockDeprecation } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import Save from './save';
import { siteAuthorBlocksReplacement } from './newspack-author-blocks';
import type { RollingCoverageAttributes } from './types';

type InnerBlock = Parameters<
	typeof siteAuthorBlocksReplacement
>[ 0 ][ number ];

/**
 * Gives a layout the author blocks the site renders as the block is parsed
 * (siteAuthorBlocksReplacement()), wherever it is: a post, a layout pattern
 * or a pattern a preview parses. A change made while parsing is part of the
 * content as loaded, so it neither marks the post or pattern as changed nor
 * makes an undo step; the next save for any other reason stores it.
 */
const authorBlocksMigration = {
	attributes: metadata.attributes,
	supports: metadata.supports,
	save: Save,
	isEligible: ( _attributes: unknown, innerBlocks: InnerBlock[] ) =>
		siteAuthorBlocksReplacement( innerBlocks ) !== null,
	migrate: (
		attributes: RollingCoverageAttributes,
		innerBlocks: InnerBlock[]
	) => [
		attributes,
		siteAuthorBlocksReplacement( innerBlocks ) ?? innerBlocks,
	],
} as unknown as BlockDeprecation< RollingCoverageAttributes >;

export default [ authorBlocksMigration ];
