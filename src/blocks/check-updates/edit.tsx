/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ButtonBlockEdit, {
	type ButtonBlockAttributes,
} from '../shared/button-block-edit';

/**
 * Editor for the Check for Updates block.
 *
 * @param {Object}   props                   Block props.
 * @param {Object}   props.attributes        Block attributes.
 * @param {Function} props.setAttributes     Attribute setter.
 * @param {Function} props.insertBlocksAfter Inserts blocks after this one.
 */
export default function Edit( {
	attributes,
	setAttributes,
	insertBlocksAfter,
}: {
	attributes: ButtonBlockAttributes;
	setAttributes: ( attributes: Partial< ButtonBlockAttributes > ) => void;
	insertBlocksAfter?: ( blocks: unknown[] ) => void;
} ) {
	const label = __( 'Check for updates', 'newspack-rolling-coverage' );

	return (
		<ButtonBlockEdit
			attributes={ attributes }
			setAttributes={ setAttributes }
			insertBlocksAfter={ insertBlocksAfter }
			label={ label }
		/>
	);
}
