/**
 * REST requests for the AI Workspace.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Sends a REST request with the page's current nonce, refreshing an expired one and retrying once.
 *
 * Mirrors `apiFetch()`'s nonce retry, but returns the raw response: callers read its status, and a turn
 * may read its body as a stream. The nonce is shared with `apiFetch()`, so a refresh by either is kept.
 *
 * @param url  The full request URL.
 * @param init Request options. `X-WP-Nonce` and `credentials` are set here.
 * @return The response.
 */
export async function restFetch(
	url: string,
	init: Omit< RequestInit, 'headers' > & {
		headers?: Record< string, string >;
	} = {}
): Promise< Response > {
	const send = () =>
		window.fetch( url, {
			...init,
			credentials: 'same-origin',
			headers: {
				...init.headers,
				'X-WP-Nonce': apiFetch.nonceMiddleware?.nonce ?? '',
			},
		} );

	const response = await send();

	if (
		403 !== response.status ||
		! apiFetch.nonceEndpoint ||
		! apiFetch.nonceMiddleware
	) {
		return response;
	}

	let code = '';

	try {
		const payload: unknown = await response.clone().json();

		if ( payload && typeof payload === 'object' && 'code' in payload ) {
			code = String( payload.code );
		}
	} catch {
		code = '';
	}

	if ( 'rest_cookie_invalid_nonce' !== code ) {
		return response;
	}

	const refreshed = await window.fetch( apiFetch.nonceEndpoint );

	if ( ! refreshed.ok ) {
		return response;
	}

	apiFetch.nonceMiddleware.nonce = await refreshed.text();

	return send();
}
