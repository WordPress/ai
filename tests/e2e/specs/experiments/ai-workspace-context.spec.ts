/**
 * End-to-end coverage for adding posts as context in the AI Workspace (fixtures name post 1).
 */
/**
 * External dependencies
 */
import type { Page, Response } from '@playwright/test';

/**
 * WordPress dependencies
 */
import {
	test,
	expect,
	type RequestUtils,
} from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	activateMockScenario,
	deactivateMockScenario,
	seedCredentials,
	setExperimentEnabled,
} from '../../utils/helpers';

const EXPERIMENT_ID = 'ai-workspace';
const WORKSPACE_PAGE = 'admin.php?page=ai-workspace';
const FIRST_POST = 1;
const NEW_TITLE = 'Welcome to the site';
const SCENARIO = 'workspace-context-general';

/**
 * Puts post 1 back as a fresh install seeds it.
 *
 * @param requestUtils The requestUtils fixture from the test context.
 */
async function resetFirstPost( requestUtils: RequestUtils ): Promise< void > {
	await requestUtils.rest( {
		path: '/ai-e2e/v1/first-post/reset',
		method: 'POST',
	} );
}

/**
 * Deletes every chat the current user has, active and archived.
 *
 * @param requestUtils The requestUtils fixture from the test context.
 */
async function deleteAllChats( requestUtils: RequestUtils ): Promise< void > {
	for ( const archived of [ false, true ] ) {
		const list = ( await requestUtils.rest( {
			path: '/ai/v1/workspace/conversations',
			params: { archived, per_page: 50 },
		} ) ) as { conversations: Array< { id: string } > };

		for ( const chat of list.conversations ) {
			await requestUtils.rest( {
				path: '/ai/v1/workspace/conversations/' + chat.id,
				method: 'DELETE',
			} );
		}
	}
}

/**
 * Reads post 1's stored title, its revision count, and its newest revision's title.
 *
 * @param requestUtils The requestUtils fixture from the test context.
 * @return The raw title, the revision count and the newest revision's raw title.
 */
async function firstPost( requestUtils: RequestUtils ): Promise< {
	title: string;
	revisions: number;
	latestRevisionTitle: string;
} > {
	const post = ( await requestUtils.rest( {
		path: '/wp/v2/posts/' + FIRST_POST,
		params: { context: 'edit' },
	} ) ) as { title: { raw: string } };
	const revisions = ( await requestUtils.rest( {
		path: '/wp/v2/posts/' + FIRST_POST + '/revisions',
		params: { context: 'edit', per_page: 100 },
	} ) ) as { id: number; title: { raw: string } }[];
	const [ newest ] = [ ...revisions ].sort( ( a, b ) => b.id - a.id );

	return {
		title: post.title.raw,
		revisions: revisions.length,
		latestRevisionTitle: newest?.title.raw ?? '',
	};
}

/**
 * Matches the POST that saves a chat's pick list, not its dismiss or turn requests.
 *
 * @param response The response to check.
 * @return Whether it is the pick-list save.
 */
function isContextSave( response: Response ): boolean {
	return (
		response.request().method() === 'POST' &&
		/\/ai\/v1\/workspace\/conversations\/[^/?&]+(?:[?&#]|$)/.test(
			response.url()
		) &&
		( response.request().postData() ?? '' ).includes( '"context"' )
	);
}

/**
 * Searches the picker for post 1 and adds it as a chip.
 *
 * @param page The page.
 */
async function addFirstPost( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Add context' } ).click();
	await page.getByLabel( 'Search posts and pages' ).fill( 'Hello world' );

	await page
		.getByRole( 'list', { name: 'Search results' } )
		.getByRole( 'button', { name: /Hello world!/ } )
		.click();

	await expect(
		page
			.getByRole( 'list', { name: 'Added posts' } )
			.getByText( 'Hello world!' )
	).toBeVisible();
}

/**
 * Switches the composer to General Knowledge.
 *
 * @param page The page.
 */
async function useGeneralKnowledge( page: Page ): Promise< void > {
	await page
		.getByRole( 'button', { name: /Context scope|Site Context/ } )
		.click();
	await page
		.getByRole( 'menuitemradio', { name: /General Knowledge/ } )
		.click();
}

/**
 * Sends a message and waits for the change card.
 *
 * @param page The page.
 * @return The card.
 */
async function askForTitle( page: Page ) {
	await page
		.getByLabel( 'Message', { exact: true } )
		.fill( 'Give this post a clearer title.' );
	await page.getByRole( 'button', { name: 'Send' } ).click();

	const card = page.getByRole( 'region', { name: 'Review 1 change' } );
	await expect( card ).toBeVisible( { timeout: 30000 } );

	return card;
}

test.describe( 'AI Workspace added context', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetFirstPost( requestUtils );
		await seedCredentials( requestUtils, [ 'anthropic' ] );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await deleteAllChats( requestUtils );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await deleteAllChats( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedCredentials( requestUtils, [ 'openai' ] );
		await resetFirstPost( requestUtils );
	} );

	test( 'picks a post in General Knowledge and approves a title change', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await activateMockScenario( requestUtils, SCENARIO );
		await admin.visitAdminPage( WORKSPACE_PAGE );

		const before = await firstPost( requestUtils );

		await addFirstPost( page );
		await useGeneralKnowledge( page );

		const card = await askForTitle( page );

		// Proposing wrote nothing.
		expect( await firstPost( requestUtils ) ).toEqual( before );

		await card.getByRole( 'button', { name: 'Apply 1 change' } ).click();
		await expect(
			page.getByRole( 'region', { name: 'Updated 1 change' } )
		).toBeVisible();

		await expect(
			page.locator( '.ai-workspace__turn' ).nth( 1 )
		).toContainText( "The post's title is updated.", { timeout: 30000 } );

		const after = await firstPost( requestUtils );
		expect( after.title ).toBe( NEW_TITLE );
		expect( after.revisions ).toBeGreaterThan( before.revisions );
		expect( after.latestRevisionTitle ).toBe( NEW_TITLE );
	} );

	test( 'removing a chip refuses an older card for that post', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await activateMockScenario( requestUtils, SCENARIO );
		await admin.visitAdminPage( WORKSPACE_PAGE );

		const before = await firstPost( requestUtils );

		await addFirstPost( page );
		await useGeneralKnowledge( page );

		const card = await askForTitle( page );

		// Wait for the pick-list save so Apply cannot race it.
		const saved = page.waitForResponse( isContextSave );
		await page
			.getByRole( 'button', { name: 'Remove “Hello world!”' } )
			.click();
		expect( ( await saved ).ok() ).toBe( true );
		await card.getByRole( 'button', { name: 'Apply 1 change' } ).click();

		await expect(
			page
				.getByRole( 'region', { name: 'AI Workspace' } )
				.getByText( 'This post was removed from the chat' )
		).toBeVisible();
		expect( await firstPost( requestUtils ) ).toEqual( before );
	} );

	test( 'removing a chip after a recovered turn refuses its older card', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await activateMockScenario( requestUtils, SCENARIO );
		await admin.visitAdminPage( WORKSPACE_PAGE );

		const before = await firstPost( requestUtils );

		// The server finishes the turn, but a proxy stops waiting for it.
		await page.route(
			/\/ai\/v1\/workspace\/messages(?:[?&#]|$)/,
			async ( route ) => {
				await route.fetch();
				await route.fulfill( {
					status: 504,
					contentType: 'text/html',
					body: '',
				} );
			},
			{ times: 1 }
		);

		await addFirstPost( page );
		await useGeneralKnowledge( page );

		const card = await askForTitle( page );

		const saved = page.waitForResponse( isContextSave );
		await page
			.getByRole( 'button', { name: 'Remove “Hello world!”' } )
			.click();
		expect( ( await saved ).ok() ).toBe( true );
		await card.getByRole( 'button', { name: 'Apply 1 change' } ).click();

		await expect(
			page
				.getByRole( 'region', { name: 'AI Workspace' } )
				.getByText( 'This post was removed from the chat' )
		).toBeVisible();
		expect( await firstPost( requestUtils ) ).toEqual( before );
	} );
} );
