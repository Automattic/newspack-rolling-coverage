/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { handleApiError } from './api-error';
import type { ReaderAnalyticsResult, ReaderAnalyticsSetting } from '../types';

/**
 * Fetches whether the site reports reader events to its analytics.
 *
 * @param {string} restUrl Full REST URL for the setting's endpoint.
 * @return {Promise<ReaderAnalyticsResult>} Result with the setting on success or an error on failure.
 */
async function fetchReaderAnalytics(
	restUrl: string
): Promise< ReaderAnalyticsResult > {
	try {
		const setting = await apiFetch< ReaderAnalyticsSetting >( {
			url: restUrl,
			method: 'GET',
		} );
		return { success: true, data: setting };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

/**
 * Saves whether the site reports reader events to its analytics.
 *
 * @param {string}                 restUrl Full REST URL for the setting's endpoint.
 * @param {ReaderAnalyticsSetting} setting The setting to save.
 * @return {Promise<ReaderAnalyticsResult>} Result with the saved setting on success or an error on failure.
 */
async function saveReaderAnalytics(
	restUrl: string,
	setting: ReaderAnalyticsSetting
): Promise< ReaderAnalyticsResult > {
	try {
		const saved = await apiFetch< ReaderAnalyticsSetting >( {
			url: restUrl,
			method: 'POST',
			data: setting,
		} );
		return { success: true, data: saved };
	} catch ( error ) {
		return { success: false, error: handleApiError( error as Error ) };
	}
}

export { fetchReaderAnalytics, saveReaderAnalytics };
