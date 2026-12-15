/**
 * WordPress dependencies
 */
import { createElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	archive,
	backup,
	drafts,
	postAuthor,
	published,
	trash,
} from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	createBreakout,
	restoreBreakout,
	deleteBreakoutPermanently,
} from '../utils/breakout-api';
import {
	bulkRestoreEntries,
	hasBreakout,
	hasTrashedBreakout,
	isEntryArchived,
	isEntryLocked,
	getEntryEditWarning,
	runEntryBulk,
	togglePinEntry,
	runArchiveBulk,
	runStatusBulk,
} from '../utils/entries-api';
import { notifySuccess, notifyError, pluralize } from '../utils/notices';
import { ConfirmModal } from '../components/confirm-modal';
import { getStatusLabel } from '../utils/status-labels';
import type { Entry, Action, AdminConfig, RequestConfirm } from '../types';

/**
 * Returns the confirmation message for editing an entry that is archived
 * or whose coverage is paused or archived, naming the coverage's status as
 * the site labels it.
 *
 * @param {Entry} entry The entry being edited.
 * @return {string} The confirmation message.
 */
function getEditWarningMessage( entry: Entry ): string {
	const warning = getEntryEditWarning( entry );

	switch ( warning ) {
		case 'entry-archived':
			return __(
				'This entry is archived, are you sure you want to edit it?',
				'newspack-rolling-coverage'
			);
		case 'coverage-archived':
		case 'coverage-paused':
			return sprintf(
				/* translators: %s: The liveblog's status, e.g. "Paused" or "Ended". */
				__(
					'This entry’s liveblog is set to “%s”. Edit it anyway?',
					'newspack-rolling-coverage'
				),
				getStatusLabel(
					warning === 'coverage-archived' ? 'archived' : 'paused'
				)
			);
		default:
			return __(
				'Are you sure you want to edit this entry?',
				'newspack-rolling-coverage'
			);
	}
}

/**
 * Whether the user may edit an entry from the list: Editors and above any
 * entry, lower roles those WordPress grants them a meta cap for (author:
 * own; contributor: own drafts). Row-level `can*` flags come from the
 * endpoint.
 *
 * @param {AdminConfig} config Admin config holding the user's capabilities.
 * @param {Entry}       entry  The entry's row.
 * @return {boolean} Whether the entry can be edited.
 */
function canEditEntryRow( config: AdminConfig, entry: Entry ): boolean {
	return config.capabilities.canEditEntries || Boolean( entry.canEdit );
}

/**
 * Returns DataViews action definitions for entry rows.
 *
 * Includes "Edit" (opens the classic editor in a new tab) and "Quick Edit"
 * (opens the block editor in a modal on the current page).
 *
 * @param {AdminConfig}              config            Admin config containing edit URLs.
 * @param {(entry: Entry) => void}   onQuickEdit       Handler for the Quick Edit action.
 * @param {RequestConfirm}           requestConfirm    Opens the view's confirmation dialog.
 * @param {() => void}               onActionPerformed Callback invoked after a successful create, or setting save, to refresh data.
 * @param {(items: Entry[]) => void} onEditDetails     Opens the Reassign drawer for the selected entries.
 *
 * @return {Action<Entry>[]} Array of DataViews actions for entries.
 */
function getEntryActions(
	config: AdminConfig,
	onQuickEdit: ( entry: Entry ) => void,
	requestConfirm: RequestConfirm,
	onActionPerformed: () => void,
	onEditDetails: ( items: Entry[] ) => void
): Action< Entry >[] {
	const canEditRow = ( entry: Entry ) => canEditEntryRow( config, entry );

	// Only Editors and above, or an author acting on their own entry, may
	// trash it. Contributors cannot publish, so this excludes them.
	const canTrashRow = ( entry: Entry ) =>
		config.capabilities.canEditEntries ||
		( Boolean( entry.isOwn ) && Boolean( entry.canPublish ) );

	return [
		{
			id: 'quick-edit',
			label: __( 'Quick Edit', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				canEditRow( entry ) && ! getEntryEditWarning( entry ),
			callback: ( items: Entry[] ) => {
				if ( items.length === 1 ) {
					onQuickEdit( items[ 0 ] );
				}
			},
		},
		{
			id: 'quick-edit-confirm',
			label: __( 'Quick Edit', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				canEditRow( entry ) && Boolean( getEntryEditWarning( entry ) ),
			modalSize: 'small',
			RenderModal: ( { items, closeModal } ) =>
				createElement( ConfirmModal, {
					message: getEditWarningMessage( items[ 0 ] ),
					confirmLabel: __( 'Edit', 'newspack-rolling-coverage' ),
					onConfirm: async () => onQuickEdit( items[ 0 ] ),
					onClose: closeModal ?? ( () => {} ),
				} ),
		},
		{
			id: 'edit',
			label: __( 'Edit', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				canEditRow( entry ) && ! getEntryEditWarning( entry ),
			callback: ( items: Entry[] ) => {
				if ( items.length === 1 ) {
					window.open(
						`${ config.adminUrls.editEntry }&post=${ items[ 0 ].id }`,
						'_blank',
						'noopener=yes'
					);
				}
			},
		},
		{
			id: 'edit-confirm',
			label: __( 'Edit', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				canEditRow( entry ) && Boolean( getEntryEditWarning( entry ) ),
			modalSize: 'small',
			RenderModal: ( { items, closeModal } ) =>
				createElement( ConfirmModal, {
					message: getEditWarningMessage( items[ 0 ] ),
					confirmLabel: __( 'Edit', 'newspack-rolling-coverage' ),
					onConfirm: async () => {
						window.open(
							`${ config.adminUrls.editEntry }&post=${ items[ 0 ].id }`,
							'_blank',
							'noopener=yes'
						);
					},
					onClose: closeModal ?? ( () => {} ),
				} ),
		},
		{
			id: 'publish-entry',
			label: __( 'Publish', 'newspack-rolling-coverage' ),
			icon: published,
			supportsBulk: true,
			// Scheduled entries are left to the editor: publishing one now
			// would also need its date moved to now.
			isEligible: ( entry: Entry ) =>
				[ 'draft', 'pending' ].includes( entry.status ) &&
				! isEntryLocked( entry ) &&
				canEditRow( entry ) &&
				Boolean( entry.canPublish ),
			// Confirmed first: readers can't unsee an entry published by
			// mistake, while a move to draft is undone by publishing again.
			callback: ( items: Entry[] ) =>
				requestConfirm( {
					title: pluralize(
						items.length,
						__(
							'Publish this entry?',
							'newspack-rolling-coverage'
						),
						sprintf(
							/* translators: %d: number of entries. */
							_n(
								'Publish %d entry?',
								'Publish %d entries?',
								items.length,
								'newspack-rolling-coverage'
							),
							items.length
						)
					),
					// The list doesn't show which entries will notify followers, and
					// entries from Slack opt in on their own, so say it can happen.
					description: config.pushNotifications.isConfigured
						? __(
								'Readers with the liveblog open see published entries the next time their page checks for new entries. Entries set to notify followers also send a push notification.',
								'newspack-rolling-coverage'
							)
						: __(
								'Readers with the liveblog open see published entries the next time their page checks for new entries.',
								'newspack-rolling-coverage'
							),
					confirmLabel: __( 'Publish', 'newspack-rolling-coverage' ),
					onConfirm: async () => {
						const { failed, succeeded } = await runStatusBulk(
							config,
							items,
							'publish'
						);

						if ( ! succeeded ) {
							const error =
								failed[ 0 ].error ||
								__(
									'Failed to publish entry.',
									'newspack-rolling-coverage'
								);
							// Some items went through, so a retry would resend those too.
							// Refresh the list and report the failure instead.
							if ( failed.length < items.length ) {
								notifyError( error );
								onActionPerformed?.();
								return;
							}
							return { error };
						}

						notifySuccess(
							pluralize(
								items.length,
								__(
									'Entry published.',
									'newspack-rolling-coverage'
								),
								__(
									'Entries published.',
									'newspack-rolling-coverage'
								)
							)
						);
						onActionPerformed?.();
					},
				} ),
		},
		{
			id: 'draft-entry',
			label: __( 'Move to Draft', 'newspack-rolling-coverage' ),
			icon: drafts,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				[ 'publish', 'pending', 'private' ].includes( entry.status ) &&
				! isEntryLocked( entry ) &&
				canEditRow( entry ),
			callback: async ( items: Entry[] ) => {
				const { failed, succeeded } = await runStatusBulk(
					config,
					items,
					'draft'
				);

				if ( ! succeeded ) {
					notifyError(
						failed[ 0 ].error ||
							__(
								'Failed to move entry to draft.',
								'newspack-rolling-coverage'
							)
					);
					// Some items went through, so the list is out of date.
					if ( failed.length < items.length ) {
						onActionPerformed?.();
					}
					return;
				}

				notifySuccess(
					pluralize(
						items.length,
						__(
							'Entry moved to draft.',
							'newspack-rolling-coverage'
						),
						__(
							'Entries moved to draft.',
							'newspack-rolling-coverage'
						)
					)
				);
				onActionPerformed?.();
			},
		},
		{
			id: 'create-breakout',
			label: __( 'Create Breakout Post', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				! isEntryLocked( entry ) &&
				! hasBreakout( entry ) &&
				! hasTrashedBreakout( entry ),
			callback: async ( items: Entry[] ) => {
				if ( items.length !== 1 ) {
					return;
				}

				const result = await createBreakout(
					config.restBaseUrls.breakout,
					items[ 0 ].id
				);
				if ( result.success ) {
					notifySuccess(
						__(
							'Breakout post created.',
							'newspack-rolling-coverage'
						)
					);
					onActionPerformed?.();
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to create breakout post.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'restore-breakout',
			label: __( 'Restore Breakout Post', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				! isEntryLocked( entry ) &&
				hasTrashedBreakout( entry ),
			callback: async ( items: Entry[] ) => {
				if ( items.length !== 1 ) {
					return;
				}

				const breakoutPostId =
					items[ 0 ].rolling_coverage_breakout_post_id;
				if ( ! breakoutPostId ) {
					return;
				}

				const result = await restoreBreakout(
					config.restBaseUrls.posts,
					breakoutPostId
				);
				if ( result.success ) {
					notifySuccess(
						__(
							'Breakout post restored.',
							'newspack-rolling-coverage'
						)
					);
					onActionPerformed?.();
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to restore breakout post.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'delete-breakout',
			label: __(
				'Permanently Delete Breakout Post',
				'newspack-rolling-coverage'
			),
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				! isEntryLocked( entry ) &&
				hasTrashedBreakout( entry ),
			callback: async ( items: Entry[] ) => {
				if ( items.length !== 1 ) {
					return;
				}

				const breakoutPostId =
					items[ 0 ].rolling_coverage_breakout_post_id;
				if ( ! breakoutPostId ) {
					return;
				}

				const result = await deleteBreakoutPermanently(
					config.restBaseUrls.posts,
					breakoutPostId
				);
				if ( result.success ) {
					notifySuccess(
						__(
							'Breakout post permanently deleted.',
							'newspack-rolling-coverage'
						)
					);
					onActionPerformed?.();
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to permanently delete breakout post.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'reassign',
			label: __( 'Reassign', 'newspack-rolling-coverage' ),
			icon: postAuthor,
			supportsBulk: true,
			// Co-Authors Plus sets an entry's authors, and Reassign would
			// replace them all with one.
			isEligible: ( entry: Entry ) =>
				! config.hasCoauthorsPlus &&
				canEditRow( entry ) &&
				entry.status !== 'trash' &&
				! isEntryLocked( entry ),
			callback: ( items: Entry[] ) => onEditDetails( items ),
		},
		{
			id: 'archive-entry',
			label: __( 'Archive', 'newspack-rolling-coverage' ),
			icon: archive,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				entry.status === 'publish' &&
				! isEntryArchived( entry ) &&
				entry.coverageStatus !== 'archived',
			callback: async ( items: Entry[] ) => {
				const { failed, succeeded } = await runArchiveBulk(
					config.restBaseUrls.restNamespace,
					items,
					true
				);

				if ( succeeded ) {
					notifySuccess(
						pluralize(
							items.length,
							__(
								'Entry archived.',
								'newspack-rolling-coverage'
							),
							__(
								'Entries archived.',
								'newspack-rolling-coverage'
							)
						)
					);
					onActionPerformed?.();
				} else {
					notifyError(
						failed[ 0 ].error ||
							__(
								'Failed to archive entry.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'unarchive-entry',
			label: __( 'Unarchive', 'newspack-rolling-coverage' ),
			icon: backup,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				isEntryArchived( entry ) &&
				entry.coverageStatus !== 'archived',
			callback: async ( items: Entry[] ) => {
				const { failed, succeeded } = await runArchiveBulk(
					config.restBaseUrls.restNamespace,
					items,
					false
				);

				if ( succeeded ) {
					notifySuccess(
						pluralize(
							items.length,
							__(
								'Entry unarchived.',
								'newspack-rolling-coverage'
							),
							__(
								'Entries unarchived.',
								'newspack-rolling-coverage'
							)
						)
					);
					onActionPerformed?.();
				} else {
					notifyError(
						failed[ 0 ].error ||
							__(
								'Failed to unarchive entry.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'pin',
			label: __( 'Pin', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				! entry.pinned &&
				! isEntryLocked( entry ),
			callback: async ( items: Entry[] ) => {
				if ( items.length !== 1 ) {
					return;
				}

				const result = await togglePinEntry(
					config.restBaseUrls.restNamespace,
					items[ 0 ].id
				);
				if ( result.success ) {
					notifySuccess(
						__( 'Entry pinned.', 'newspack-rolling-coverage' )
					);
					onActionPerformed?.();
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to pin entry.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'unpin',
			label: __( 'Unpin', 'newspack-rolling-coverage' ),
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries &&
				! entry.isSummary &&
				Boolean( entry.pinned ) &&
				! isEntryLocked( entry ),
			callback: async ( items: Entry[] ) => {
				if ( items.length !== 1 ) {
					return;
				}

				const result = await togglePinEntry(
					config.restBaseUrls.restNamespace,
					items[ 0 ].id
				);
				if ( result.success ) {
					notifySuccess(
						__( 'Entry unpinned.', 'newspack-rolling-coverage' )
					);
					onActionPerformed?.();
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to unpin entry.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'trash-entry',
			label: __( 'Trash', 'newspack-rolling-coverage' ),
			icon: trash,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				entry.status !== 'trash' &&
				! isEntryLocked( entry ) &&
				canTrashRow( entry ),
			callback: ( items: Entry[] ) =>
				requestConfirm( {
					title: pluralize(
						items.length,
						__( 'Trash this entry?', 'newspack-rolling-coverage' ),
						sprintf(
							/* translators: %d: number of entries. */
							_n(
								'Trash %d entry?',
								'Trash %d entries?',
								items.length,
								'newspack-rolling-coverage'
							),
							items.length
						)
					),
					confirmLabel: __( 'Trash', 'newspack-rolling-coverage' ),
					intent: 'irreversible',
					onConfirm: async () => {
						const { failed, succeeded } = await runEntryBulk(
							config,
							items,
							false
						);

						if ( ! succeeded ) {
							const error =
								failed[ 0 ].error ||
								__(
									'Failed to trash entry.',
									'newspack-rolling-coverage'
								);
							// Some items went through, so a retry would resend those too.
							// Refresh the list and report the failure instead.
							if ( failed.length < items.length ) {
								notifyError( error );
								onActionPerformed?.();
								return;
							}
							return { error };
						}

						notifySuccess(
							pluralize(
								items.length,
								__(
									'Entry trashed.',
									'newspack-rolling-coverage'
								),
								__(
									'Entries trashed.',
									'newspack-rolling-coverage'
								)
							)
						);
						onActionPerformed?.();
					},
				} ),
		},
		{
			id: 'restore-entry',
			label: __( 'Restore', 'newspack-rolling-coverage' ),
			icon: backup,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				canEditRow( entry ) && entry.status === 'trash',
			callback: async ( items: Entry[] ) => {
				const entryIds = items.map( ( entry ) => entry.id );
				const result = await bulkRestoreEntries(
					config.restBaseUrls.restNamespace,
					entryIds
				);

				if ( result.success && result.results ) {
					const failed = result.results.filter(
						( r ) => ! r.restored
					);

					if ( failed.length === 0 ) {
						const anyCreated = result.results.some(
							( r ) => r.coverageCreated
						);
						const isSingle = items.length === 1;

						if ( anyCreated && isSingle ) {
							notifySuccess(
								__(
									'Entry restored. A recovery liveblog was created.',
									'newspack-rolling-coverage'
								)
							);
						} else if ( anyCreated ) {
							notifySuccess(
								__(
									'Entries restored. Recovery liveblogs were created where needed.',
									'newspack-rolling-coverage'
								)
							);
						} else if ( isSingle ) {
							notifySuccess(
								__(
									'Entry restored.',
									'newspack-rolling-coverage'
								)
							);
						} else {
							notifySuccess(
								__(
									'Entries restored.',
									'newspack-rolling-coverage'
								)
							);
						}
						onActionPerformed?.();
					} else {
						notifyError(
							failed[ 0 ].error ||
								__(
									'Failed to restore some entries.',
									'newspack-rolling-coverage'
								)
						);
					}
				} else {
					notifyError(
						result.error ||
							__(
								'Failed to restore entries.',
								'newspack-rolling-coverage'
							)
					);
				}
			},
		},
		{
			id: 'delete-entry',
			label: __( 'Delete Permanently', 'newspack-rolling-coverage' ),
			icon: trash,
			supportsBulk: true,
			isEligible: ( entry: Entry ) =>
				config.capabilities.canEditEntries && entry.status === 'trash',
			callback: ( items: Entry[] ) =>
				requestConfirm( {
					title: pluralize(
						items.length,
						__(
							'Permanently delete this entry?',
							'newspack-rolling-coverage'
						),
						sprintf(
							/* translators: %d: number of entries. */
							_n(
								'Permanently delete %d entry?',
								'Permanently delete %d entries?',
								items.length,
								'newspack-rolling-coverage'
							),
							items.length
						)
					),
					description: __(
						'This cannot be undone.',
						'newspack-rolling-coverage'
					),
					confirmLabel: __(
						'Delete Permanently',
						'newspack-rolling-coverage'
					),
					intent: 'irreversible',
					onConfirm: async () => {
						const { failed, succeeded } = await runEntryBulk(
							config,
							items,
							true
						);

						if ( ! succeeded ) {
							const error =
								failed[ 0 ].error ||
								__(
									'Failed to delete entry.',
									'newspack-rolling-coverage'
								);
							// Some items went through, so a retry would resend those too.
							// Refresh the list and report the failure instead.
							if ( failed.length < items.length ) {
								notifyError( error );
								onActionPerformed?.();
								return;
							}
							return { error };
						}

						notifySuccess(
							pluralize(
								items.length,
								__(
									'Entry permanently deleted.',
									'newspack-rolling-coverage'
								),
								__(
									'Entries permanently deleted.',
									'newspack-rolling-coverage'
								)
							)
						);
						onActionPerformed?.();
					},
				} ),
		},
	];
}

export { getEntryActions, canEditEntryRow, getEditWarningMessage };
