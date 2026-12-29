/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { __EXPERIMENTAL_PATHS_WITH_OVERRIDE as PATHS_WITH_OVERRIDE } from '@wordpress/blocks';
import { select } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

type Presets = { custom?: unknown; theme?: unknown; default?: unknown };

/**
 * Gives a button block the settings the site has for core's Button alone,
 * such as the width and radius controls, which core turns on for Button even
 * where the theme doesn't have them for other blocks.
 *
 * @param {string} name The block's name.
 */
function addButtonSettings( name: string ): void {
	addFilter(
		'blockEditor.useSetting.before',
		`${ name }/button-settings`,
		(
			value: unknown,
			path: string,
			_clientId: string,
			blockName: string
		) => {
			if ( blockName !== name || value !== undefined ) {
				return value;
			}

			const { __experimentalFeatures: features } = (
				select( blockEditorStore.name ) as unknown as {
					getSettings: () => {
						__experimentalFeatures?: {
							blocks?: Record< string, unknown >;
						};
					};
				}
			 ).getSettings();
			const setting = path
				.split( '.' )
				.reduce< unknown >(
					( settings, key ) =>
						( settings as Record< string, unknown > | undefined )?.[
							key
						],
					features?.blocks?.[ 'core/button' ]
				);

			if (
				setting &&
				( PATHS_WITH_OVERRIDE as Record< string, boolean > )[ path ]
			) {
				const presets = setting as Presets;

				return presets.custom ?? presets.theme ?? presets.default;
			}

			return setting;
		}
	);
}

export { addButtonSettings };
