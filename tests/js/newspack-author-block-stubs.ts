/**
 * Stand-ins for newspack-plugin's Byline and Avatar blocks, with the
 * attributes and supports their block.json files declare, the Byline's
 * `typography.textAlign` included. Block supports add their attributes, such
 * as `fontSize` and `style`, once `@wordpress/block-editor` is loaded, as in
 * the editor.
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
			color: {
				text: true,
				background: true,
				link: true,
				__experimentalDefaultControls: { text: true, link: true },
			},
			spacing: {
				margin: true,
				padding: true,
				__experimentalDefaultControls: {
					margin: false,
					padding: false,
				},
			},
			typography: {
				fontSize: true,
				lineHeight: true,
				textAlign: true,
				__experimentalFontFamily: true,
				__experimentalFontWeight: true,
				__experimentalFontStyle: true,
				__experimentalTextTransform: true,
				__experimentalTextDecoration: true,
				__experimentalLetterSpacing: true,
				__experimentalDefaultControls: {
					fontSize: true,
					fontAppearance: true,
				},
			},
			__experimentalBorder: {
				radius: true,
				width: true,
				color: true,
				style: true,
				__experimentalDefaultControls: {
					radius: false,
					width: false,
					color: false,
					style: false,
				},
			},
			interactivity: { clientNavigation: true },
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
			alignWide: false,
			spacing: {
				margin: true,
				padding: true,
				__experimentalDefaultControls: {
					margin: false,
					padding: false,
				},
			},
			__experimentalBorder: {
				__experimentalSkipSerialization: true,
				radius: true,
				width: true,
				color: true,
				style: true,
				__experimentalDefaultControls: { radius: true },
			},
			color: { text: false, background: false },
			filter: { duotone: true },
			interactivity: { clientNavigation: true },
		},
	},
};

/**
 * Sets whether the site uses Newspack's author blocks, as the editor config's
 * `newspackAuthorBlocks` says (`Rolling_Coverage_Block::uses_newspack_author_blocks()`).
 *
 * @param {boolean} uses Whether the site uses them.
 */
export function setUsesNewspackAuthorBlocks( uses: boolean ) {
	(
		window as unknown as {
			newspackRollingCoverageBlock: Record< string, unknown >;
		}
	 ).newspackRollingCoverageBlock.newspackAuthorBlocks = uses;
}

/**
 * Registers the stand-ins and, as newspack-plugin with the Byline update
 * does, says the site uses them.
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

	setUsesNewspackAuthorBlocks( true );
}

/**
 * Unregisters whichever stand-ins are registered and says the site doesn't
 * use them.
 */
export function unregisterNewspackAuthorBlocks() {
	for ( const name of NEWSPACK_AUTHOR_BLOCK_NAMES ) {
		if ( getBlockType( name ) ) {
			unregisterBlockType( name );
		}
	}

	setUsesNewspackAuthorBlocks( false );
}
