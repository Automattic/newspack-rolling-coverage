/**
 * External dependencies
 */
import {
	useState,
	useCallback,
	useLayoutEffect,
	useMemo,
} from '@wordpress/element';
import { ExternalLink } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { __, _x } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';
import { Stack } from '@wordpress/ui';
import { Drawer } from 'newspack-components/dist/esm/drawer';

/**
 * Internal dependencies
 */
import { ErrorNotice } from '../shared/error-notice';
import { saveCoverage } from '../utils/coverage-api';
import { notifySuccess } from '../utils/notices';
import { useAdminContext } from '../hooks/useAdminContext';
import { useStatusLabels } from '../utils/status-labels';
import type {
	CoverageDrawerProps,
	Coverage,
	CoverageFormData,
	StatusLabels,
} from '../types';

/**
 * The drawer's fields, with the statuses named after the site's status
 * indicator labels.
 *
 * @param {StatusLabels} labels The site's status labels.
 * @return {Object[]} DataForm fields.
 */
function getCoverageFormFields( labels: StatusLabels ) {
	return [
		{
			id: 'name',
			type: 'text' as const,
			label: __( 'Name', 'newspack-rolling-coverage' ),
			description: (
				<>
					{ __(
						'Used as the headline in LiveBlogPosting structured data when this liveblog is shown on a page or post. Choose a reader-facing title rather than an internal label.',
						'newspack-rolling-coverage'
					) }{ ' ' }
					<ExternalLink href="https://schema.org/LiveBlogPosting">
						{ __( 'Learn more', 'newspack-rolling-coverage' ) }
					</ExternalLink>
				</>
			),
			required: true,
		},
		{
			id: 'description',
			type: 'text' as const,
			label: __( 'Description', 'newspack-rolling-coverage' ),
			description: __(
				'An internal note about this liveblog. Readers never see it.',
				'newspack-rolling-coverage'
			),
		},
		{
			id: 'status',
			type: 'text' as const,
			label: __( 'Status', 'newspack-rolling-coverage' ),
			Edit: 'radio' as const,
			elements: [
				{ value: 'active', label: labels.active },
				{ value: 'paused', label: labels.paused },
				{ value: 'archived', label: labels.archived },
			],
		},
		{
			id: 'canonicalUrl',
			type: 'text' as const,
			label: __( 'Main page', 'newspack-rolling-coverage' ),
			placeholder: __(
				'https://example.com/live-coverage',
				'newspack-rolling-coverage'
			),
			description: __(
				"The page readers land on when they open a link to one of this liveblog's entries. It's filled in when the first post or page showing all of this liveblog's entries is published, and changes only when you change it.",
				'newspack-rolling-coverage'
			),
		},
		{
			id: 'adsDisabled',
			type: 'text' as const,
			label: __( 'Advertising', 'newspack-rolling-coverage' ),
			description: __(
				'Disable ads for this liveblog, useful for emergency or other sensitive news coverage.',
				'newspack-rolling-coverage'
			),
			elements: [
				{
					value: 'enabled',
					label: _x(
						'Enabled',
						'advertising',
						'newspack-rolling-coverage'
					),
				},
				{
					value: 'disabled',
					label: _x(
						'Disabled',
						'advertising',
						'newspack-rolling-coverage'
					),
				},
			],
			getValue: ( { item }: { item: CoverageFormData } ) =>
				item.adsDisabled ? 'disabled' : 'enabled',
			setValue: ( { value }: { value: string } ) => ( {
				adsDisabled: value === 'disabled',
			} ),
			Edit: 'toggleGroup' as const,
		},
	];
}

const coverageForm = {
	type: 'regular' as const,
	fields: [
		{ id: 'name' },
		{ id: 'description' },
		{ id: 'canonicalUrl' },
		{ id: 'status' },
		{ id: 'adsDisabled' },
	],
};

/**
 * Form values for a coverage, or the defaults for a new one.
 *
 * @param coverage                Coverage being edited, or null when creating.
 * @param taxMeta                 Term meta keys from the admin config.
 * @param taxMeta.statusKey       Status meta key.
 * @param taxMeta.canonicalUrlKey Canonical URL meta key.
 * @param taxMeta.adsDisabledKey  Ads-disabled meta key.
 */
function getFormData(
	coverage: Coverage | null,
	taxMeta: {
		statusKey: string;
		canonicalUrlKey: string;
		adsDisabledKey: string;
	}
): CoverageFormData {
	return {
		name: decodeEntities( coverage?.name || '' ),
		description: coverage?.description || '',
		status:
			( coverage?.meta?.[
				taxMeta.statusKey
			] as CoverageFormData[ 'status' ] ) || 'active',
		canonicalUrl:
			( coverage?.meta?.[ taxMeta.canonicalUrlKey ] as string ) || '',
		adsDisabled: Boolean( coverage?.meta?.[ taxMeta.adsDisabledKey ] ),
	};
}

/**
 * Drawer form for creating or editing a coverage term, using DataForm for
 * field rendering. Detects edit vs. create mode based on whether `coverage`
 * is provided. Stays mounted so the drawer can play its exit animation.
 *
 * @param {CoverageDrawerProps} props Component props.
 */
function CoverageDrawer( {
	isOpen,
	coverage,
	onClose,
	onSaved,
}: CoverageDrawerProps ) {
	const { restBaseUrls, taxMeta } = useAdminContext();
	const statusLabels = useStatusLabels();
	const coverageFields = useMemo(
		() => getCoverageFormFields( statusLabels ),
		[ statusLabels ]
	);
	const isEditing = coverage !== null;
	const initialData = useMemo(
		() => getFormData( coverage, taxMeta ),
		[ coverage, taxMeta ]
	);
	const [ data, setData ] = useState< CoverageFormData >( initialData );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const isValid = data.name.trim().length > 0;
	const isDirty = JSON.stringify( data ) !== JSON.stringify( initialData );

	useLayoutEffect( () => {
		if ( isOpen ) {
			setData( initialData );
			setError( null );
		}
	}, [ isOpen, initialData ] );

	const handleChange = useCallback(
		( edits: Partial< CoverageFormData > ) => {
			setData( ( prev ) => ( { ...prev, ...edits } ) );
			setError( null );
		},
		[]
	);

	const handleSave = async () => {
		setIsSaving( true );
		setError( null );

		const result = await saveCoverage(
			restBaseUrls.coverages,
			taxMeta.statusKey,
			taxMeta.canonicalUrlKey,
			taxMeta.adsDisabledKey,
			data,
			isEditing && coverage ? coverage.id : undefined
		);

		setIsSaving( false );

		if ( result.success ) {
			notifySuccess(
				isEditing
					? __( 'Changes saved.', 'newspack-rolling-coverage' )
					: __( 'Liveblog added.', 'newspack-rolling-coverage' )
			);
			onSaved();
			onClose();
		} else {
			setError(
				result.error ||
					__( 'Failed to save liveblog', 'newspack-rolling-coverage' )
			);
		}
	};

	const title = isEditing
		? __( 'Edit Liveblog', 'newspack-rolling-coverage' )
		: __( 'Add Liveblog', 'newspack-rolling-coverage' );

	return (
		<Drawer.Root
			isOpen={ isOpen }
			isDirty={ isDirty && ! isSaving }
			onRequestClose={ onClose }
		>
			<Drawer.Header>
				<Drawer.Title>{ title }</Drawer.Title>
				<Drawer.CloseIcon />
			</Drawer.Header>
			<Drawer.Content>
				<Stack direction="column" gap="lg">
					<DataForm
						data={ data }
						fields={ coverageFields }
						form={ coverageForm }
						onChange={ handleChange }
					/>
					<ErrorNotice message={ error } />
				</Stack>
			</Drawer.Content>
			<Drawer.Footer>
				<Drawer.Action variant="secondary" closes disabled={ isSaving }>
					{ __( 'Cancel', 'newspack-rolling-coverage' ) }
				</Drawer.Action>
				<Drawer.Action
					variant="primary"
					onClick={ handleSave }
					isBusy={ isSaving }
					disabled={
						isSaving || ! isValid || ( isEditing && ! isDirty )
					}
				>
					{ isEditing
						? __( 'Save', 'newspack-rolling-coverage' )
						: __( 'Add', 'newspack-rolling-coverage' ) }
				</Drawer.Action>
			</Drawer.Footer>
		</Drawer.Root>
	);
}

export { CoverageDrawer };
