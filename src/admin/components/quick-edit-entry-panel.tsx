/**
 * External dependencies
 */
import type { ComponentType, ReactNode } from 'react';
import { forwardRef, useMemo, useState } from '@wordpress/element';
import {
	Button,
	Dropdown,
	Icon,
	PanelBody,
	RadioControl,
} from '@wordpress/components';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { __experimentalInspectorPopoverHeader as InspectorPopoverHeader } from '@wordpress/block-editor';
import {
	PostAuthor,
	PostAuthorCheck,
	PostAuthorPanel,
	PostSchedule,
	PostScheduleCheck,
	PostScheduleLabel,
	PostSchedulePanel,
	store as editorStore,
} from '@wordpress/editor';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';
import {
	drafts,
	notAllowed,
	page,
	pending,
	published,
	scheduled,
} from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import { Avatar, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { QuickEditEntryActions } from './quick-edit-entry-actions';
import { QuickEditSummaryField } from './quick-edit-summary-field';
import { useAdminContext } from '../hooks/useAdminContext';
import type { QuickEditEntryPanelProps } from '../types';

// The editor's JS components carry inferred types that mark optional props
// as required.
const SchedulePanel = PostSchedulePanel as unknown as ComponentType;
const ScheduleLabel = PostScheduleLabel as unknown as ComponentType;
const AuthorPanel = PostAuthorPanel as unknown as ComponentType;
const Schedule = PostSchedule as unknown as ComponentType< {
	onClose: () => void;
} >;
const ScheduleCheck = PostScheduleCheck as unknown as ComponentType< {
	children: ReactNode;
} >;
const Author = PostAuthor as unknown as ComponentType;
const AuthorCheck = PostAuthorCheck as unknown as ComponentType< {
	children: ReactNode;
} >;

const STATUS_INFO: Record< string, { label: string; icon: JSX.Element } > = {
	'auto-draft': {
		label: __( 'Draft', 'newspack-rolling-coverage' ),
		icon: drafts,
	},
	draft: { label: __( 'Draft', 'newspack-rolling-coverage' ), icon: drafts },
	pending: {
		label: __( 'Pending', 'newspack-rolling-coverage' ),
		icon: pending,
	},
	private: {
		label: __( 'Private', 'newspack-rolling-coverage' ),
		icon: notAllowed,
	},
	future: {
		label: __( 'Scheduled', 'newspack-rolling-coverage' ),
		icon: scheduled,
	},
	publish: {
		label: __( 'Published', 'newspack-rolling-coverage' ),
		icon: published,
	},
};

const STATUS_OPTIONS = [
	{
		label: __( 'Draft', 'newspack-rolling-coverage' ),
		value: 'draft',
		description: __( 'Not ready to publish.', 'newspack-rolling-coverage' ),
	},
	{
		label: __( 'Pending', 'newspack-rolling-coverage' ),
		value: 'pending',
		description: __(
			'Waiting for review before publishing.',
			'newspack-rolling-coverage'
		),
	},
	{
		label: __( 'Private', 'newspack-rolling-coverage' ),
		value: 'private',
		description: __(
			'Hidden from readers. Only visible in the admin.',
			'newspack-rolling-coverage'
		),
	},
	{
		label: __( 'Scheduled', 'newspack-rolling-coverage' ),
		value: 'future',
		description: __(
			'Publish automatically on a chosen date.',
			'newspack-rolling-coverage'
		),
	},
	{
		label: __( 'Published', 'newspack-rolling-coverage' ),
		value: 'publish',
		description: __( 'Visible to everyone.', 'newspack-rolling-coverage' ),
	},
];

/**
 * A labelled row, laid out like the post editor's summary rows.
 */
const PanelRow = forwardRef<
	HTMLDivElement,
	{ label: string; children: ReactNode }
>( ( { label, children }, ref ) => (
	<Stack direction="row" className="editor-post-panel__row" ref={ ref }>
		<div className="editor-post-panel__row-label">{ label }</div>
		<div className="editor-post-panel__row-control">{ children }</div>
	</Stack>
) );

/**
 * The entry's status and how it can be changed, for the Status row: a
 * trimmed copy of the editor's `PostStatus`, which `@wordpress/editor`
 * doesn't export. Scheduling is done from the Publish row, so Scheduled is
 * only listed while the entry is scheduled; passwords and stickiness stay in
 * the full editor.
 *
 * @param {boolean} canChangeStatus Whether the status can be changed.
 */
function useEntryStatus( canChangeStatus: boolean ) {
	const { status, date, password, hasPublishAction } = useSelect(
		( select ) => {
			const editor = select( editorStore ) as unknown as {
				getEditedPostAttribute: ( attribute: string ) => string;
				getCurrentPost: () => { _links?: Record< string, unknown > };
			};
			return {
				status: editor.getEditedPostAttribute( 'status' ),
				date: editor.getEditedPostAttribute( 'date' ),
				password: editor.getEditedPostAttribute( 'password' ),
				hasPublishAction: Boolean(
					editor.getCurrentPost()._links?.[ 'wp:action-publish' ]
				),
			};
		},
		[]
	);
	const { editPost } = useDispatch( editorStore );

	const info = STATUS_INFO[ status ];
	const isEditable = canChangeStatus && hasPublishAction && Boolean( info );
	// Private can't keep a password, and the password field stays in the
	// full editor, so Private isn't offered while the entry has one.
	const options = STATUS_OPTIONS.filter(
		( option ) =>
			( option.value !== 'future' || status === 'future' ) &&
			( option.value !== 'private' || ! password )
	);

	const handleStatus = ( value: string ) => {
		editPost( {
			status: value,
			...( status === 'future' && new Date( date ) > new Date()
				? { date: null }
				: {} ),
		} );
	};

	const renderOptions = ( { onClose }: { onClose: () => void } ) => (
		<>
			<InspectorPopoverHeader
				title={ __( 'Status', 'newspack-rolling-coverage' ) }
				onClose={ onClose }
			/>
			<RadioControl
				className="editor-change-status__options"
				hideLabelFromVision
				label={ __( 'Status', 'newspack-rolling-coverage' ) }
				options={ options }
				onChange={ handleStatus }
				selected={ status === 'auto-draft' ? 'draft' : status }
			/>
		</>
	);

	return { status, info, isEditable, renderOptions };
}

/**
 * The Status row, before WordPress 7.2.
 *
 * @param {Object}  props                 Component props.
 * @param {boolean} props.canChangeStatus Whether the status can be changed.
 */
function StatusRow( { canChangeStatus }: { canChangeStatus: boolean } ) {
	const { status, info, isEditable, renderOptions } =
		useEntryStatus( canChangeStatus );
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

	return (
		<PanelRow
			label={ __( 'Status', 'newspack-rolling-coverage' ) }
			ref={ setPopoverAnchor }
		>
			{ isEditable ? (
				<Dropdown
					className="editor-post-status"
					contentClassName="editor-change-status__content"
					popoverProps={ popoverProps }
					focusOnMount
					renderToggle={ ( { onToggle, isOpen } ) => (
						<Button
							className="editor-post-status__toggle"
							variant="tertiary"
							size="compact"
							onClick={ onToggle }
							icon={ info.icon }
							aria-label={ sprintf(
								/* translators: %s: The entry's current status. */
								__(
									'Change status: %s',
									'newspack-rolling-coverage'
								),
								info.label
							) }
							aria-expanded={ isOpen }
						>
							{ info.label }
						</Button>
					) }
					renderContent={ renderOptions }
				/>
			) : (
				<div className="editor-post-status is-read-only">
					{ info?.label ?? status }
				</div>
			) }
		</PanelRow>
	);
}

/**
 * The Status row from WordPress 7.2: the status's icon and label, as the
 * post editor's summary shows them.
 *
 * @param {Object}  props                 Component props.
 * @param {boolean} props.canChangeStatus Whether the status can be changed.
 */
function StatusField( { canChangeStatus }: { canChangeStatus: boolean } ) {
	const { status, info, isEditable, renderOptions } =
		useEntryStatus( canChangeStatus );

	return (
		<QuickEditSummaryField
			label={ __( 'Status', 'newspack-rolling-coverage' ) }
			value={
				<Stack direction="row" gap="xs" align="flex-start">
					{ info && (
						<span className="newspack-rolling-coverage-quick-edit-summary-field__icon">
							<Icon
								className="newspack-rolling-coverage-quick-edit-summary-field__glyph"
								icon={ info.icon }
							/>
						</span>
					) }
					<span>{ info?.label ?? status }</span>
				</Stack>
			}
			renderContent={ isEditable ? renderOptions : undefined }
			contentClassName="editor-change-status__content"
		/>
	);
}

/**
 * The Date row from WordPress 7.2, with core's `PostSchedule` in its
 * popover, as `PostSchedulePanel` has. It shows for users who can publish,
 * and read-only for a locked entry.
 *
 * @param {Object}  props                 Component props.
 * @param {boolean} props.canChangeStatus Whether the status and date can be changed.
 */
function DateField( { canChangeStatus }: { canChangeStatus: boolean } ) {
	const label = __( 'Date', 'newspack-rolling-coverage' );

	if ( ! canChangeStatus ) {
		return (
			<QuickEditSummaryField
				label={ label }
				value={ <ScheduleLabel /> }
			/>
		);
	}

	return (
		<ScheduleCheck>
			<QuickEditSummaryField
				label={ label }
				value={ <ScheduleLabel /> }
				renderContent={ ( { onClose } ) => (
					<Schedule onClose={ onClose } />
				) }
				contentClassName="editor-post-schedule__dialog"
			/>
		</ScheduleCheck>
	);
}

/**
 * The author's avatar and name, as the post editor's summary shows them
 * from WordPress 7.2.
 */
function AuthorValue() {
	const { author, hasResolved } = useSelect( ( select ) => {
		const authorId = (
			select( editorStore ) as unknown as {
				getEditedPostAttribute: ( attribute: string ) => number;
			}
		 ).getEditedPostAttribute( 'author' );
		if ( ! authorId ) {
			return { author: null, hasResolved: true };
		}
		const query = {
			include: [ authorId ],
			who: 'authors',
			context: 'view',
		};
		const { getEntityRecords, hasFinishedResolution } = select(
			coreStore
		) as unknown as {
			getEntityRecords: (
				kind: string,
				name: string,
				query: Record< string, unknown >
			) => Array< {
				name: string;
				avatar_urls?: Record< string, string >;
			} > | null;
			hasFinishedResolution: (
				selector: string,
				args: unknown[]
			) => boolean;
		};
		return {
			author: getEntityRecords( 'root', 'user', query )?.[ 0 ] ?? null,
			hasResolved: hasFinishedResolution( 'getEntityRecords', [
				'root',
				'user',
				query,
			] ),
		};
	}, [] );

	if ( ! author?.name ) {
		if ( ! hasResolved ) {
			return null;
		}
		return (
			<span className="dataforms-layouts-panel__field-placeholder">
				{ __( '(no author)', 'newspack-rolling-coverage' ) }
			</span>
		);
	}

	const avatarUrl = author.avatar_urls?.[ 48 ];

	return (
		<Stack direction="row" gap="xs" align="flex-start">
			{ avatarUrl && (
				<span className="newspack-rolling-coverage-quick-edit-summary-field__avatar">
					<Avatar.Root size="xs" aria-hidden="true">
						<Avatar.Image src={ avatarUrl } alt="" keepMounted />
					</Avatar.Root>
				</span>
			) }
			<span className="newspack-rolling-coverage-quick-edit-summary-field__name">
				{ decodeEntities( author.name ) }
			</span>
		</Stack>
	);
}

/**
 * The Author row from WordPress 7.2, with core's `PostAuthor` in its
 * popover, as `PostAuthorPanel` has. It shows only to users who can assign
 * the author.
 */
function AuthorField() {
	return (
		<AuthorCheck>
			<QuickEditSummaryField
				label={ __( 'Author', 'newspack-rolling-coverage' ) }
				value={ <AuthorValue /> }
				renderContent={ ( { onClose } ) => (
					<div className="editor-post-author">
						<InspectorPopoverHeader
							title={ __(
								'Author',
								'newspack-rolling-coverage'
							) }
							onClose={ onClose }
						/>
						<Author />
					</div>
				) }
				contentClassName="dataforms-layouts-panel__field-dropdown"
			/>
		</AuthorCheck>
	);
}

/**
 * The Entry tab of the Quick Edit sidebar, laid out like the post editor's
 * summary: the entry's title and actions, then its Status, Publish date and
 * Author. A locked entry's status and date are read-only. A new entry has
 * no row in the list until its first save, so its actions menu waits until
 * then.
 *
 * @param {QuickEditEntryPanelProps} props Component props.
 */
function QuickEditEntryPanel( {
	entry,
	actions,
	canChangeStatus,
}: QuickEditEntryPanelProps ) {
	const { usesSummaryFields } = useAdminContext();
	const title = useSelect(
		( select ) =>
			(
				select( editorStore ) as unknown as {
					getEditedPostAttribute: ( attribute: string ) => string;
				}
			 ).getEditedPostAttribute( 'title' ),
		[]
	);

	return (
		<PanelBody className="editor-post-summary">
			<Stack direction="column" gap="lg">
				<div className="editor-post-card-panel">
					<Stack
						direction="row"
						gap="sm"
						align="flex-start"
						className="editor-post-card-panel__header"
					>
						<Icon
							className="editor-post-card-panel__icon"
							icon={ page }
						/>
						<h2 className="editor-post-card-panel__title">
							<span className="editor-post-card-panel__title-name">
								{ title
									? decodeEntities( title )
									: __(
											'No title',
											'newspack-rolling-coverage'
										) }
							</span>
						</h2>
						{ entry && (
							<QuickEditEntryActions
								entry={ entry }
								actions={ actions }
							/>
						) }
					</Stack>
				</div>
				{ usesSummaryFields ? (
					<Stack direction="column" gap="md">
						<StatusField canChangeStatus={ canChangeStatus } />
						<DateField canChangeStatus={ canChangeStatus } />
						<AuthorField />
					</Stack>
				) : (
					<Stack direction="column" gap="xs">
						<StatusRow canChangeStatus={ canChangeStatus } />
						{ canChangeStatus ? (
							<SchedulePanel />
						) : (
							<PanelRow
								label={ __(
									'Publish',
									'newspack-rolling-coverage'
								) }
							>
								<div className="editor-post-status is-read-only">
									<ScheduleLabel />
								</div>
							</PanelRow>
						) }
						<AuthorPanel />
					</Stack>
				) }
			</Stack>
		</PanelBody>
	);
}

export { QuickEditEntryPanel };
