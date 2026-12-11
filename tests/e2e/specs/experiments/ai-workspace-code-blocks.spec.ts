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

// The `workspace-code` scenario (a 40-line html and a 5-line php block) is served only by the Anthropic mock.
const seedAnthropic = ( requestUtils: RequestUtils ) =>
	seedCredentials( requestUtils, [ 'anthropic' ] );

const seedOpenAi = ( requestUtils: RequestUtils ) =>
	seedCredentials( requestUtils, [ 'openai' ] );

test.describe( 'AI Workspace code blocks', () => {
	test.beforeEach( async ( { admin, page, requestUtils } ) => {
		await seedAnthropic( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await activateMockScenario( requestUtils, 'workspace-code' );
		await admin.visitAdminPage( WORKSPACE_PAGE );

		await page
			.getByLabel( 'Message', { exact: true } )
			.fill( 'Write a template' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await expect( page.locator( '.ai-workspace__code' ) ).toHaveCount( 2, {
			timeout: 30000,
		} );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedOpenAi( requestUtils );
	} );

	test( 'collapses long blocks and copies a whole block', async ( {
		admin,
		context,
		page,
		requestUtils,
	} ) => {
		await test.step( 'collapses a long block behind a toggle that shows every line', async () => {
			const block = page.locator( '.ai-workspace__code' ).first();
			const pre = block.locator( 'pre' );
			const toggle = block.locator( '.ai-workspace__code-toggle' );

			await expect( toggle ).toHaveAccessibleName( 'Show all 40 lines' );
			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );

			const clipped = await pre.evaluate(
				( node ) => node.scrollHeight > node.clientHeight + 1
			);
			expect( clipped ).toBe( true );

			await toggle.click();

			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
			await expect( toggle ).toHaveAccessibleName( 'Show fewer lines' );
			expect(
				await pre.evaluate(
					( node ) => node.scrollHeight <= node.clientHeight + 1
				)
			).toBe( true );
		} );

		await test.step( 'copies the whole block from an icon in its top corner', async () => {
			await deactivateMockScenario( requestUtils );
			await activateMockScenario( requestUtils, 'workspace-code' );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'Write a template' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			await expect( page.locator( '.ai-workspace__code' ) ).toHaveCount(
				2,
				{
					timeout: 30000,
				}
			);

			await context.grantPermissions( [
				'clipboard-read',
				'clipboard-write',
			] );

			const block = page.locator( '.ai-workspace__code' ).first();
			const copy = block.getByRole( 'button', { name: 'Copy code' } );

			await expect( copy ).toBeVisible();

			// The control sits in the block's top-right corner, not under the code.
			const blockBox = await block.boundingBox();
			const copyBox = await copy.boundingBox();

			if ( ! blockBox || ! copyBox ) {
				throw new Error(
					'The code block or its copy control has no box.'
				);
			}

			expect( copyBox.y - blockBox.y ).toBeLessThanOrEqual( 16 );
			expect(
				blockBox.x + blockBox.width - ( copyBox.x + copyBox.width )
			).toBeLessThanOrEqual( 16 );

			// The block is still collapsed, and the copy takes every line anyway.
			await copy.click();

			const copied = await page.evaluate( () =>
				navigator.clipboard.readText()
			);

			expect( copied.split( '\n' ) ).toHaveLength( 40 );
			expect( copied.startsWith( '<!-- wp:group -->' ) ).toBe( true );
			expect( copied.endsWith( '</div>' ) ).toBe( true );

			await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
				'Copied'
			);

			await expect(
				block.getByRole( 'button', { name: 'Copied' } )
			).toBeVisible();
		} );
	} );
} );
