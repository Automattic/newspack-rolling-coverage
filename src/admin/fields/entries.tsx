/**
 * External dependencies
 */
import type { ReactNode } from 'react';
import { Tooltip } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Link, Stack, VisuallyHidden } from '@wordpress/ui';
import { Icon, pin, wordpress } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import type {
	Field,
	ViewState,
	Entry,
	EntryAuthor,
	CoverageAuthor,
	AdminConfig,
} from '../types';
import { SlackIcon } from '../shared/icons/slack-icon';
import { UserRow } from '../shared/user-row';
import CellList from 'newspack-components/dist/esm/cell-list';
import { formatSiteDateTime } from 'newspack-components/dist/esm/dataviews/format-date';
import StatusIndicator from 'newspack-components/dist/esm/status-indicator';
import {
	getEntrySource,
	getStatusLabel,
	STATUS_ELEMENTS,
	POST_STATUS_INDICATORS,
	getRawTitle,
	getEntryAuthors,
	getRawAuthor,
	getCategoryNames,
	getTerms,
	getTagNames,
	getBreakoutStatus,
	getArchivedStatus,
	ARCHIVED_ELEMENTS,
	SOURCE_SLACK,
	SOURCE_WORDPRESS,
} from '../utils/fields';

const BREAKOUT_ELEMENTS = [
	{ value: 'publish', label: __( 'Published', 'newspack-rolling-coverage' ) },
	{ value: 'draft', label: __( 'Draft', 'newspack-rolling-coverage' ) },
	{ value: 'pending', label: __( 'Pending', 'newspack-rolling-coverage' ) },
	{ value: 'future', label: __( 'Scheduled', 'newspack-rolling-coverage' ) },
	{ value: 'private', label: __( 'Private', 'newspack-rolling-coverage' ) },
	{ value: 'trash', label: __( 'Trashed', 'newspack-rolling-coverage' ) },
	{ value: 'none', label: __( 'None', 'newspack-rolling-coverage' ) },
];

/**
 * A cell's list of names, which stays open across the refreshes that remount
 * it.
 *
 * @param {Object}      props          Component props.
 * @param {string}      props.cell     The cell's ID.
 * @param {Set<string>} props.expanded IDs of the cells the reader has opened.
 * @param {ReactNode[]} props.children The names.
 */
function EntryCellList( {
	cell,
	expanded,
	children,
}: {
	cell: string;
	expanded: Set< string >;
	children: ReactNode[];
} ) {
	if ( ! children.length ) {
		return <span>—</span>;
	}
	return (
		<CellList
			defaultExpanded={ expanded.has( cell ) }
			onToggle={ ( isExpanded ) => {
				if ( isExpanded ) {
					expanded.add( cell );
				} else {
					expanded.delete( cell );
				}
			} }
		>
			{ children }
		</CellList>
	);
}

/**
 * Field definitions for the entry DataViews table.
 *
 * @param {AdminConfig} config Admin config containing edit URLs.
 * @return {Field<Entry>[]} Field definitions for the entry DataViews table.
 */
function getEntryFields(
	config: AdminConfig,
	authorOptions: CoverageAuthor[] = [],
	onFilterByAuthor?: ( author: EntryAuthor ) => void,
	expandedCells: Set< string > = new Set()
): Field< Entry >[] {
	return [
		{
			id: 'id',
			type: 'text',
			label: __( 'Post ID', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => String( item.id ),
			filterBy: {
				isPrimary: false,
				operators: [ 'is' ],
			},
		},
		{
			id: 'title',
			type: 'text',
			label: __( 'Title', 'newspack-rolling-coverage' ),
			enableHiding: false,
			enableGlobalSearch: true,
			enableSorting: false,
			getValue: ( { item } ) => getRawTitle( item ),
			render: ( { item } ) => {
				const title =
					item.title?.rendered ||
					item.summary ||
					__( '(no title)', 'newspack-rolling-coverage' );
				const isFromSlack = getEntrySource( item ) === SOURCE_SLACK;
				const isPinnedFirst = item.pinned || item.isSummary;
				let sourceLabel;
				if ( item.isSummary ) {
					sourceLabel = isFromSlack
						? __(
								'Summary, from Slack',
								'newspack-rolling-coverage'
							)
						: __(
								'Summary, from WordPress',
								'newspack-rolling-coverage'
							);
				} else if ( isPinnedFirst ) {
					sourceLabel = isFromSlack
						? __(
								'Pinned, from Slack',
								'newspack-rolling-coverage'
							)
						: __(
								'Pinned, from WordPress',
								'newspack-rolling-coverage'
							);
				} else {
					sourceLabel = isFromSlack
						? __( 'From Slack', 'newspack-rolling-coverage' )
						: __( 'From WordPress', 'newspack-rolling-coverage' );
				}

				let marker;
				if ( isPinnedFirst ) {
					marker = (
						<Icon
							className={
								isFromSlack
									? 'newspack-rolling-coverage-entry-title__pin newspack-rolling-coverage-entry-title__pin--slack'
									: 'newspack-rolling-coverage-entry-title__pin'
							}
							icon={ pin }
							size={ 18 }
						/>
					);
				} else if ( isFromSlack ) {
					marker = <SlackIcon size={ 10 } />;
				} else {
					marker = <Icon icon={ wordpress } size={ 12 } />;
				}

				return (
					<Stack
						render={ <span /> }
						direction="row"
						align="flex-start"
						gap="sm"
					>
						<span
							className="newspack-rolling-coverage-entry-title__source"
							title={ sourceLabel }
						>
							{ marker }
							<VisuallyHidden render={ <span /> }>
								{ sourceLabel }
							</VisuallyHidden>
						</span>
						{ item.isSummary ? (
							<span>
								{ title }{ ' ' }
								<Badge intent="informational">
									{ __(
										'Summary',
										'newspack-rolling-coverage'
									) }
								</Badge>
							</span>
						) : (
							title
						) }
					</Stack>
				);
			},
			filterBy: {
				isPrimary: false,
				operators: [ 'contains' ],
			},
		},
		{
			id: 'date',
			type: 'datetime',
			label: __( 'Created', 'newspack-rolling-coverage' ),
			enableSorting: true,
			getValueFormatted: ( { item, field } ) =>
				formatSiteDateTime( field.getValue( { item } ) ),
			render: ( { item, field } ) => (
				<span className="newspack-dataviews__date">
					{ field.getValueFormatted( { item, field } ) || '—' }
				</span>
			),
		},
		{
			id: 'modified',
			type: 'datetime',
			label: __( 'Modified', 'newspack-rolling-coverage' ),
			enableSorting: true,
			getValueFormatted: ( { item, field } ) =>
				formatSiteDateTime( field.getValue( { item } ) ),
			render: ( { item, field } ) => (
				<span className="newspack-dataviews__date">
					{ field.getValueFormatted( { item, field } ) || '—' }
				</span>
			),
		},
		{
			id: 'author',
			type: 'text',
			label: __( 'Author', 'newspack-rolling-coverage' ),
			enableGlobalSearch: true,
			enableSorting: false,
			elements: authorOptions.map( ( author ) => ( {
				value: author.slug,
				label: author.name,
			} ) ),
			getValue: ( { item } ) => getRawAuthor( item ),
			render: ( { item } ) => {
				return (
					<EntryCellList
						cell={ `author-${ item.id }` }
						expanded={ expandedCells }
					>
						{ getEntryAuthors( item ).map( ( author ) => {
							const row = (
								<UserRow
									key={ author.slug }
									label={ author.name }
									avatarUrls={ author.avatar_urls }
								/>
							);
							if ( ! onFilterByAuthor ) {
								return row;
							}
							return (
								<button
									key={ author.slug }
									type="button"
									className="newspack-rolling-coverage-author-filter"
									aria-label={ sprintf(
										/* translators: %s: author name. */
										__(
											'Show entries by %s',
											'newspack-rolling-coverage'
										),
										author.name
									) }
									onClick={ ( event ) => {
										event.stopPropagation();
										onFilterByAuthor( author );
									} }
								>
									{ row }
								</button>
							);
						} ) }
					</EntryCellList>
				);
			},
			filterBy: {
				isPrimary: false,
				operators: [ 'is' ],
			},
		},
		{
			// Filter only: the source marker sits beside the title instead.
			id: 'source',
			type: 'text',
			label: __( 'Source', 'newspack-rolling-coverage' ),
			enableHiding: false,
			enableSorting: false,
			getValue: ( { item } ) => getEntrySource( item ),
			elements: [
				{
					value: SOURCE_SLACK,
					label: __( 'Slack', 'newspack-rolling-coverage' ),
				},
				{
					value: SOURCE_WORDPRESS,
					label: __( 'WordPress', 'newspack-rolling-coverage' ),
				},
			],
			filterBy: {
				isPrimary: false,
				operators: [ 'is', 'isNot' ],
			},
		},
		{
			id: 'status',
			type: 'text',
			label: __( 'Status', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => item.status,
			// All roles may see trash; the server scopes results to the user's own entries.
			elements: STATUS_ELEMENTS,
			filterBy: {
				isPrimary: true,
				operators: [ 'is', 'isNot' ],
			},
			render: ( { item } ) => {
				const archivedAt = item.archivedAt ?? 0;

				if ( ! archivedAt ) {
					return (
						<StatusIndicator
							status={ POST_STATUS_INDICATORS[ item.status ] }
						>
							{ getStatusLabel( item.status ) }
						</StatusIndicator>
					);
				}

				// A non-publish status keeps its own label; only a published
				// entry reads as "Archived". The icon flags the archive either way.
				const label =
					item.status === 'publish'
						? __( 'Archived', 'newspack-rolling-coverage' )
						: getStatusLabel( item.status );

				const archivedDate = formatSiteDateTime(
					new Date( archivedAt * 1000 )
				);

				return (
					<Tooltip
						className="newspack-rolling-coverage-archived-tooltip"
						text={ sprintf(
							// translators: %s: date the entry was archived.
							__(
								"Archived on %s. This entry can't be pinned, trashed, or given a new breakout post. Unarchive it to allow those actions.",
								'newspack-rolling-coverage'
							),
							archivedDate
						) }
					>
						<StatusIndicator
							className="newspack-rolling-coverage-status-archived"
							status={
								item.status === 'publish'
									? 'ended'
									: POST_STATUS_INDICATORS[ item.status ]
							}
							tone={
								item.status === 'publish'
									? 'neutral'
									: undefined
							}
						>
							{ label }
						</StatusIndicator>
					</Tooltip>
				);
			},
		},
		{
			id: 'categories',
			type: 'text',
			label: __( 'Categories', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => getCategoryNames( item ),
			render: ( { item } ) => (
				<EntryCellList
					cell={ `categories-${ item.id }` }
					expanded={ expandedCells }
				>
					{ getTerms( item, 'category' ).map( ( term ) => (
						<span key={ term.id }>{ term.name }</span>
					) ) }
				</EntryCellList>
			),
			filterBy: {
				isPrimary: false,
				operators: [ 'contains' ],
			},
		},
		{
			id: 'tags',
			type: 'text',
			label: __( 'Tags', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => getTagNames( item ),
			render: ( { item } ) => (
				<EntryCellList
					cell={ `tags-${ item.id }` }
					expanded={ expandedCells }
				>
					{ getTerms( item, 'post_tag' ).map( ( term ) => (
						<span key={ term.id }>{ term.name }</span>
					) ) }
				</EntryCellList>
			),
			filterBy: {
				isPrimary: false,
				operators: [ 'contains' ],
			},
		},
		{
			id: 'breakout',
			type: 'text',
			label: __( 'Breakout', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => getBreakoutStatus( item ),
			render: ( { item } ) => {
				const breakoutPostId = item.rolling_coverage_breakout_post_id;
				if (
					! item.rolling_coverage_breakout_status ||
					! breakoutPostId
				) {
					return <span>—</span>;
				}
				const breakoutStatus = item.rolling_coverage_breakout_status;
				return (
					<StatusIndicator
						status={ POST_STATUS_INDICATORS[ breakoutStatus ] }
					>
						<Link
							href={ `${ config.adminUrls.editEntry }&post=${ breakoutPostId }` }
							openInNewTab
						>
							{ getStatusLabel( breakoutStatus ) }
						</Link>
					</StatusIndicator>
				);
			},
			elements: BREAKOUT_ELEMENTS,
			filterBy: {
				isPrimary: false,
				operators: [ 'is', 'isNot' ],
			},
		},
		{
			id: 'archived',
			type: 'text',
			label: __( 'Archived', 'newspack-rolling-coverage' ),
			enableSorting: false,
			getValue: ( { item } ) => getArchivedStatus( item ),
			elements: ARCHIVED_ELEMENTS,
			filterBy: {
				isPrimary: false,
				operators: [ 'is', 'isNot' ],
			},
		},
	];
}

/**
 * Default view state for the entry list.
 */
const defaultEntryView: ViewState = {
	type: 'table',
	perPage: 20,
	page: 1,
	sort: { field: 'date', direction: 'desc' },
	search: '',
	filters: [ { field: 'status', operator: 'isNot', value: 'trash' } ],
	fields: [ 'status', 'author', 'breakout', 'categories', 'modified' ],
	titleField: 'title',
};

export { getEntryFields, defaultEntryView };
