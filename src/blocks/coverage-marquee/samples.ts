/**
 * WordPress dependencies
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { escapeHTML } from '@wordpress/escape-html';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { CoverageMarqueeAttributes } from './types';

const PREFIX = 'newspack-rolling-coverage-marquee';

interface Sample {
	minutesAgo: number;
	title: string;
	text: string;
}

/**
 * The entries the preview rolls while the liveblog isn't known, as in a
 * header set to Automatic. The third has no title, as many short updates.
 *
 * @return {Sample[]} The samples, newest first.
 */
function getSamples(): Sample[] {
	return [
		{
			minutesAgo: 2,
			title: __(
				'Full time: Riverbend 2, Fresno Verde 1',
				'newspack-rolling-coverage'
			),
			text: __(
				'Two goals from Bree Kowalski and a stoppage-time save from Petra Halvorsen settle the rematch.',
				'newspack-rolling-coverage'
			),
		},
		{
			minutesAgo: 9,
			title: __(
				'Halvorsen saves a late penalty',
				'newspack-rolling-coverage'
			),
			text: __(
				'She goes the right way and pushes it around the post with two minutes left.',
				'newspack-rolling-coverage'
			),
		},
		{
			minutesAgo: 16,
			title: '',
			text: __(
				'Both benches are on their feet as the board goes up for five added minutes.',
				'newspack-rolling-coverage'
			),
		},
		{
			minutesAgo: 31,
			title: __(
				'Kowalski puts Riverbend back in front',
				'newspack-rolling-coverage'
			),
			text: __(
				'A corner, a flick at the near post, and a finish from six yards.',
				'newspack-rolling-coverage'
			),
		},
		{
			minutesAgo: 48,
			title: __( 'Second half under way', 'newspack-rolling-coverage' ),
			text: __(
				'No changes for either side at the break.',
				'newspack-rolling-coverage'
			),
		},
	];
}

/**
 * A text's first words, ending in an ellipsis when cut.
 *
 * @param {string} text  The text.
 * @param {number} words Number of words to keep.
 * @return {string} The words.
 */
export function firstWords( text: string, words: number ): string {
	const all = text.trim().split( /\s+/ );

	return all.length > words
		? `${ all.slice( 0, words ).join( ' ' ) }…`
		: all.join( ' ' );
}

/**
 * The sample entries as the server renders real ones
 * (Coverage_Marquee_Block::render_item()), linked nowhere.
 *
 * @param {Object}  attributes               The block's settings.
 * @param {string}  attributes.entryText     What to show of each entry.
 * @param {number}  attributes.excerptLength How many words an excerpt keeps.
 * @param {number}  attributes.latestCount   How many entries to show.
 * @param {boolean} attributes.showTime      Whether each starts with its time.
 * @return {string} List items.
 */
export function sampleItems( {
	entryText,
	excerptLength,
	latestCount,
	showTime,
}: Pick<
	CoverageMarqueeAttributes,
	'entryText' | 'excerptLength' | 'latestCount' | 'showTime'
> ): string {
	const now = Date.now();

	return getSamples()
		.slice( 0, latestCount )
		.map( ( { minutesAgo, title, text } ) => {
			const excerpt =
				entryText !== 'title' || ! title
					? firstWords( text, excerptLength )
					: '';
			const heading = entryText === 'excerpt' ? '' : title;
			const time = showTime
				? dateI18n(
						getSettings().formats.time,
						new Date( now - minutesAgo * 60000 ),
						undefined
					)
				: '';
			const parts = [
				time && `<time class="${ PREFIX }__time">${ time }</time>`,
				heading &&
					`<span class="${ PREFIX }__title">${ escapeHTML( heading ) }</span>`,
				excerpt &&
					`<span class="${ PREFIX }__excerpt">${ escapeHTML( excerpt ) }</span>`,
			].filter( Boolean );

			return `<li class="${ PREFIX }__item"><a class="${ PREFIX }__link" href="#">${ parts.join( ' ' ) }</a></li>`;
		} )
		.join( '' );
}
