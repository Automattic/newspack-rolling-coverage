/**
 * WordPress dependencies
 */
import { InspectorControls } from '@wordpress/block-editor';
import { Notice, PanelBody } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useBlockCoverage } from '../shared/block-coverage';
import ButtonBlockEdit from '../shared/button-block-edit';
import CoverageChoice from '../shared/coverage-choice';
import type { CoverageFollowAttributes, CoverageFollowConfig } from './types';

const COVERAGE_ID_CONTEXT = 'newspack-rolling-coverage/coverageId';
const VIEW_CONTEXT = { context: 'view' };

const config: CoverageFollowConfig = window.newspackCoverageFollowBlock ?? {
	onesignalConfigured: true,
	sourceEntryField: 'rolling_coverage_source_entry',
	statusMetaKey: 'rolling_coverage_status',
	taxonomySlug: 'rolling_coverage',
};

/**
 * Editor for the Follow Coverage block: the button, with a
 * choice of coverage when the block isn't inside a Rolling Coverage block.
 *
 * @param {Object}   props                   Block props.
 * @param {Object}   props.attributes        Block attributes.
 * @param {Function} props.setAttributes     Attribute setter.
 * @param {Function} props.insertBlocksAfter Inserts blocks after this one.
 * @param {Object}   props.context           Block context.
 */
export default function Edit( {
	attributes,
	setAttributes,
	insertBlocksAfter,
	context,
}: {
	attributes: CoverageFollowAttributes;
	setAttributes: ( attrs: Partial< CoverageFollowAttributes > ) => void;
	insertBlocksAfter?: ( blocks: unknown[] ) => void;
	context?: Record< string, unknown >;
} ) {
	const { coverageId } = attributes;
	const [ customChosen, setCustomChosen ] = useState( false );

	const {
		coverageId: followed,
		isInFeed,
		isTemplate,
		isChosenGone,
	} = useBlockCoverage( {
		feedCoverageId: context?.[ COVERAGE_ID_CONTEXT ],
		postId: context?.postId,
		postType: context?.postType,
		chosenId: coverageId,
		taxonomySlug: config.taxonomySlug,
		statusMetaKey: config.statusMetaKey,
		sourceEntryField: config.sourceEntryField,
	} );

	const status = useSelect(
		( select ) => {
			if ( ! followed ) {
				return '';
			}

			const core = select( coreStore ) as unknown as {
				getEntityRecord: (
					kind: string,
					name: string,
					id: number,
					query: Record< string, string >
				) => { meta?: Record< string, string > } | null | undefined;
			};

			return (
				core.getEntityRecord(
					'taxonomy',
					config.taxonomySlug,
					followed,
					VIEW_CONTEXT
				)?.meta?.[ config.statusMetaKey ] ?? ''
			);
		},
		[ followed ]
	);

	const showsSettings = ! config.onesignalConfigured || status === 'archived';

	return (
		<>
			{ ( ! isInFeed || showsSettings ) && (
				<InspectorControls>
					{ ! isInFeed && (
						<PanelBody
							title={ __(
								'Liveblog',
								'newspack-rolling-coverage'
							) }
						>
							<CoverageChoice
								value={ coverageId }
								onChange={ ( value ) =>
									setAttributes( { coverageId: value } )
								}
								customChosen={ customChosen }
								onCustomChosenChange={ setCustomChosen }
								automaticHelp={ __(
									'Follows the liveblog on this page, or a breakout post’s liveblog.',
									'newspack-rolling-coverage'
								) }
								customHelp={ __(
									'Always follows this liveblog.',
									'newspack-rolling-coverage'
								) }
								taxonomySlug={ config.taxonomySlug }
								statusMetaKey={ config.statusMetaKey }
							/>
							{ isChosenGone && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ followed || isTemplate
										? __(
												'This liveblog no longer exists, so the page’s liveblog is used.',
												'newspack-rolling-coverage'
											)
										: __(
												"This liveblog no longer exists, so this button won't appear on the site.",
												'newspack-rolling-coverage'
											) }
								</Notice>
							) }
						</PanelBody>
					) }
					{ showsSettings && (
						<PanelBody
							title={ __(
								'Settings',
								'newspack-rolling-coverage'
							) }
						>
							{ ! config.onesignalConfigured && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ __(
										"Push notifications aren't set up, so this button won't appear on the site.",
										'newspack-rolling-coverage'
									) }
								</Notice>
							) }
							{ status === 'archived' && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ __(
										"This liveblog has ended, so this button won't appear on the site.",
										'newspack-rolling-coverage'
									) }
								</Notice>
							) }
						</PanelBody>
					) }
				</InspectorControls>
			) }
			<ButtonBlockEdit
				attributes={ attributes }
				setAttributes={ setAttributes }
				insertBlocksAfter={ insertBlocksAfter }
				label={ __( 'Get alerts', 'newspack-rolling-coverage' ) }
				className="wp-block-newspack-rolling-coverage-coverage-follow"
			/>
		</>
	);
}
