/**
 * WordPress dependencies
 */
import { registerBlockType, type BlockConfiguration } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { arrowDown } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import type { ButtonBlockAttributes } from '../shared/button-block-edit';
import { buttonBlockMigration } from '../shared/button-block-migration';
import { addButtonSettings } from '../shared/button-block-settings';
import { getBlockCategory } from '../shared/category';
import { blockIcon } from '../shared/icon';
import metadata from './block.json';
import Edit from './edit';

addButtonSettings( metadata.name );

registerBlockType(
	metadata as unknown as BlockConfiguration< ButtonBlockAttributes >,
	{
		category: getBlockCategory(),
		icon: blockIcon( arrowDown ),
		edit: Edit,
		save: () => null,
		deprecated: [
			buttonBlockMigration(
				metadata.name,
				{},
				__( 'Load More', 'newspack-rolling-coverage' ),
				true
			),
		],
	}
);
