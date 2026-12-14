/**
 * External dependencies
 */
import { request } from '@playwright/test';
import type { FullConfig } from '@playwright/test';

/**
 * WordPress dependencies
 */
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

async function globalSetup( config: FullConfig ) {
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const storageStatePath =
		typeof storageState === 'string' ? storageState : undefined;

	const requestContext = await request.newContext( {
		baseURL,
	} );

	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath,
	} );

	// Authenticate and save the storageState to disk.
	await requestUtils.setupRest();

	// Reset the test environment before running the tests.
	await Promise.all( [
		requestUtils.activateTheme( 'twentytwentyone' ),
		requestUtils.activatePlugin( 'e2e-testing' ),
		requestUtils.deleteAllPosts(),
		requestUtils.deleteAllBlocks(),
		requestUtils.resetPreferences(),
	] );

	// Clear mock state a crashed spec may have left behind: only OpenAI keyed, no scenario, no write delay.
	await requestUtils.rest( {
		path: '/ai-e2e/v1/credentials/seed',
		method: 'POST',
		data: { providers: [ 'openai' ] },
	} );
	await requestUtils.rest( {
		path: '/ai-e2e/v1/mock/scenario',
		method: 'DELETE',
	} );
	await requestUtils.rest( {
		path: '/ai-e2e/v1/write-delay',
		method: 'POST',
		data: { seconds: 0 },
	} );

	await requestContext.dispose();
}

export default globalSetup;
