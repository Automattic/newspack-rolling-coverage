/**
 * External dependencies
 */
import classnames from 'classnames';
import type { CSSProperties } from 'react';

/**
 * WordPress dependencies
 */
import {
	BlockControls,
	JustifyContentControl,
	RichText,
	/* eslint-disable @wordpress/no-unsafe-wp-apis */
	__experimentalGetDimensionsClassesAndStyles as getDimensionsProps,
	__experimentalGetShadowClassesAndStyles as getShadowProps,
	__experimentalGetSpacingClassesAndStyles as getSpacingProps,
	__experimentalUseBorderProps as useBorderProps,
	__experimentalUseColorProps as useColorProps,
	/* eslint-enable @wordpress/no-unsafe-wp-apis */
	getTypographyClassesAndStyles,
	useBlockEditingMode,
	useBlockProps,
	useSettings,
} from '@wordpress/block-editor';
import { createBlock, getDefaultBlockName } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { getCSSRules } from '@wordpress/style-engine';

/**
 * Internal dependencies
 */
import { marginStyles, withoutMargin, type StyleAttribute } from './margin';

type Layout = {
	type?: string;
	justifyContent?: string;
	orientation?: string;
	flexWrap?: string;
	verticalAlignment?: string;
};

type ButtonBlockAttributes = {
	text?: string;
	className?: string;
	layout?: Layout;
	style?: StyleAttribute;
	buttonsAttributes?: Record< string, unknown >;
	[ key: string ]: unknown;
};

type DimensionPreset = { slug: string; size: string };

type GlobalStyles =
	| {
			styles?: {
				blocks?: Record<
					string,
					{ variations?: Record< string, StyleAttribute > }
				>;
			};
	  }
	| undefined;

const WIDTH_PRESET = 'var:preset|dimension|';
const NO_STYLES: undefined[] = [];

const inlineStyles = ( style: StyleAttribute ): Record< string, unknown > =>
	Object.fromEntries(
		getCSSRules( style as Parameters< typeof getCSSRules >[ 0 ] ).map(
			( { key, value } ) => [ key, value ]
		)
	);

/**
 * The class names and inline styles core gives a Button, or a Buttons block,
 * from its attributes.
 *
 * @param {Object} attributes Block attributes.
 * @return {Object} `className` and `style`.
 */
function useStyleProps( attributes: Record< string, unknown > ) {
	const color = useColorProps( attributes );
	const border = useBorderProps( attributes );
	const [ fluid, contentLayout ] = useSettings(
		'typography.fluid',
		'layout'
	) as [ unknown, { wideSize?: string } | undefined ];
	const typography = getTypographyClassesAndStyles( attributes, {
		typography: { fluid },
		layout: { wideSize: contentLayout?.wideSize },
	} );
	const style = ( attributes.style ?? {} ) as StyleAttribute & {
		background?: Parameters< typeof getCSSRules >[ 0 ][ 'background' ];
		border?: { radius?: unknown };
		typography?: { fontSize?: unknown };
	};
	const { background } = style;
	const backgroundStyles = inlineStyles( {
		background: {
			...( background?.backgroundImage
				? { backgroundSize: 'cover' }
				: {} ),
			...background,
		},
	} );

	return {
		className: classnames(
			color.className,
			border.className,
			typography.className,
			{
				'has-background':
					background?.backgroundImage || background?.gradient,
				'no-border-radius': style.border?.radius === 0,
				'has-custom-font-size':
					attributes.fontSize || style.typography?.fontSize,
			}
		),
		style: {
			...border.style,
			...color.style,
			...backgroundStyles,
			...getSpacingProps( attributes ).style,
			...getShadowProps( attributes ).style,
			...typography.style,
		} as Record< string, unknown >,
	};
}

/**
 * How the site styles the Button block style a button uses, such as Outline.
 * Core adds these to the page's buttons, and in the editor only to its own.
 *
 * @param {string} className The button's classes.
 * @return {Object} Inline styles.
 */
function useBlockStyleProps(
	className: string = ''
): Record< string, unknown > {
	const blockStyle = className.match( /(?:^|\s)is-style-(\S+)/ )?.[ 1 ];

	return useSelect(
		( select ) => {
			if ( ! blockStyle ) {
				return NO_STYLES;
			}

			const core = select( coreStore ) as unknown as {
				__experimentalGetCurrentThemeBaseGlobalStyles: () => GlobalStyles;
				__experimentalGetCurrentGlobalStylesId: () => string;
				getEditedEntityRecord: (
					kind: string,
					name: string,
					id: string
				) => GlobalStyles;
			};
			const id = core.__experimentalGetCurrentGlobalStylesId();

			return [
				core.__experimentalGetCurrentThemeBaseGlobalStyles(),
				id
					? core.getEditedEntityRecord( 'root', 'globalStyles', id )
					: undefined,
			].map(
				( source ) =>
					source?.styles?.blocks?.[ 'core/button' ]?.variations?.[
						blockStyle
					]
			);
		},
		[ blockStyle ]
	).reduce< Record< string, unknown > >(
		( styles, source ) => ( {
			...styles,
			...inlineStyles( source ?? {} ),
		} ),
		{}
	);
}

/**
 * The class names and inline styles core gives a Button for its width.
 *
 * @param {Object} attributes Block attributes.
 * @return {Object} `className` and `style`.
 */
function useWidthProps( attributes: ButtonBlockAttributes ): {
	className?: string;
	style?: Record< string, unknown >;
} {
	const [ presets ] = useSettings( 'dimensions.dimensionSizes' ) as [
		Record< string, DimensionPreset[] > | undefined,
	];
	const width = ( attributes.style?.dimensions as { width?: string } )?.width;

	if ( ! width ) {
		return {};
	}

	const slug = width.startsWith( WIDTH_PRESET )
		? width.slice( WIDTH_PRESET.length )
		: undefined;
	const size =
		[ 'custom', 'theme', 'default' ]
			.flatMap( ( origin ) => presets?.[ origin ] ?? [] )
			.find( ( preset ) => preset.slug === slug )?.size ?? width;

	if ( ! size.endsWith( '%' ) ) {
		return {
			className: 'has-custom-width',
			style: getDimensionsProps( attributes ).style,
		};
	}

	return {
		className: classnames( 'has-custom-width', 'wp-block-button__width', {
			[ `wp-block-button__width-${ parseFloat( size ) }` ]: [
				'25%',
				'50%',
				'75%',
				'100%',
			].includes( size ),
		} ),
		style: { '--wp--block-button--width': parseFloat( size ) },
	};
}

/**
 * The editor of a block that is one button: core's Button in the elements
 * the site renders it in, with its style controls on the block itself.
 *
 * `wp-block-button` is on the block's own element as well as the button's
 * wrapper: Newspack Block Theme adds the dark colors to the block's element
 * and looks for the button inside it.
 *
 * @param {Object}   props                   Component props.
 * @param {Object}   props.attributes        Block attributes.
 * @param {Function} props.setAttributes     Attribute setter.
 * @param {Function} props.insertBlocksAfter Inserts blocks after this one.
 * @param {string}   props.label             The button's text until it is reworded.
 * @param {string}   props.placeholder       Shown for a button left without text.
 * @param {string}   props.className         Class for the block's element.
 */
export default function ButtonBlockEdit( {
	attributes,
	setAttributes,
	insertBlocksAfter,
	label,
	placeholder,
	className,
}: {
	attributes: ButtonBlockAttributes;
	setAttributes: ( attributes: Partial< ButtonBlockAttributes > ) => void;
	insertBlocksAfter?: ( blocks: unknown[] ) => void;
	label: string;
	placeholder?: string;
	className?: string;
} ) {
	const { text, layout, buttonsAttributes = {} } = attributes;
	const style = attributes.style ?? {};
	const buttonsStyle = ( buttonsAttributes.style ?? {} ) as StyleAttribute;
	const blockProps = useBlockProps( {
		className: classnames( 'wp-block-button', className ),
	} );
	const blockEditingMode = useBlockEditingMode();
	const width = useWidthProps( attributes );
	const button = useStyleProps( {
		...attributes,
		style: withoutMargin( style ),
	} );
	const { writingMode, ...buttonStyle } = button.style;
	const blockStyle = useBlockStyleProps( attributes.className );
	const buttons = useStyleProps( {
		...buttonsAttributes,
		style: {
			...buttonsStyle,
			spacing: {
				...( buttonsStyle.spacing as StyleAttribute ),
				...( marginStyles( style ).spacing as StyleAttribute ),
			},
		},
	} );
	const justification = layout?.justifyContent;

	return (
		<>
			{ blockEditingMode === 'default' && (
				<BlockControls group="block">
					<JustifyContentControl
						allowedControls={ [ 'left', 'center', 'right' ] }
						value={ justification }
						onChange={ ( justifyContent?: string ) =>
							setAttributes( {
								layout: justifyContent
									? {
											...layout,
											type: 'flex',
											justifyContent,
										}
									: undefined,
							} )
						}
						popoverProps={ { placement: 'bottom-start' } }
					/>
				</BlockControls>
			) }
			<div { ...blockProps }>
				<div
					className={ classnames(
						'wp-block-buttons',
						'is-layout-flex',
						buttons.className,
						buttonsAttributes.className as string,
						{
							[ `align${ buttonsAttributes.align }` ]:
								buttonsAttributes.align,
							[ `is-content-justification-${ justification }` ]:
								justification,
							'is-vertical': layout?.orientation === 'vertical',
							'is-nowrap': layout?.flexWrap === 'nowrap',
							[ `is-vertically-aligned-${ layout?.verticalAlignment }` ]:
								layout?.verticalAlignment,
						}
					) }
					style={ buttons.style }
				>
					<div
						className={ classnames(
							'wp-block-button',
							attributes.className,
							width.className
						) }
						style={
							{ ...width.style, writingMode } as CSSProperties
						}
					>
						<RichText
							identifier="text"
							aria-label={ __(
								'Button text',
								'newspack-rolling-coverage'
							) }
							placeholder={
								placeholder ??
								__( 'Add text…', 'newspack-rolling-coverage' )
							}
							value={ text ?? label }
							onChange={ ( value: string ) =>
								setAttributes( { text: value } )
							}
							withoutInteractiveFormatting
							__unstableOnSplitAtEnd={ () =>
								insertBlocksAfter?.( [
									createBlock(
										getDefaultBlockName() ??
											'core/paragraph'
									),
								] )
							}
							className={ classnames(
								'wp-block-button__link',
								button.className,
								'wp-element-button'
							) }
							style={ { ...blockStyle, ...buttonStyle } }
						/>
					</div>
				</div>
			</div>
		</>
	);
}

export type { ButtonBlockAttributes };
