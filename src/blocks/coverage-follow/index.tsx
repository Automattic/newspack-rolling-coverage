/**
 * WordPress dependencies
 */
import { registerBlockType, type BlockConfiguration } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { buttons } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { buttonBlockMigration } from '../shared/button-block-migration';
import { addButtonSettings } from '../shared/button-block-settings';
import { getBlockCategory } from '../shared/category';
import { blockIcon } from '../shared/icon';
import metadata from './block.json';
import Edit from './edit';
import type { CoverageFollowAttributes } from './types';

addButtonSettings( metadata.name );

registerBlockType(
	metadata as unknown as BlockConfiguration< CoverageFollowAttributes >,
	{
		category: getBlockCategory(),
		icon: blockIcon( buttons ),
		edit: Edit,
		save: () => null,
		deprecated: [
			buttonBlockMigration(
				metadata.name,
				{ coverageId: metadata.attributes.coverageId },
				__( 'Follow', 'newspack-rolling-coverage' )
			),
		],
	}
);
