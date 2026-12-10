/**
 * Stand-ins for newspack-plugin's Byline and Avatar blocks, with the
 * attributes and supports their block.json files declare. Block supports add
 * their attributes, such as `fontSize` and `style`, once
 * `@wordpress/block-editor` is loaded, as in the editor.
 */
import '@wordpress/block-editor';
import {
	getBlockType,
	registerBlockType,
	unregisterBlockType,
} from '@wordpress/blocks';
import { createElement } from '@wordpress/element';

export const NEWSPACK_AUTHOR_BLOCK_NAMES = [
	'newspack/byline',
	'newspack/avatar',
];

const SETTINGS: Record< string, Record< string, unknown > > = {
	'newspack/byline': {
		attributes: {
			prefix: { type: 'string', default: 'By' },
			linkToAuthorArchive: { type: 'boolean', default: true },
		},
		supports: {
			html: false,
			color: { text: true, background: true, link: true },
			spacing: { margin: true, padding: true },
			typography: {
				fontSize: true,
				lineHeight: true,
				__experimentalFontWeight: true,
			},
			__experimentalBorder: { radius: true },
		},
	},
	'newspack/avatar': {
		attributes: {
			size: { type: 'number', default: 48 },
			linkToAuthorArchive: { type: 'boolean', default: false },
		},
		supports: {
			html: false,
			align: true,
			spacing: { margin: true, padding: true },
			__experimentalBorder: { radius: true },
		},
	},
};

/**
 * Registers the stand-ins.
 *
 * @param {string[]} names The blocks to register.
 */
export function registerNewspackAuthorBlocks(
	names: string[] = NEWSPACK_AUTHOR_BLOCK_NAMES
) {
	for ( const name of names ) {
		registerBlockType(
			{
				apiVersion: 3,
				name,
				title: name,
				category: 'text',
				...SETTINGS[ name ],
			} as Parameters< typeof registerBlockType >[ 0 ],
			{ edit: () => null, save: () => createElement( 'div' ) }
		);
	}
}

/**
 * Unregisters whichever stand-ins are registered.
 */
export function unregisterNewspackAuthorBlocks() {
	for ( const name of NEWSPACK_AUTHOR_BLOCK_NAMES ) {
		if ( getBlockType( name ) ) {
			unregisterBlockType( name );
		}
	}
}
