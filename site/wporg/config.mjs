const OUTER_ARCS =
	'M18.364 5.636A9 9 0 0 1 18.364 18.364L17.3033 17.3033A7.5 7.5 0 0 0 17.3033 6.6967ZM5.636 18.364A9 9 0 0 1 5.636 5.636L6.6967 6.6967A7.5 7.5 0 0 0 6.6967 17.3033Z';
const INNER_ARCS =
	'M15.7123 8.2877A5.25 5.25 0 0 1 15.7123 15.7123L14.6517 14.6517A3.75 3.75 0 0 0 14.6517 9.3483ZM8.2877 15.7123A5.25 5.25 0 0 1 8.2877 8.2877L9.3483 9.3483A3.75 3.75 0 0 0 9.3483 14.6517Z';
const DOT = 'M12 10.5A1.5 1.5 0 1 1 12 13.5A1.5 1.5 0 1 1 12 10.5Z';

/**
 * Rolling Coverage listing config. The mark is the live streaming icon from
 * site/src/components/live-icon.tsx. `crop` holds the selectors that frame the
 * screenshot, the ones the capture records with --boxes.
 */
export default {
	name: 'Rolling Coverage',
	markPath: OUTER_ARCS + INNER_ARCS + DOT,
	headline: { before: 'Cover it live, whatever the ', accent: 'story', after: '' },
	headlineSize: 34,
	description: 'Live updates for developing stories, posted from WordPress or Slack.',
	leftWidth: 310,
	colors: { ground: '#003da5', ink: '#fff', muted: '#dfe7f4', accent: '#9fb6dd', mark: '#fff' },
	frame: { x: 364, y: 28 },
	crop: {
		left: '.newspack-rolling-coverage-entries',
		right: '.newspack-rolling-coverage-entries',
		anchor: 'h1',
		anchorY: 29,
		padding: 28,
		drawWidth: 376,
		frameHeight: 222,
	},
};
