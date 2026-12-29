type StyleAttribute = Record< string, unknown >;

const isObject = ( value: unknown ): value is StyleAttribute =>
	typeof value === 'object' && value !== null && ! Array.isArray( value );

/**
 * The margins in a block's `style` attribute, on every screen size, mirroring
 * Button_Block::margin_styles().
 *
 * @param {Object} style The `style` attribute.
 * @return {Object} The margins alone, empty without any.
 */
function marginStyles( style: StyleAttribute ): StyleAttribute {
	const margins: StyleAttribute = {};
	const spacing = isObject( style.spacing ) ? style.spacing : {};

	if ( spacing.margin !== undefined ) {
		margins.spacing = { margin: spacing.margin };
	}

	for ( const [ key, value ] of Object.entries( style ) ) {
		if ( key.startsWith( '@' ) && isObject( value ) ) {
			const nested = marginStyles( value );

			if ( Object.keys( nested ).length ) {
				margins[ key ] = nested;
			}
		}
	}

	return margins;
}

/**
 * A block's `style` attribute without its margins, mirroring
 * Button_Block::without_margin().
 *
 * @param {Object} style The `style` attribute.
 * @return {Object} The other styles.
 */
function withoutMargin( style: StyleAttribute ): StyleAttribute {
	const others: StyleAttribute = {};

	for ( const [ key, value ] of Object.entries( style ) ) {
		let kept = value;

		if ( key === 'spacing' && isObject( value ) ) {
			const { margin, ...spacing } = value;
			kept = spacing;
		} else if ( key.startsWith( '@' ) && isObject( value ) ) {
			kept = withoutMargin( value );
		}

		if ( ! isObject( kept ) || Object.keys( kept ).length ) {
			others[ key ] = kept;
		}
	}

	return others;
}

export { marginStyles, withoutMargin, type StyleAttribute };
