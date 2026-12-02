/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { handleApiError } from './api-error';
import type {
	ApiResult,
	ChannelMapping,
	PublishMode,
	SlackChannelsResult,
	SlackConnectResult,
	SlackMonitorLogEntry,
	SlackMonitorLogsResult,
	SlackSettingsInfo,
	SlackVerifyResult,
} from '../types';

/**
 * Connects a coverage term to a Slack channel.
 *
 * @param {string}      namespace   REST namespace string from config.restBase.slack.
 * @param {number}      termId      The coverage term ID.
 * @param {string}      channel     Channel name or ID (e.g. '#general' or 'C12345678').
 * @param {PublishMode} publishMode What the channel does with its messages.
 * @return {Promise<SlackConnectResult>} Result indicating success or failure.
 */
async function connectSlackChannel(
	namespace: string,
	termId: number,
	channel: string,
	publishMode: PublishMode
): Promise< SlackConnectResult > {
	try {
		const raw = ( await apiFetch( {
			path: `${ namespace }/slack/connect`,
			method: 'POST',
			data: {
				term_id: termId,
				channel,
				publish_mode: publishMode,
			},
		} ) ) as {
			ok: boolean;
			channel_id?: string;
			channel_name?: string;
		};

		return {
			success: true,
			channel_id: raw.channel_id,
			channel_name: raw.channel_name,
		};
	} catch ( error ) {
		return {
			success: false,
			error: handleApiError( error ),
		};
	}
}

/**
 * Disconnects a coverage term from its Slack channel.
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @param {number} termId    The coverage term ID.
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function disconnectSlackChannel(
	namespace: string,
	termId: number
): Promise< ApiResult > {
	try {
		await apiFetch( {
			path: `${ namespace }/slack/disconnect-term`,
			method: 'POST',
			data: { term_id: termId },
		} );
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Fetches the publish mode and last sync of an already-linked channel.
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @param {string} channelId Slack channel ID.
 * @return {Promise<{ success: boolean, publishMode?: PublishMode, lastSyncTs?: string, error?: string }>} Result.
 */
async function getSlackChannelSettings(
	namespace: string,
	channelId: string
): Promise< {
	success: boolean;
	publishMode?: PublishMode;
	lastSyncTs?: string;
	error?: string;
} > {
	try {
		const result = ( await apiFetch( {
			path: `${ namespace }/slack/channel/${ channelId }`,
		} ) ) as {
			ok: boolean;
			publish_mode?: PublishMode;
			last_sync_ts?: string;
		};

		return {
			success: true,
			publishMode: result.publish_mode,
			lastSyncTs: result.last_sync_ts,
		};
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Sets the publish mode of an already-linked Slack channel without
 * re-running the connect flow.
 *
 * @param {string}      namespace   REST namespace string from config.restBase.slack.
 * @param {string}      channelId   Slack channel ID.
 * @param {PublishMode} publishMode What the channel does with its messages.
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function updateSlackChannelSettings(
	namespace: string,
	channelId: string,
	publishMode: PublishMode
): Promise< ApiResult > {
	try {
		await apiFetch( {
			path: `${ namespace }/slack/channel/${ channelId }`,
			method: 'POST',
			data: { publish_mode: publishMode },
		} );
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Verifies Slack credentials and stores them on the server.
 *
 * @param {string} namespace     REST namespace string from config.restBase.slack.
 * @param {string} botToken      Slack bot user OAuth token (xoxb-).
 * @param {string} signingSecret Slack signing secret.
 * @return {Promise<SlackVerifyResult>} Result with the workspace team name on success.
 */
async function verifySlackCredentials(
	namespace: string,
	botToken: string,
	signingSecret: string
): Promise< SlackVerifyResult > {
	try {
		const raw = ( await apiFetch( {
			path: `${ namespace }/slack/verify`,
			method: 'POST',
			data: {
				bot_token: botToken,
				signing_secret: signingSecret,
			},
		} ) ) as {
			ok: boolean;
			team?: string;
		};

		return {
			success: true,
			team: raw.team,
		};
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Disconnects the Slack workspace integration (clears all credentials and
 * channel mappings).
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function disconnectSlack( namespace: string ): Promise< ApiResult > {
	try {
		await apiFetch( {
			path: `${ namespace }/slack/disconnect`,
			method: 'POST',
		} );
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Saves the Slack ingestion settings.
 *
 * @param {string} namespace                REST namespace string from config.restBase.slack.
 * @param {Object} settings                 Settings to save.
 * @param {string} settings.ignorePrefix    The message ignore prefix.
 * @param {string} settings.publishReaction Emoji name that publishes a message.
 * @param {string} settings.draftReaction   Emoji name that saves a message as a draft.
 * @param {number} settings.topHeadingLevel Heading level a message's shallowest heading gets, or 0 for off.
 * @return {Promise} Result, with the values as the server stored them.
 */
async function saveSlackSettings(
	namespace: string,
	settings: {
		ignorePrefix: string;
		publishReaction: string;
		draftReaction: string;
		topHeadingLevel: number;
	}
): Promise<
	ApiResult & {
		ignorePrefix?: string;
		publishReaction?: string;
		draftReaction?: string;
		topHeadingLevel?: number;
	}
> {
	try {
		const response = await apiFetch< {
			ignore_prefix?: string;
			publish_reaction?: string;
			draft_reaction?: string;
			top_heading_level?: number;
		} >( {
			path: `${ namespace }/slack/settings`,
			method: 'POST',
			data: {
				ignore_prefix: settings.ignorePrefix,
				publish_reaction: settings.publishReaction,
				draft_reaction: settings.draftReaction,
				top_heading_level: settings.topHeadingLevel,
			},
		} );
		return {
			success: true,
			ignorePrefix: response?.ignore_prefix,
			publishReaction: response?.publish_reaction,
			draftReaction: response?.draft_reaction,
			topHeadingLevel: response?.top_heading_level,
		};
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Lists all linked Slack channels with their coverage term mappings.
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @return {Promise<SlackChannelsResult>} Result with the channel map on success.
 */
async function listSlackChannels(
	namespace: string
): Promise< SlackChannelsResult > {
	try {
		const channels = ( await apiFetch( {
			path: `${ namespace }/slack/channels`,
		} ) ) as ChannelMapping[];

		return { success: true, channels };
	} catch ( error ) {
		return {
			success: false,
			channels: [],
			error: handleApiError( error ),
		};
	}
}

/**
 * Unlinks a Slack channel from its coverage term.
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @param {string} channelId Slack channel ID.
 * @return {Promise<ApiResult>} Result indicating success or failure.
 */
async function unlinkSlackChannel(
	namespace: string,
	channelId: string
): Promise< ApiResult > {
	try {
		await apiFetch( {
			path: `${ namespace }/slack/channel/${ channelId }`,
			method: 'DELETE',
		} );
		return { success: true };
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Fetches the merged Slack settings: workspace identity, masked bot token,
 * bot user, and ingestion settings.
 *
 * @param {string} namespace REST namespace string from config.restBase.slack.
 * @return {Promise<{ success: boolean; settings?: SlackSettingsInfo; error?: string }>} Result.
 */
async function getSlackSettings( namespace: string ): Promise< {
	success: boolean;
	settings?: SlackSettingsInfo;
	error?: string;
} > {
	try {
		const result = ( await apiFetch( {
			path: `${ namespace }/slack/settings`,
		} ) ) as SlackSettingsInfo;

		return { success: true, settings: result };
	} catch ( error ) {
		return { success: false, error: handleApiError( error ) };
	}
}

/**
 * Fetch the Slack monitor log entries after the last one seen.
 *
 * Each successful poll doubles as the monitor keep-alive signal
 * on the server: the first poll starts a fresh log and every
 * poll refreshes its last-seen stamp, so no explicit start/stop
 * lifecycle is needed.
 *
 * @param {string} namespace REST namespace.
 * @param {number} offset    The offset the previous poll returned, or 0.
 *
 * @return {Promise<SlackMonitorLogsResult>} Log entries and new offset.
 */
async function getSlackMonitorLogs(
	namespace: string,
	offset: number
): Promise< SlackMonitorLogsResult > {
	try {
		const result = ( await apiFetch( {
			path: `${ namespace }/slack/monitor/logs?offset=${ offset }`,
		} ) ) as {
			lines: SlackMonitorLogEntry[];
			offset: number;
		};
		return {
			success: true,
			lines: result.lines,
			offset: result.offset,
		};
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

export {
	connectSlackChannel,
	disconnectSlackChannel,
	getSlackChannelSettings,
	getSlackSettings,
	updateSlackChannelSettings,
	verifySlackCredentials,
	disconnectSlack,
	saveSlackSettings,
	listSlackChannels,
	unlinkSlackChannel,
	getSlackMonitorLogs,
};
