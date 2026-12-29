/**
 * External dependencies.
 */
import type { ComponentType, ReactNode } from 'react';
import { DataViews as CoreDataViews } from '@wordpress/dataviews/wp';
import { useEffect, useRef } from '@wordpress/element';
import { Stack } from '@wordpress/ui';
import SharedDataViews from 'newspack-components/dist/esm/dataviews';

/**
 * Internal dependencies.
 */
import type { DataViewsWrapperProps } from '../types';

// DataViews has complex conditional prop types that don't cast directly.
// Double-assert through unknown to bridge the type gap (per TS2352 suggestion).
const TypedDataViews = SharedDataViews as unknown as ComponentType<
	Record< string, unknown >
>;

/**
 * The shared toolbar with its filter chips, for a list that keeps some filters
 * under "Add filter": the shared `inlineFilters` makes every field with a
 * `filterBy` a chip, so such a list composes the same toolbar itself.
 *
 * @param {Object}    props        Component props.
 * @param {ReactNode} props.header Content shown after the view options.
 */
function ChosenFiltersLayout( { header }: { header?: ReactNode } ) {
	return (
		<>
			<Stack
				direction="row"
				justify="space-between"
				align="flex-start"
				gap="xs"
				className="dataviews__view-actions"
			>
				<Stack
					direction="row"
					align="center"
					gap="sm"
					wrap="wrap"
					className="dataviews__search"
				>
					<CoreDataViews.Search />
					<CoreDataViews.Filters />
				</Stack>
				<Stack
					direction="row"
					align="center"
					gap="xs"
					className="newspack-dataviews__view-config"
				>
					<CoreDataViews.LayoutSwitcher />
					<CoreDataViews.ViewConfig />
					{ header }
				</Stack>
			</Stack>
			<CoreDataViews.Layout />
			<SharedDataViews.Footer />
		</>
	);
}

/**
 * The shared DataViews with this plugin's defaults (getItemId, defaultLayouts,
 * isItemClickable) and its filters as chips beside the search.
 *
 * DataViews makes the list inert while it loads, which drops focus to the
 * page, so once loading ends the wrapper gives focus back to the element in
 * the list that last had it, unless focus has moved elsewhere meanwhile.
 */
function DataViewsWrapper< T extends { id: number | string } >( {
	data,
	fields,
	view,
	onChangeView,
	actions,
	paginationInfo,
	isLoading,
	onClickItem,
	isItemClickable,
	header,
	defaultLayouts,
	config,
	fitColumns,
	countLabel,
}: DataViewsWrapperProps< T > ) {
	const keepsFiltersUnderAdd = fields.some(
		( field ) => field.filterBy && field.filterBy.isPrimary === false
	);

	const lastFocusedRef = useRef< HTMLElement | null >( null );
	const wasLoadingRef = useRef( isLoading );
	useEffect( () => {
		if ( wasLoadingRef.current && ! isLoading ) {
			const element = lastFocusedRef.current;
			window.requestAnimationFrame( () => {
				const active = element?.ownerDocument.activeElement;
				if (
					element?.isConnected &&
					( ! active || active === element.ownerDocument.body )
				) {
					element.focus();
				}
			} );
		}
		wasLoadingRef.current = isLoading;
	}, [ isLoading ] );

	return (
		<div
			className="newspack-rolling-coverage-dataviews"
			onFocus={ ( event ) => {
				lastFocusedRef.current = event.target;
			} }
		>
			<TypedDataViews
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				actions={ actions }
				paginationInfo={ paginationInfo }
				isLoading={ isLoading }
				defaultLayouts={ defaultLayouts ?? { table: {} } }
				isItemClickable={
					onClickItem
						? ( isItemClickable ?? ( () => true ) )
						: undefined
				}
				onClickItem={ onClickItem }
				config={ config }
				getItemId={ ( item: T ) => String( item.id ) }
				header={ header }
				inlineFilters={ ! keepsFiltersUnderAdd }
				fitColumns={ fitColumns }
				countLabel={ countLabel }
			>
				{ keepsFiltersUnderAdd ? (
					<ChosenFiltersLayout header={ header } />
				) : undefined }
			</TypedDataViews>
		</div>
	);
}

export { DataViewsWrapper };
