/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	InspectorControls,
	RichText,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Disabled,
	Notice,
	PanelBody,
	Placeholder,
	RangeControl,
	SelectControl,
	TextControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _x, isRTL, sprintf } from '@wordpress/i18n';
import { Icon, pause } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import CoverageChoice from '../shared/coverage-choice';
import CoveragePicker from '../shared/coverage-picker';
import LoadingState from '../rolling-coverage/components/loading-state';
import { useBlockCoverage } from '../shared/block-coverage';
import { blockGapCss } from '../rolling-coverage/spacing';
import { marquee as marqueeIcon } from './icon';
import { createMarquee, type Marquee } from './marquee';
import { isMarqueeReply, marqueeUrl } from './request';
import { sampleItems } from './samples';
import type {
	CoverageMarqueeAttributes,
	CoverageMarqueeConfig,
	Direction,
	EntryText,
	Separator,
} from './types';

const COVERAGE_ID_CONTEXT = 'newspack-rolling-coverage/coverageId';
const VIEW_CONTEXT = { context: 'view' };
const PREFIX = 'newspack-rolling-coverage-marquee';
const REQUEST_DELAY_MS = 300;

// How long a selected marquee rolls to show a new speed or direction.
const MOTION_PREVIEW_MS = 5000;

const config: CoverageMarqueeConfig = window.newspackCoverageMarqueeBlock ?? {
	allUpdatesText: __( 'See all entries', 'newspack-rolling-coverage' ),
	restUrl: '',
	sourceEntryField: 'rolling_coverage_source_entry',
	statusMetaKey: 'rolling_coverage_status',
	taxonomySlug: 'rolling_coverage',
};

/**
 * The entries of a coverage as the site renders them, asked again shortly
 * after a setting they depend on changes. The last ones stay meanwhile.
 *
 * @param {number}  coverageId               Coverage ID, or 0 for none.
 * @param {Object}  attributes               The block's settings.
 * @param {number}  attributes.latestCount   How many entries to show.
 * @param {string}  attributes.entryText     What to show of each entry.
 * @param {number}  attributes.excerptLength How many words an excerpt keeps.
 * @param {boolean} attributes.showTime      Whether each starts with its time.
 * @return {string|null} List items, or null until the first reply.
 */
function useItems(
	coverageId: number,
	{
		latestCount,
		entryText,
		excerptLength,
		showTime,
	}: CoverageMarqueeAttributes
): string | null {
	const [ items, setItems ] = useState< {
		coverageId: number;
		html: string;
	} | null >( null );
	const latestUrl = useRef( '' );
	const url =
		coverageId && config.restUrl
			? marqueeUrl( config.restUrl, coverageId, {
					latest: latestCount,
					text: entryText,
					words: excerptLength,
					time: showTime ? 1 : 0,
				} )
			: '';

	const load = useCallback( async ( from: string, id: number ) => {
		try {
			const reply: unknown = await apiFetch( { url: from } );

			if ( latestUrl.current === from && isMarqueeReply( reply ) ) {
				setItems( { coverageId: id, html: reply.html } );
			}
		} catch {
			if ( latestUrl.current === from ) {
				setItems( { coverageId: id, html: '' } );
			}
		}
	}, [] );
	const loadSoon = useDebounce( load, REQUEST_DELAY_MS );

	useEffect( () => {
		latestUrl.current = url;

		if ( url ) {
			loadSoon( url, coverageId );
		}
	}, [ url, coverageId, loadSoon ] );

	return items?.coverageId === coverageId ? items.html : null;
}

/**
 * Editor for the Coverage Marquee block: the strip as the site shows it, or
 * rolling sample entries where the coverage isn't known. It stands still
 * while the block is selected, except for a moment after its speed or
 * direction changes, and always for authors who ask for less motion.
 *
 * @param {Object}   props               Block props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Attribute setter.
 * @param {Object}   props.context       Block context.
 * @param {boolean}  props.isSelected    Whether the block is selected.
 */
export default function Edit( {
	attributes,
	setAttributes,
	context,
	isSelected,
}: {
	attributes: CoverageMarqueeAttributes;
	setAttributes: ( attrs: Partial< CoverageMarqueeAttributes > ) => void;
	context?: Record< string, unknown >;
	isSelected: boolean;
} ) {
	const {
		coverageId,
		latestCount,
		entryText,
		excerptLength,
		showTime,
		separator,
		allUpdatesLink,
		allUpdatesLinkText,
		speed,
		direction,
		style,
	} = attributes;
	const [ customCoverageChosen, setCustomCoverageChosen ] = useState( false );
	const [ root, setRoot ] = useState< HTMLElement | null >( null );
	const marquee = useRef< Marquee | null >( null );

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

	const coverage = useSelect(
		( select ) =>
			followed
				? ( (
						select( coreStore ) as unknown as {
							getEntityRecord: (
								kind: string,
								name: string,
								id: number,
								query: Record< string, string >
							) => unknown;
						}
					 ).getEntityRecord(
						'taxonomy',
						config.taxonomySlug,
						followed,
						VIEW_CONTEXT
					) as
						| {
								meta?: Record< string, string >;
								pageUrl?: string;
						  }
						| undefined )
				: undefined,
		[ followed ]
	);

	const isPreviewMode = useSelect( ( select ) => {
		const settings = (
			select( blockEditorStore ) as unknown as {
				getSettings: () => {
					isPreviewMode?: boolean;
					__unstableIsPreviewMode?: boolean;
				};
			}
		 ).getSettings();

		return !! (
			settings.isPreviewMode ?? settings.__unstableIsPreviewMode
		);
	}, [] );
	const needsLiveblog =
		! followed &&
		! isInFeed &&
		! isPreviewMode &&
		( ! isTemplate || customCoverageChosen );

	const fetched = useItems( followed, attributes );
	const items = useMemo(
		() =>
			followed
				? fetched
				: sampleItems( {
						entryText,
						excerptLength,
						latestCount,
						showTime,
					} ),
		[ followed, fetched, entryText, excerptLength, latestCount, showTime ]
	);
	const hasEnded = coverage?.meta?.[ config.statusMetaKey ] === 'archived';
	const isEmpty = items === '';

	const [ isPreviewingMotion, setIsPreviewingMotion ] = useState( false );
	const motion = useRef( `${ speed }:${ direction }` );

	useEffect( () => {
		const next = `${ speed }:${ direction }`;

		if ( motion.current === next ) {
			return;
		}

		motion.current = next;
		setIsPreviewingMotion( true );
		const timer = setTimeout(
			() => setIsPreviewingMotion( false ),
			MOTION_PREVIEW_MS
		);

		return () => clearTimeout( timer );
	}, [ speed, direction ] );

	const isHeld = isPreviewMode || ( isSelected && ! isPreviewingMotion );
	const isHeldRef = useRef( isHeld );

	useEffect( () => {
		isHeldRef.current = isHeld;
		marquee.current?.hold( isHeld );
	}, [ isHeld ] );

	useEffect( () => {
		if ( ! root || ! items ) {
			return;
		}

		marquee.current = createMarquee( root, {
			speed,
			direction,
			isHeld: isHeldRef.current,
		} );

		return () => {
			marquee.current?.destroy();
			marquee.current = null;
		};
	}, [ root, items, speed, direction, separator, needsLiveblog ] );

	const blockGap = style?.spacing?.blockGap;
	const gap = blockGapCss(
		typeof blockGap === 'object'
			? ( blockGap.left ?? blockGap.top )
			: blockGap
	);
	const blockProps = useBlockProps( {
		ref: setRoot,
		className: `has-${ separator }-separator`,
		style: ( gap
			? { [ `--${ PREFIX }-gap` ]: gap === '0' ? '0px' : gap }
			: {} ) as React.CSSProperties,
	} );

	const showsLink = allUpdatesLink !== false;
	const isLinkMissing =
		showsLink && !! followed && !! coverage && ! coverage.pageUrl;
	const notices: string[] = [];

	if ( hasEnded ) {
		notices.push(
			__(
				"This liveblog has ended, so the marquee won't show on the site.",
				'newspack-rolling-coverage'
			)
		);
	} else if ( isEmpty ) {
		notices.push(
			__(
				"This liveblog has no entries to show, so the marquee won't show on the site.",
				'newspack-rolling-coverage'
			)
		);
	}

	let goneNotice = '';

	if ( isChosenGone ) {
		goneNotice =
			followed || isTemplate
				? __(
						'This liveblog no longer exists, so the page’s liveblog is used.',
						'newspack-rolling-coverage'
					)
				: __(
						'This liveblog no longer exists, so this marquee won’t appear on the site.',
						'newspack-rolling-coverage'
					);
	}

	/**
	 * What the canvas shows: a liveblog to pick, a wait for its entries, or
	 * the strip.
	 */
	function renderCanvas() {
		if ( needsLiveblog ) {
			return (
				<Placeholder
					icon={ marqueeIcon }
					label={ __(
						'Coverage Marquee',
						'newspack-rolling-coverage'
					) }
					instructions={ __(
						'Select a liveblog to display its entries.',
						'newspack-rolling-coverage'
					) }
					isColumnLayout
				>
					<CoveragePicker
						value={ 0 }
						onChange={ ( value ) =>
							setAttributes( { coverageId: value } )
						}
						taxonomySlug={ config.taxonomySlug }
						statusMetaKey={ config.statusMetaKey }
					/>
				</Placeholder>
			);
		}

		if ( items === null ) {
			return (
				<LoadingState
					label={ __(
						'Fetching entries…',
						'newspack-rolling-coverage'
					) }
				/>
			);
		}

		if ( ! items ) {
			return (
				<span>
					{ __( 'No entries yet.', 'newspack-rolling-coverage' ) }
				</span>
			);
		}

		return (
			<>
				<Disabled className={ `${ PREFIX }__strip` }>
					<div className={ `${ PREFIX }__viewport` }>
						<div className={ `${ PREFIX }__track` }>
							<ul
								className={ `${ PREFIX }__list` }
								dangerouslySetInnerHTML={ { __html: items } }
							/>
						</div>
					</div>
					<span className={ `${ PREFIX }__pause` }>
						<Icon icon={ pause } />
					</span>
				</Disabled>
				{ showsLink && (
					<a
						className={ `${ PREFIX }__all-updates` }
						href="#all-updates"
						onClick={ ( event ) => event.preventDefault() }
					>
						<RichText
							identifier="allUpdatesLinkText"
							tagName="span"
							aria-label={ __(
								'Link text',
								'newspack-rolling-coverage'
							) }
							placeholder={ config.allUpdatesText }
							allowedFormats={ [] }
							withoutInteractiveFormatting
							disableLineBreaks
							value={
								isSelected || allUpdatesLinkText
									? allUpdatesLinkText
									: config.allUpdatesText
							}
							onChange={ ( value: string ) =>
								setAttributes( { allUpdatesLinkText: value } )
							}
						/>
					</a>
				) }
			</>
		);
	}

	return (
		<>
			<InspectorControls>
				{ notices.map( ( notice ) => (
					<PanelBody key={ notice }>
						<Notice
							status="warning"
							isDismissible={ false }
							spokenMessage={ notice }
						>
							{ notice }
						</Notice>
					</PanelBody>
				) ) }
				{ ! isInFeed && (
					<PanelBody
						title={ __( 'Liveblog', 'newspack-rolling-coverage' ) }
					>
						<CoverageChoice
							value={ coverageId }
							onChange={ ( value ) =>
								setAttributes( { coverageId: value } )
							}
							customChosen={ customCoverageChosen }
							onCustomChosenChange={ setCustomCoverageChosen }
							automaticHelp={ __(
								'Shows the liveblog on this page, or a breakout post’s liveblog.',
								'newspack-rolling-coverage'
							) }
							customHelp={ __(
								'Always shows this liveblog.',
								'newspack-rolling-coverage'
							) }
							taxonomySlug={ config.taxonomySlug }
							statusMetaKey={ config.statusMetaKey }
						/>
						{ goneNotice && (
							<Notice
								status="warning"
								isDismissible={ false }
								spokenMessage={ goneNotice }
							>
								{ goneNotice }
							</Notice>
						) }
					</PanelBody>
				) }
				<PanelBody
					title={ __( 'Settings', 'newspack-rolling-coverage' ) }
				>
					<RangeControl
						__next40pxDefaultSize
						label={ __(
							'Number of entries',
							'newspack-rolling-coverage'
						) }
						value={ latestCount }
						min={ 1 }
						max={ 20 }
						onChange={ ( value ) =>
							setAttributes( { latestCount: value ?? 5 } )
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'Text', 'newspack-rolling-coverage' ) }
						help={
							entryText === 'title'
								? __(
										'An entry without a title shows the start of its text.',
										'newspack-rolling-coverage'
									)
								: undefined
						}
						value={ entryText }
						options={ [
							{
								value: 'title',
								label: __(
									'Title only',
									'newspack-rolling-coverage'
								),
							},
							{
								value: 'excerpt',
								label: __(
									'Excerpt',
									'newspack-rolling-coverage'
								),
							},
							{
								value: 'title-excerpt',
								label: __(
									'Title and excerpt',
									'newspack-rolling-coverage'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { entryText: value as EntryText } )
						}
					/>
					{ entryText !== 'title' && (
						<RangeControl
							__next40pxDefaultSize
							label={ __(
								'Excerpt length',
								'newspack-rolling-coverage'
							) }
							help={ __(
								'In words.',
								'newspack-rolling-coverage'
							) }
							value={ excerptLength }
							min={ 5 }
							max={ 40 }
							onChange={ ( value ) =>
								setAttributes( { excerptLength: value ?? 15 } )
							}
						/>
					) }
					<ToggleGroupControl
						__next40pxDefaultSize
						isBlock
						label={ __( 'Time', 'newspack-rolling-coverage' ) }
						value={ showTime ? 'show' : 'hide' }
						onChange={ ( value ) =>
							setAttributes( { showTime: value === 'show' } )
						}
					>
						<ToggleGroupControlOption
							value="show"
							label={ _x(
								'Show',
								'entry time',
								'newspack-rolling-coverage'
							) }
							aria-label={
								/* translators: Screen reader name for the “Show” option. Keep the word used to translate “Show”. */
								__( 'Show time', 'newspack-rolling-coverage' )
							}
						/>
						<ToggleGroupControlOption
							value="hide"
							label={ _x(
								'Hide',
								'entry time',
								'newspack-rolling-coverage'
							) }
							aria-label={
								/* translators: Screen reader name for the “Hide” option. Keep the word used to translate “Hide”. */
								__( 'Hide time', 'newspack-rolling-coverage' )
							}
						/>
					</ToggleGroupControl>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'Separator', 'newspack-rolling-coverage' ) }
						value={ separator }
						options={ [
							{
								value: 'none',
								label: _x(
									'None',
									'separator between entries',
									'newspack-rolling-coverage'
								),
							},
							{
								value: 'dot',
								label: _x(
									'Dot',
									'separator between entries',
									'newspack-rolling-coverage'
								),
							},
							{
								value: 'slash',
								label: _x(
									'Slash',
									'separator between entries',
									'newspack-rolling-coverage'
								),
							},
							{
								value: 'line',
								label: _x(
									'Line',
									'separator between entries',
									'newspack-rolling-coverage'
								),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { separator: value as Separator } )
						}
					/>
					<ToggleGroupControl
						__next40pxDefaultSize
						isBlock
						label={ __(
							'Link to all updates',
							'newspack-rolling-coverage'
						) }
						help={ __(
							'Links to the liveblog page. Hidden on that page.',
							'newspack-rolling-coverage'
						) }
						value={ showsLink ? 'show' : 'hide' }
						onChange={ ( value ) =>
							setAttributes( {
								allUpdatesLink: value === 'show',
							} )
						}
					>
						<ToggleGroupControlOption
							value="show"
							label={ _x(
								'Show',
								'link to all updates',
								'newspack-rolling-coverage'
							) }
							aria-label={
								/* translators: Screen reader name for the “Show” option. Keep the word used to translate “Show”. */
								__(
									'Show link to all updates',
									'newspack-rolling-coverage'
								)
							}
						/>
						<ToggleGroupControlOption
							value="hide"
							label={ _x(
								'Hide',
								'link to all updates',
								'newspack-rolling-coverage'
							) }
							aria-label={
								/* translators: Screen reader name for the “Hide” option. Keep the word used to translate “Hide”. */
								__(
									'Hide link to all updates',
									'newspack-rolling-coverage'
								)
							}
						/>
					</ToggleGroupControl>
					{ isLinkMissing && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'No main page yet, so this link won’t show. Publish a block set to Show All, or configure the liveblog and set a main page.',
								'newspack-rolling-coverage'
							) }
						</Notice>
					) }
					{ showsLink && (
						<TextControl
							__next40pxDefaultSize
							label={ __(
								'Link text',
								'newspack-rolling-coverage'
							) }
							help={ sprintf(
								/* translators: %s: the link's default text, e.g. "See all entries". */
								__(
									'Leave empty to use “%s”.',
									'newspack-rolling-coverage'
								),
								config.allUpdatesText
							) }
							placeholder={ config.allUpdatesText }
							value={ allUpdatesLinkText }
							onChange={ ( value: string ) =>
								setAttributes( { allUpdatesLinkText: value } )
							}
						/>
					) }
				</PanelBody>
				<PanelBody
					title={ __( 'Motion', 'newspack-rolling-coverage' ) }
				>
					<RangeControl
						__next40pxDefaultSize
						label={ __( 'Speed', 'newspack-rolling-coverage' ) }
						value={ speed }
						min={ 1 }
						max={ 10 }
						onChange={ ( value ) =>
							setAttributes( { speed: value ?? 4 } )
						}
					/>
					<ToggleGroupControl
						__next40pxDefaultSize
						isBlock
						label={ __( 'Direction', 'newspack-rolling-coverage' ) }
						value={ direction }
						onChange={ ( value ) =>
							setAttributes( { direction: value as Direction } )
						}
					>
						{ ( isRTL()
							? [ 'reverse', 'forward' ]
							: [ 'forward', 'reverse' ]
						).map( ( value, index ) => (
							<ToggleGroupControlOption
								key={ value }
								value={ value }
								label={
									index === 0
										? _x(
												'Left',
												'marquee direction',
												'newspack-rolling-coverage'
											)
										: _x(
												'Right',
												'marquee direction',
												'newspack-rolling-coverage'
											)
								}
							/>
						) ) }
					</ToggleGroupControl>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>{ renderCanvas() }</div>
		</>
	);
}
