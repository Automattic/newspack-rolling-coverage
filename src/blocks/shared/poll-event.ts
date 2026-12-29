/**
 * Internal dependencies
 */
import type { Score } from './score';

/**
 * Fired on `document` by the Rolling Coverage block after each poll, with
 * what the Coverage Status, Scoreboard and Coverage Marquee blocks need to
 * follow it. The marker changes with every change to the coverage's entries.
 */
const POLL_EVENT = 'newspack-rolling-coverage:poll';

interface PollEventDetail {
	coverageId: number;
	status: string;
	newestEntry: string | null;
	score?: Score | null;
	marker?: string | null;
}

export { POLL_EVENT };
export type { PollEventDetail };
