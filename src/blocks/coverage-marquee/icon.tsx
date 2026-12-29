/**
 * WordPress dependencies
 */
import { Path, SVG } from '@wordpress/primitives';

/**
 * A strip with a line of text moving through it, drawn on the grid the
 * `@wordpress/icons` and `newspack-icons` sets share.
 */
const marquee = (
	<SVG
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		style={ { fill: 'none' } }
		stroke="currentColor"
		strokeWidth="1.5"
	>
		<Path d="M4 7.25H20M4 16.75H20M7.5 9.5L5 12L7.5 14.5M10 12H14M16 12H20" />
	</SVG>
);

export { marquee };
