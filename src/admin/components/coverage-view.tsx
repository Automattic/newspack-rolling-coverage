/**
 * External dependencies
 */
import { useNavigate, useOutletContext, useSearchParams } from 'react-router';
import { useState, useCallback, useEffect, useMemo } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { View } from '@wordpress/dataviews';
import { filterSortAndPaginate } from '@wordpress/dataviews/wp';

/**
 * Internal dependencies
 */
import { ErrorNotice } from '../shared/error-notice';
import { useCoverages } from '../hooks/useCoverages';
import { getCoverage } from '../utils/coverage-api';
import { DataViewsWrapper } from './data-views-wrapper';
import { CoverageDrawer } from './coverage-drawer';
import { SlackConnectionDrawer } from './slack-connection-drawer';
import { PlacementsDrawer } from './placements-drawer';
import { useConfirmDialog } from './confirm-dialog';
import { getCoverageActions } from '../actions/coverage-actions';
import {
	getCoverageFields,
	defaultCoverageView,
	withEntryCount,
} from '../fields/coverages';
import { useAdminContext } from '../hooks/useAdminContext';
import { useStatusLabels } from '../utils/status-labels';
import { EmptyState, Stack } from '@wordpress/ui';
import { LoadingState } from '../shared/loading-state';
import { liveStreaming } from '../../shared/icons/live-streaming';
import { useHeader } from '../hooks/useHeader';
import type { Context, ContextExports, Coverage } from '../types';

const FIT_COLUMNS = [ 'count', 'status', 'created_at', 'last_modified' ];

const countLiveblogs = ( count: number, formatted: string ) =>
	sprintf(
		/* translators: %s: number of liveblogs. */
		_n( '%s liveblog', '%s liveblogs', count, 'newspack-rolling-coverage' ),
		formatted
	);

/**
 * Renders the coverage list DataViews with create/edit drawer, Slack connection
 * drawer, and row actions. Clicking a row navigates to its entries via the hash
 * router.
 */
function CoverageView() {
	const config = useAdminContext();
	const navigate = useNavigate();
	const [ context, setContext, refresh ] =
		useOutletContext< ContextExports >();
	const { refreshKey } = context;
	const [ isSlackDrawerOpen, setIsSlackDrawerOpen ] = useState( false );
	const [ slackCoverage, setSlackCoverage ] = useState< Coverage | null >(
		null
	);

	const handleOpenSlackConnect = useCallback( ( coverage: Coverage ) => {
		setSlackCoverage( coverage );
		setIsSlackDrawerOpen( true );
	}, [] );

	const [ isPlacementsOpen, setIsPlacementsOpen ] = useState( false );
	const [ placementsCoverage, setPlacementsCoverage ] =
		useState< Coverage | null >( null );

	const handleOpenPlacements = useCallback( ( coverage: Coverage ) => {
		setPlacementsCoverage( coverage );
		setIsPlacementsOpen( true );
	}, [] );

	const canConnectSlack =
		config.slack.isConfigured && config.capabilities.canManageOptions;
	const statusLabels = useStatusLabels();
	const fields = useMemo(
		() =>
			getCoverageFields(
				config.taxMeta.statusKey,
				config.taxMeta.lastModifiedKey,
				statusLabels,
				canConnectSlack ? handleOpenSlackConnect : undefined
			),
		[
			config.taxMeta.statusKey,
			config.taxMeta.lastModifiedKey,
			statusLabels,
			canConnectSlack,
			handleOpenSlackConnect,
		]
	);
	const [ view, setView ] = useState< View >( defaultCoverageView );
	const shownView = useMemo( () => withEntryCount( view ), [ view ] );

	// Reset to page 1 when filters or search change.
	const handleChangeView = useCallback(
		( newView: View ) => {
			const filtersChanged =
				JSON.stringify( newView.filters ?? [] ) !==
				JSON.stringify( view.filters ?? [] );
			const searchChanged = newView.search !== view.search;
			if ( filtersChanged || searchChanged ) {
				setView( { ...newView, page: 1 } );
			} else {
				setView( newView );
			}
		},
		[ view.filters, view.search ]
	);
	const [ editingCoverage, setEditingCoverage ] = useState< Coverage | null >(
		null
	);
	const [ isDrawerOpen, setIsDrawerOpen ] = useState( false );

	// Fetch the full coverage list: sorting, filtering, and pagination are  applied client-side via filterSortAndPaginate
	const { records, isResolving, hasResolved, hasLoadedOnce, error } =
		useCoverages( {
			search: view.search,
			refreshKey,
		} );
	const isFirstLoad = ! hasLoadedOnce;
	const isEmpty =
		hasResolved && ! isResolving && records?.length === 0 && ! view.search;

	const { data: filteredData, paginationInfo } = useMemo( () => {
		return filterSortAndPaginate( records ?? [], view, fields );
	}, [ records, view, fields ] );

	// The list opens without trashed coverages, so it says how many there are
	// and switches to them, and back.
	const trashedCount = useMemo(
		() =>
			( records ?? [] ).filter(
				( coverage ) =>
					coverage.meta?.[ config.taxMeta.statusKey ] === 'trash'
			).length,
		[ records, config.taxMeta.statusKey ]
	);
	const isTrashView = ( view.filters ?? [] ).some(
		( filter ) =>
			filter.field === 'status' &&
			filter.operator === 'is' &&
			filter.value === 'trash'
	);
	const showTrash = useCallback(
		( show: boolean ) =>
			handleChangeView( {
				...view,
				filters: [
					...( view.filters ?? [] ).filter(
						( filter ) => filter.field !== 'status'
					),
					{
						field: 'status',
						operator: show ? 'is' : 'isNot',
						value: 'trash',
					},
				],
			} ),
		[ view, handleChangeView ]
	);
	let trashToggle: JSX.Element | null = null;
	if ( isTrashView ) {
		trashToggle = (
			<Button
				variant="tertiary"
				size="compact"
				onClick={ () => showTrash( false ) }
			>
				{ __( 'All Liveblogs', 'newspack-rolling-coverage' ) }
			</Button>
		);
	} else if ( trashedCount > 0 ) {
		trashToggle = (
			<Button
				variant="tertiary"
				size="compact"
				onClick={ () => showTrash( true ) }
			>
				{ sprintf(
					/* translators: %d: number of trashed liveblogs. */
					__( 'Trash (%d)', 'newspack-rolling-coverage' ),
					trashedCount
				) }
			</Button>
		);
	}

	const handleOpenCreate = useCallback( () => {
		// A new coverage isn't in the trash, so leave the Trash view to show
		// it; from the empty state, nothing else on screen can.
		if ( isTrashView ) {
			showTrash( false );
		}
		setEditingCoverage( null );
		setIsDrawerOpen( true );
	}, [ isTrashView, showTrash ] );

	const handleOpenEdit = useCallback( ( coverage: Coverage ) => {
		setEditingCoverage( coverage );
		setIsDrawerOpen( true );
	}, [] );

	// A link from the block editor (`#/coverages?edit=<id>`) opens that
	// liveblog's settings. The ID then leaves the URL, so a reload or going
	// back doesn't open them again.
	const [ searchParams, setSearchParams ] = useSearchParams();
	const linkedCoverageId = Number( searchParams.get( 'edit' ) );
	useEffect( () => {
		if ( ! linkedCoverageId ) {
			return;
		}
		// Prevents opening the drawer if the component is unmounted.
		let cancelled = false;
		getCoverage(
			config.restBaseUrls.coverages,
			linkedCoverageId,
			config.capabilities.canManageTerms
		).then( ( coverage ) => {
			if ( cancelled ) {
				return;
			}
			// The same coverages the row's Configure action opens.
			if (
				coverage &&
				config.capabilities.canManageTerms &&
				coverage.meta?.[ config.taxMeta.statusKey ] !== 'trash'
			) {
				handleOpenEdit( coverage );
			}
			setSearchParams( {}, { replace: true } );
		} );
		return () => {
			cancelled = true;
		};
	}, [
		linkedCoverageId,
		config.restBaseUrls.coverages,
		config.capabilities.canManageTerms,
		config.taxMeta.statusKey,
		handleOpenEdit,
		setSearchParams,
	] );

	const handleCloseDrawer = useCallback( () => {
		setIsDrawerOpen( false );
	}, [] );

	const handleSaved = useCallback( () => {
		refresh();
	}, [ refresh ] );

	const handleCloseSlackDrawer = useCallback( () => {
		setIsSlackDrawerOpen( false );
	}, [] );

	const handleNavigateToEntries = useCallback(
		( coverage: Coverage ) => {
			setContext( ( prev: Context ) => ( {
				...prev,
				selectedCoverage: coverage,
			} ) );
			navigate( `/coverages/${ coverage.id }` );
		},
		[ navigate, setContext ]
	);

	const canAddCoverage =
		config.capabilities.canManageTerms && ! isFirstLoad && ! isEmpty;
	const headerActions = useMemo(
		() =>
			canAddCoverage ? (
				<Button variant="primary" onClick={ handleOpenCreate }>
					{ __( 'Add Liveblog', 'newspack-rolling-coverage' ) }
				</Button>
			) : null,
		[ canAddCoverage, handleOpenCreate ]
	);
	useHeader( {
		actions: headerActions,
		count: isFirstLoad ? undefined : paginationInfo.totalItems,
		isEmpty,
		subTitle: config.capabilities.canManageTerms
			? __(
					'Create liveblogs and set whether each one is live, paused, or ended.',
					'newspack-rolling-coverage'
				)
			: __(
					"See every liveblog and whether it's live, paused, or ended.",
					'newspack-rolling-coverage'
				),
	} );

	const { requestConfirm, dialog: confirmDialog } = useConfirmDialog();
	const actions = useMemo(
		() =>
			getCoverageActions(
				config,
				handleSaved,
				handleNavigateToEntries,
				handleOpenEdit,
				handleOpenSlackConnect,
				requestConfirm,
				handleOpenPlacements
			),
		[
			config,
			handleSaved,
			handleNavigateToEntries,
			handleOpenEdit,
			handleOpenSlackConnect,
			requestConfirm,
			handleOpenPlacements,
		]
	);

	return (
		<>
			<ErrorNotice
				className="newspack-rolling-coverage-view-notice"
				message={ error }
			/>
			{ isFirstLoad && (
				<LoadingState
					label={ __(
						'Fetching liveblogs…',
						'newspack-rolling-coverage'
					) }
				/>
			) }
			{ ! isFirstLoad && isEmpty && (
				<Stack direction="column" align="center">
					<EmptyState.Root>
						<EmptyState.Icon icon={ liveStreaming } />
						<EmptyState.Title>
							{ __(
								'Get started with liveblogs',
								'newspack-rolling-coverage'
							) }
						</EmptyState.Title>
						<EmptyState.Description>
							{ __(
								'Follow a developing story with a live stream of short, timestamped updates.',
								'newspack-rolling-coverage'
							) }
						</EmptyState.Description>
						{ config.capabilities.canManageTerms && (
							<EmptyState.Actions>
								<Button
									variant="primary"
									onClick={ handleOpenCreate }
								>
									{ __(
										'Add Liveblog',
										'newspack-rolling-coverage'
									) }
								</Button>
							</EmptyState.Actions>
						) }
					</EmptyState.Root>
				</Stack>
			) }
			{ ! isFirstLoad && ! isEmpty && (
				<DataViewsWrapper
					data={ filteredData }
					fields={ fields }
					view={ shownView }
					onChangeView={ handleChangeView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					isLoading={ isResolving }
					onClickItem={ ( item ) =>
						handleNavigateToEntries( item as Coverage )
					}
					header={ trashToggle ?? undefined }
					countLabel={ countLiveblogs }
					fitColumns={ FIT_COLUMNS }
				/>
			) }

			<CoverageDrawer
				isOpen={ isDrawerOpen }
				coverage={ editingCoverage }
				onClose={ handleCloseDrawer }
				onSaved={ handleSaved }
			/>
			<SlackConnectionDrawer
				isOpen={ isSlackDrawerOpen }
				coverage={ slackCoverage }
				onClose={ handleCloseSlackDrawer }
				onSaved={ handleSaved }
			/>
			<PlacementsDrawer
				isOpen={ isPlacementsOpen }
				coverage={ placementsCoverage }
				onClose={ () => setIsPlacementsOpen( false ) }
			/>
			{ confirmDialog }
		</>
	);
}

export default CoverageView;
