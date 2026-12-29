/**
 * WordPress dependencies
 */
import { registerBlockType, type BlockConfiguration } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { getBlockCategory } from '../shared/category';
import { blockIcon } from '../shared/icon';
import metadata from './block.json';
import Edit from './edit';
import { marquee } from './icon';
import type { CoverageMarqueeAttributes } from './types';
import './editor.scss';

registerBlockType< CoverageMarqueeAttributes >(
	metadata as unknown as BlockConfiguration< CoverageMarqueeAttributes >,
	{
		category: getBlockCategory(),
		icon: blockIcon( marquee ),
		edit: Edit,
		save: () => null,
	}
);
