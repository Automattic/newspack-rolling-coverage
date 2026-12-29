/**
 * WordPress dependencies
 */
import { InnerBlocks } from '@wordpress/block-editor';
import {
	getBlockType,
	type Block,
	type BlockDeprecation,
} from '@wordpress/blocks';
import { createElement } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { marginStyles, withoutMargin, type StyleAttribute } from './margin';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Attributes = Record< string, any >;

/**
 * What the core Button held that the block sets itself: it is always a
 * `<button>`, with no link.
 */
const FIXED_BUTTON_ATTRIBUTES = [
	'tagName',
	'type',
	'url',
	'linkTarget',
	'rel',
	'placeholder',
	'lock',
	'metadata',
	'text',
	'style',
];

const isEmpty = ( value: unknown ): boolean =>
	value === undefined ||
	( typeof value === 'object' &&
		value !== null &&
		Object.keys( value ).length === 0 );

function withoutEmpty( attributes: Attributes ): Attributes {
	return Object.fromEntries(
		Object.entries( attributes ).filter(
			( [ , value ] ) => ! isEmpty( value )
		)
	);
}

function omit( attributes: Attributes, names: string[] ): Attributes {
	return Object.fromEntries(
		Object.entries( attributes ).filter(
			( [ name ] ) => ! names.includes( name )
		)
	);
}

function firstBlock( blocks: Block[], name: string ): Block | undefined {
	for ( const block of blocks ) {
		const found =
			block.name === name ? block : firstBlock( block.innerBlocks, name );

		if ( found ) {
			return found;
		}
	}

	return undefined;
}

/**
 * The block's metadata with what the blocks inside it held: where they were
 * hidden, their notes, a name someone gave them, and the bindings of the
 * button's text.
 *
 * @param {Object}   own         The block's metadata.
 * @param {Object[]} inner       The inner blocks' metadata, the outermost first.
 * @param {string}   defaultName The name the plugin gave the inner blocks.
 * @return {Object} The metadata.
 */
function mergeMetadata(
	own: Attributes = {},
	inner: Attributes[],
	defaultName: string
): Attributes {
	const names = inner
		.map( ( { name } ) => name )
		.filter( ( name ) => name && name !== defaultName );
	const visibilities = [ own, ...inner ]
		.map( ( { blockVisibility } ) => blockVisibility )
		.filter( ( visibility ) => visibility !== undefined );
	const viewport = Object.assign(
		{},
		...visibilities.map( ( visibility ) =>
			Object.fromEntries(
				Object.entries( visibility?.viewport ?? {} ).filter(
					( [ , isVisible ] ) => isVisible === false
				)
			)
		)
	);
	const { url, ...bindings } = Object.assign(
		{},
		...inner.map( ( item ) => item.bindings ?? {} )
	);

	return withoutEmpty( {
		...Object.assign( {}, ...[ ...inner ].reverse() ),
		...own,
		name: own.name ?? names[ 0 ],
		bindings,
		blockVisibility: visibilities.includes( false )
			? false
			: withoutEmpty( { viewport } ),
	} );
}

/**
 * Turns a button block that held a locked core Buttons > Button into the
 * single block it is now, as the block is parsed. A change made while parsing
 * is part of the content as loaded, so it neither marks the post as changed
 * nor makes an undo step; the next save for any other reason stores it.
 *
 * The server renders the earlier content as it was saved, so a post nobody
 * saves again keeps its button (`Button_Block`).
 *
 * @param {string} blockName   The block's name.
 * @param {Object} attributes  The attributes the block had.
 * @param {string} defaultName The name the plugin gave the inner blocks.
 * @return {Object} The deprecation.
 */
function buttonBlockMigration< T extends Attributes >(
	blockName: string,
	attributes: Record< string, unknown >,
	defaultName: string
): BlockDeprecation< T > {
	const migration: BlockDeprecation< Attributes, Attributes > = {
		apiVersion: 3,
		attributes: attributes as BlockDeprecation<
			Attributes,
			Attributes
		>[ 'attributes' ],
		supports: { html: false, customClassName: false, reusable: false },
		save: () => createElement( InnerBlocks.Content ),
		isEligible: ( _attributes, innerBlocks ) => innerBlocks.length > 0,
		migrate( own, innerBlocks ) {
			const buttons =
				firstBlock( innerBlocks, 'core/buttons' )?.attributes ?? {};
			const button =
				firstBlock( innerBlocks, 'core/button' )?.attributes ?? {};
			const known = Object.keys(
				getBlockType( blockName )?.attributes ?? {}
			);
			const styles = omit( button, FIXED_BUTTON_ATTRIBUTES );
			const unknown = Object.keys( styles ).filter(
				( name ) => ! known.includes( name )
			);
			const buttonsStyle = ( buttons.style ?? {} ) as StyleAttribute;
			const buttonStyle = withoutMargin(
				( button.style ?? {} ) as StyleAttribute
			);
			const margins = marginStyles( buttonsStyle );

			return [
				withoutEmpty( {
					...own,
					...omit( styles, unknown ),
					style: mergeStyles( buttonStyle, margins ),
					text:
						button.text === undefined
							? undefined
							: String( button.text ),
					layout: buttons.layout,
					metadata: mergeMetadata(
						own.metadata,
						[ buttons.metadata ?? {}, button.metadata ?? {} ],
						defaultName
					),
					buttonsAttributes: withoutEmpty( {
						...omit( buttons, [
							'layout',
							'lock',
							'metadata',
							'style',
						] ),
						style: withoutMargin( buttonsStyle ),
					} ),
					buttonAttributes: omit(
						styles,
						Object.keys( styles ).filter( ( name ) =>
							known.includes( name )
						)
					),
				} ),
				[],
			];
		},
	};

	return migration as unknown as BlockDeprecation< T >;
}

function mergeStyles(
	style: StyleAttribute,
	margins: StyleAttribute
): StyleAttribute {
	const merged: StyleAttribute = { ...style };

	for ( const [ key, value ] of Object.entries( margins ) ) {
		merged[ key ] =
			value && typeof value === 'object' && ! Array.isArray( value )
				? mergeStyles(
						( merged[ key ] ?? {} ) as StyleAttribute,
						value as StyleAttribute
					)
				: value;
	}

	return merged;
}

export { buttonBlockMigration };
