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
import {
	layoutStyles,
	marginStyles,
	mergeStyles,
	ownStyles,
	type StyleAttribute,
} from './button-styles';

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

function pick( attributes: Attributes, names: string[] ): Attributes {
	return Object.fromEntries(
		Object.entries( attributes ).filter( ( [ name ] ) =>
			names.includes( name )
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
 * button's text. A button with pattern overrides always keeps its name, which
 * the pages using the pattern store their own text under.
 *
 * @param {Object}  own         The block's metadata.
 * @param {Object}  buttons     The Buttons block's metadata.
 * @param {Object}  button      The Button's metadata.
 * @param {string}  defaultName The name the plugin gave the inner blocks.
 * @param {boolean} hasFallback Whether the site showed a plain button in
 *                              place of a hidden one.
 * @return {Object} The metadata.
 */
function mergeMetadata(
	own: Attributes,
	buttons: Attributes,
	button: Attributes,
	defaultName: string,
	hasFallback: boolean
): Attributes {
	const inner = [ buttons, button ];
	const { url, ...bindings } = button.bindings ?? {};
	const givenName = inner
		.map( ( { name } ) => name )
		.find( ( name ) => name && name !== defaultName );
	const visibilities = [ own, ...inner ].map(
		( { blockVisibility } ) => blockVisibility
	);
	const isHidden =
		own.blockVisibility === false ||
		( ! hasFallback && visibilities.includes( false ) );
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

	return withoutEmpty( {
		...button,
		...buttons,
		...own,
		name: bindings.__default ? button.name : ( own.name ?? givenName ),
		bindings,
		blockVisibility: isHidden ? false : withoutEmpty( { viewport } ),
	} );
}

/**
 * Styles the block's container had, on the block itself and on the Buttons
 * block inside it, for the one container there is now.
 *
 * @param {Object} own     The block's `style` attribute.
 * @param {Object} buttons The Buttons block's `style` attribute.
 * @return {Object} Both, without the margins and layout kept elsewhere.
 */
function containerStyles(
	own: StyleAttribute,
	buttons: StyleAttribute
): StyleAttribute {
	const css = [ own.css, buttons.css ].filter( Boolean ).join( '\n' );

	return {
		...mergeStyles( ownStyles( own ), ownStyles( buttons ) ),
		...( css ? { css } : {} ),
	};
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
 * @param {string}  blockName   The block's name.
 * @param {Object}  attributes  The attributes the block had.
 * @param {string}  defaultName The name the plugin gave the inner blocks.
 * @param {boolean} hasFallback Whether the site shows a plain button in place
 *                              of a hidden one, so readers always have one.
 * @return {Object} The deprecation.
 */
function buttonBlockMigration< T extends Attributes >(
	blockName: string,
	attributes: Record< string, unknown >,
	defaultName: string,
	hasFallback = false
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
			const ownStyle = ( own.style ?? {} ) as StyleAttribute;
			const buttonsStyle = ( buttons.style ?? {} ) as StyleAttribute;
			const buttonStyle = ( button.style ?? {} ) as StyleAttribute;

			return [
				withoutEmpty( {
					...own,
					...pick( styles, known ),
					style: [
						marginStyles( buttonsStyle ),
						layoutStyles( ownStyle ),
					].reduce( mergeStyles, ownStyles( buttonStyle ) ),
					text:
						button.text === undefined
							? undefined
							: String( button.text ),
					layout: buttons.layout,
					metadata: mergeMetadata(
						own.metadata ?? {},
						buttons.metadata ?? {},
						button.metadata ?? {},
						defaultName,
						hasFallback
					),
					buttonsAttributes: withoutEmpty( {
						...omit( buttons, [
							'layout',
							'lock',
							'metadata',
							'style',
						] ),
						style: containerStyles( ownStyle, buttonsStyle ),
					} ),
					buttonAttributes: omit( styles, known ),
				} ),
				[],
			];
		},
	};

	return migration as unknown as BlockDeprecation< T >;
}

export { buttonBlockMigration };
