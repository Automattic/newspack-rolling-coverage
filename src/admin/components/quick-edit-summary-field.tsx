/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { useMemo, useState } from '@wordpress/element';
import { Button, Dropdown } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { pencil } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';

interface QuickEditSummaryFieldProps {
	label: string;
	value: ReactNode;
	/** The popover's content; a row without it is read-only. */
	renderContent?: ( props: { onClose: () => void } ) => ReactNode;
	contentClassName?: string;
}

/**
 * A row of the Entry tab, with the markup of the post editor's summary rows
 * from WordPress 7.2 (DataForm's panel layout), so it takes their styles:
 * the label, the value, and a pencil that opens the row's popover. The
 * pencil's hit area covers the whole row. A read-only row has no pencil.
 *
 * @param {QuickEditSummaryFieldProps} props Component props.
 */
function QuickEditSummaryField( {
	label,
	value,
	renderContent,
	contentClassName,
}: QuickEditSummaryFieldProps ) {
	const [ popoverAnchor, setPopoverAnchor ] = useState< HTMLElement | null >(
		null
	);
	const popoverProps = useMemo(
		() => ( {
			anchor: popoverAnchor,
			placement: 'left-start' as const,
			offset: 36,
			shift: true,
		} ),
		[ popoverAnchor ]
	);
	const controlId = useInstanceId(
		QuickEditSummaryField,
		'newspack-rolling-coverage-quick-edit-summary-field__control'
	) as string;

	const renderTrigger = ( isOpen = false, onToggle?: () => void ) => (
		<div
			className={ [
				'dataforms-layouts-panel__field-trigger',
				'dataforms-layouts-panel__field-trigger--label-side',
				onToggle ? '' : 'is-disabled',
			]
				.filter( Boolean )
				.join( ' ' ) }
		>
			<span className="dataforms-layouts-panel__field-label dataforms-layouts-panel__field-label--label-position-side">
				{ label }
			</span>
			<span
				id={ controlId }
				className="dataforms-layouts-panel__field-control"
			>
				{ value }
			</span>
			{ onToggle && (
				<Button
					className="dataforms-layouts-panel__field-trigger-icon"
					label={ sprintf(
						/* translators: %s: The name of the field, such as Status. */
						__( 'Edit %s', 'newspack-rolling-coverage' ),
						label
					) }
					icon={ pencil }
					size="small"
					aria-expanded={ isOpen }
					aria-haspopup="dialog"
					aria-describedby={ controlId }
					onClick={ onToggle }
				/>
			) }
		</div>
	);

	return (
		<div
			ref={ setPopoverAnchor }
			className="dataforms-layouts-panel__field-dropdown-anchor"
		>
			{ renderContent ? (
				<Dropdown
					contentClassName={ contentClassName }
					popoverProps={ popoverProps }
					focusOnMount="firstInputElement"
					renderToggle={ ( { isOpen, onToggle } ) =>
						renderTrigger( isOpen, onToggle )
					}
					renderContent={ renderContent }
				/>
			) : (
				renderTrigger()
			) }
		</div>
	);
}

export { QuickEditSummaryField };
