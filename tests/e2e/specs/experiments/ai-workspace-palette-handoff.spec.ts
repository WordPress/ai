/**
 * Browser coverage for "Ask AI" from the command palette into the AI Workspace.
 */
/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import { setExperimentEnabled } from '../../utils/helpers';

const EXPERIMENT_ID = 'ai-workspace';
const AI_RESULT = '[cmdk-item][data-value^="ai-command-palette-search-"]';
const ASK_AI_ROW =
	'[cmdk-item][data-value^="ai-command-palette-search-ask-ai "]';

/**
 * Matches requests to the command palette search ability.
 *
 * @param url The request URL.
 * @return Whether the request runs the ability.
 */
const isAbilityRequest = ( url: URL ) =>
	decodeURIComponent( url.href ).includes( 'ai/command-palette-search/run' );

/**
 * Opens the command palette on the Dashboard and types a search.
 *
 * @param page   The page to search on.
 * @param search The text to type.
 */
async function searchPalette( page: Page, search: string ) {
	await page.goto( '/wp-admin/index.php' );
	await page.keyboard.press( 'ControlOrMeta+k' );

	const input = page.locator( '[cmdk-input]' );
	await expect( input ).toBeFocused();
	await input.fill( search );
}

/**
 * Searches the palette and waits for the AI request to finish.
 *
 * @param page   The page to search on.
 * @param search The text to type.
 */
async function searchPaletteAndWait( page: Page, search: string ) {
	const response = page.waitForResponse( ( candidate ) =>
		isAbilityRequest( new URL( candidate.url() ) )
	);

	await searchPalette( page, search );
	await response;
	await expect(
		page.getByRole( 'option', { name: 'Searching with AI…' } )
	).toBeHidden();
}

test.describe( 'AI Workspace handoff from the command palette', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
	} );

	test( 'Ask AI opens the workspace with the query in the composer, unsent', async ( {
		page,
	} ) => {
		const query = 'which of my posts are missing featured images';

		await searchPaletteAndWait( page, query );

		const row = page.locator( ASK_AI_ROW );
		await expect( row ).toHaveText( `Ask in AI Workspace: ${ query }`, {
			useInnerText: true,
		} );
		await expect( page.locator( AI_RESULT ).last() ).toHaveText(
			`Ask in AI Workspace: ${ query }`,
			{
				useInnerText: true,
			}
		);

		await row.click();
		await page.waitForURL( /page=ai-workspace/ );

		await expect(
			page.getByLabel( 'Message', { exact: true } )
		).toHaveValue( query );
		await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount( 0 );
	} );

	test( 'After a reload, the composer is empty and the URL has no prompt', async ( {
		page,
	} ) => {
		await searchPaletteAndWait( page, 'summarise what I wrote last month' );

		await page.locator( ASK_AI_ROW ).click();
		await page.waitForURL( /page=ai-workspace/ );

		const composer = page.getByLabel( 'Message', { exact: true } );
		await expect( composer ).toHaveValue(
			'summarise what I wrote last month'
		);
		await expect.poll( () => page.url() ).not.toContain( 'wpai-prompt' );

		await page.reload();

		await expect( composer ).toBeVisible();
		await expect( composer ).toHaveValue( '' );
		expect( page.url() ).not.toContain( 'wpai-prompt' );
	} );

	test( 'A 2,000-character query is cut to the cap', async ( {
		admin,
		page,
	} ) => {
		// Opened by URL: typing 2,000 characters makes the palette's fuzzy matching take minutes.
		await admin.visitAdminPage(
			'admin.php',
			`page=ai-workspace&wpai-prompt=${ 'a'.repeat( 2000 ) }`
		);

		await expect(
			page.getByLabel( 'Message', { exact: true } )
		).toHaveValue( 'a'.repeat( 500 ) );
	} );

	test( 'A prompt from a link shows a notice until it is edited', async ( {
		admin,
		page,
	} ) => {
		const notice = page.locator( '.ai-workspace__prefill-notice' );

		await admin.visitAdminPage(
			'admin.php',
			'page=ai-workspace&wpai-prompt=summarise my drafts'
		);

		const composer = page.getByLabel( 'Message', { exact: true } );
		await expect( composer ).toHaveValue( 'summarise my drafts' );
		await expect( notice ).toBeVisible();
		await expect( notice ).toContainText(
			'This message was filled in from a link. Check it before you send it.'
		);

		await composer.press( 'End' );
		await composer.pressSequentially( ' from May' );
		await expect( notice ).toBeHidden();
	} );

	test( 'A query with markup arrives as plain text', async ( { page } ) => {
		await searchPaletteAndWait(
			page,
			'posts with <b>no</b> featured <img src=x onerror=alert(1)>image'
		);

		await page.locator( ASK_AI_ROW ).click();
		await page.waitForURL( /page=ai-workspace/ );

		await expect(
			page.getByLabel( 'Message', { exact: true } )
		).toHaveValue( 'posts with no featured image' );
	} );

	test( 'An empty or whitespace query shows no Ask AI row', async ( {
		page,
	} ) => {
		let requests = 0;
		await page.route( isAbilityRequest, async ( route ) => {
			requests++;
			await route.continue();
		} );

		await searchPalette( page, '      ' );

		// Longer than the loader's debounce.
		await page.waitForTimeout( 1000 );
		await expect( page.locator( ASK_AI_ROW ) ).toHaveCount( 0 );
		expect( requests ).toBe( 0 );
	} );

	test( 'When the AI request fails, a workspace user sees only the Ask AI row', async ( {
		page,
	} ) => {
		await page.route( isAbilityRequest, ( route ) =>
			route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'invalid_response',
					message: 'Could not parse the AI response.',
				} ),
			} )
		);

		await searchPaletteAndWait( page, 'how do I hide my site from google' );

		const rows = page.locator( AI_RESULT );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows ).toHaveText(
			'Ask in AI Workspace: how do I hide my site from google',
			{
				useInnerText: true,
			}
		);
		await expect( rows ).toHaveAttribute( 'aria-selected', 'true' );
	} );
} );
