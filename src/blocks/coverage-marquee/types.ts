export type EntryText = 'title' | 'excerpt' | 'title-excerpt';
export type Separator = 'none' | 'dot' | 'slash' | 'line';
export type Direction = 'forward' | 'reverse';

/**
 * Attributes saved on the Coverage Marquee block.
 */
export type CoverageMarqueeAttributes = {
	coverageId: number;
	latestCount: number;
	entryText: EntryText;
	excerptLength: number;
	showTime: boolean;
	separator: Separator;
	allUpdatesLink: boolean;
	allUpdatesLinkText: string;
	speed: number;
	direction: Direction;
	showPauseButton: boolean;
	style?: {
		spacing?: {
			blockGap?: string | { top?: string; left?: string };
		};
	};
};

/**
 * The marquee route's reply.
 */
export interface MarqueeReply {
	html: string;
	version: string;
	rendered: number;
	marker: string;
	status: string;
	minPollInterval: number;
}

/**
 * What the editor script gets from the server
 * (Coverage_Marquee_Block::localize_editor_config()).
 */
export interface CoverageMarqueeConfig {
	allUpdatesText: string;
	restUrl: string;
	sourceEntryField: string;
	statusMetaKey: string;
	taxonomySlug: string;
}

declare global {
	interface Window {
		newspackCoverageMarquee?: { restUrl: string };
		newspackCoverageMarqueeBlock?: CoverageMarqueeConfig;
	}
}
