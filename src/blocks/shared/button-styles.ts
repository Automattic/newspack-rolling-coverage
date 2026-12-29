type StyleAttribute = Record< string, unknown >;

const isObject = ( value: unknown ): value is StyleAttribute =>
	typeof value === 'object' && value !== null && ! Array.isArray( value );

const isEmptyObject = ( value: unknown ): boolean =>
	isObject( value ) && ! Object.keys( value ).length;

/**
 * One setting of a block's `style` attribute, on every screen size, mirroring
 * Button_Block::styles_at().
 *
 * @param {Object}   style The `style` attribute.
 * @param {string[]} path  Where the setting is, such as `spacing`, `margin`.
 * @return {Object} A `style` attribute with that setting alone, empty without it.
 */
function stylesAt( style: StyleAttribute, path: string[] ): StyleAttribute {
	const value = path.reduce< unknown >(
		( styles, key ) => ( isObject( styles ) ? styles[ key ] : undefined ),
		style
	);
	const found: StyleAttribute =
		value === undefined
			? {}
			: ( path.reduceRight< unknown >(
					( inner, key ) => ( { [ key ]: inner } ),
					value
				) as StyleAttribute );

	for ( const [ key, screen ] of Object.entries( style ) ) {
		if ( key.startsWith( '@' ) && isObject( screen ) ) {
			const nested = stylesAt( screen, path );

			if ( ! isEmptyObject( nested ) ) {
				found[ key ] = nested;
			}
		}
	}

	return found;
}

/**
 * The margins of a button block, which its container takes.
 *
 * @param {Object} style The `style` attribute.
 * @return {Object} The margins alone.
 */
const marginStyles = ( style: StyleAttribute ): StyleAttribute =>
	stylesAt( style, [ 'spacing', 'margin' ] );

/**
 * The size and place a parent Row, Stack or Grid gives a block.
 *
 * @param {Object} style The `style` attribute.
 * @return {Object} The layout alone.
 */
const layoutStyles = ( style: StyleAttribute ): StyleAttribute =>
	stylesAt( style, [ 'layout' ] );

/**
 * What of a block's `style` attribute styles the button itself, mirroring
 * Button_Block::own_styles().
 *
 * @param {Object} style The `style` attribute.
 * @return {Object} The styles without margins and layout.
 */
function ownStyles( style: StyleAttribute ): StyleAttribute {
	const { layout, ...others } = style;
	const own: StyleAttribute = {};

	for ( const [ key, value ] of Object.entries( others ) ) {
		let kept = value;

		if ( key === 'spacing' && isObject( value ) ) {
			const { margin, ...spacing } = value;
			kept = spacing;
		} else if ( key.startsWith( '@' ) && isObject( value ) ) {
			kept = ownStyles( value );
		}

		if ( ! isEmptyObject( kept ) ) {
			own[ key ] = kept;
		}
	}

	return own;
}

/**
 * Two `style` attributes as one, the second over the first.
 *
 * @param {Object} style The `style` attribute.
 * @param {Object} over  The one that wins.
 * @return {Object} Both.
 */
function mergeStyles(
	style: StyleAttribute,
	over: StyleAttribute
): StyleAttribute {
	const merged: StyleAttribute = { ...style };

	for ( const [ key, value ] of Object.entries( over ) ) {
		const current = merged[ key ];

		merged[ key ] =
			isObject( value ) && isObject( current )
				? mergeStyles( current, value )
				: value;
	}

	return merged;
}

export {
	isEmptyObject,
	layoutStyles,
	marginStyles,
	mergeStyles,
	ownStyles,
	type StyleAttribute,
};
