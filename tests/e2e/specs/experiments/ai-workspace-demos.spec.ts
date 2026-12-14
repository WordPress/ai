/**
 * End-to-end coverage for the AI Workspace starter prompts, with the model scripted by fixtures.
 */
/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * WordPress dependencies
 */
import {
	test,
	expect,
	type Admin,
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

/**
 * The prompt each suggestion fills the composer with, pinned to what the tools can deliver.
 */
const PROMPTS: Record< string, string > = {
	'Audit content':
		'List the posts tagged Updates from 2023 that have no featured image.',
};

/**
 * Sends one starter prompt, as worded, from the empty state.
 *
 * @param admin    The admin fixture.
 * @param page     The page fixture.
 * @param label    The suggestion's label.
 * @param scenario The fixture that scripts the model.
 * @param utils    The requestUtils fixture.
 */
async function sendSuggestion(
	admin: Admin,
	page: Page,
	label: string,
	scenario: string,
	utils: RequestUtils
) {
	await activateMockScenario( utils, scenario );
	await admin.visitAdminPage( WORKSPACE_PAGE );

	// Scoped: the Chats panel can list an earlier chat with the same name.
	await page
		.locator( '.ai-workspace__suggestions' )
		.getByRole( 'button', { name: new RegExp( `^${ label }` ) } )
		.click();
	await expect( page.getByLabel( 'Message', { exact: true } ) ).toHaveValue(
		PROMPTS[ label ]
	);
	await page.getByRole( 'button', { name: 'Send' } ).click();
}

/**
 * Returns the abilities a turn's tool steps list, in the order they ran.
 *
 * @param page The page fixture.
 * @return The ability names.
 */
async function toolOrder( page: Page ): Promise< string[] > {
	const tools = page
		.locator( '.ai-workspace__turn' )
		.first()
		.locator( '.ai-workspace__tools' );

	await tools.locator( 'summary' ).click();

	return tools.locator( 'li > code' ).allTextContents();
}

test.describe( 'AI Workspace starter prompts', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await seedCredentials( requestUtils, [ 'anthropic' ] );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedCredentials( requestUtils, [ 'openai' ] );
		await requestUtils.deleteAllPosts();
	} );

	test( 'Audit content lists exactly the matching posts, then offers next steps', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const tag = ( await requestUtils.rest( {
			path: '/wp/v2/tags',
			method: 'POST',
			data: { name: 'Updates', slug: 'updates' },
		} ) ) as { id: number };

		const post = ( title: string, date: string, tags: number[] ) =>
			requestUtils.createPost( {
				title,
				status: 'publish',
				date,
				tags,
			} as Parameters< RequestUtils[ 'createPost' ] >[ 0 ] );

		await post( 'Spring release notes', '2023-04-10T10:00:00', [ tag.id ] );
		await post( 'Autumn release notes', '2023-10-02T10:00:00', [ tag.id ] );
		await post( 'Release notes from 2024', '2024-03-01T10:00:00', [
			tag.id,
		] );
		await post( 'An untagged 2023 post', '2023-06-01T10:00:00', [] );

		try {
			await sendSuggestion(
				admin,
				page,
				'Audit content',
				'workspace-audit',
				requestUtils
			);

			const question = page.getByRole( 'group', { name: 'What next?' } );
			await expect( question ).toBeVisible( { timeout: 30000 } );
			await expect(
				question.getByRole( 'button', { name: 'Narrow the filter' } )
			).toBeVisible();

			expect( await toolOrder( page ) ).toEqual( [
				'ai/search-content',
			] );

			const table = page.locator( '.ai-workspace__results' );
			await expect( table ).toContainText( 'Spring release notes' );
			await expect( table ).toContainText( 'Autumn release notes' );
			await expect( table ).not.toContainText(
				'Release notes from 2024'
			);
			await expect( table ).not.toContainText( 'An untagged 2023 post' );
		} finally {
			await requestUtils.rest( {
				path: `/wp/v2/tags/${ tag.id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );
} );
