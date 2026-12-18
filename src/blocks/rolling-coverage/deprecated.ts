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

/**
 * Gives a layout the author blocks the site renders as the block is parsed
 * (siteAuthorBlocksReplacement()), wherever it is: a post, a layout pattern
 * or a pattern a preview parses. A change made while parsing is part of the
 * content as loaded, so it neither marks the post or pattern as changed nor
 * makes an undo step; the next save for any other reason stores it.
 *
 * Keep it last in `deprecated`: it tracks the current Save and only runs
 * while the block is valid.
 */
const authorBlocksMigration: BlockDeprecation<
	RollingCoverageAttributes,
	RollingCoverageAttributes
> = {
	apiVersion: metadata.apiVersion,
	attributes: metadata.attributes,
	supports: metadata.supports,
	save: Save,
	isEligible: ( _attributes, innerBlocks ) =>
		siteAuthorBlocksReplacement( innerBlocks ) !== null,
	migrate: ( attributes, innerBlocks ) => [
		attributes,
		siteAuthorBlocksReplacement( innerBlocks ) ?? innerBlocks,
	],
};

/**
 * `registerBlockType()` types a deprecation's own attributes as a plain
 * record, which a Save typed with the block's attributes can't take, so the
 * list is cast once here, after the deprecation itself is checked.
 */
export default [
	authorBlocksMigration,
] as unknown as BlockDeprecation< RollingCoverageAttributes >[];
