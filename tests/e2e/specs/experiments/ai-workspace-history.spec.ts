/**
 * End-to-end coverage for the AI Workspace chat history panel.
 */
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
	openSpacesPanel,
} from '../../utils/helpers';

const EXPERIMENT_ID = 'ai-workspace';
const WORKSPACE_PAGE = 'admin.php?page=ai-workspace';

// The mocked OpenAI responses fixture answers every plain turn with this text.
const MOCKED_RESPONSE =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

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
 * Sends one message and waits for the reply.
 *
 * @param page    The page.
 * @param message The message.
 * @param reply   Text the reply contains.
 */
async function sendAndWait(
	page: import( '@playwright/test' ).Page,
	message: string,
	reply: string = MOCKED_RESPONSE
): Promise< void > {
	const turns = page.locator( '.ai-workspace__turn' );
	const before = await turns.count();

	await page.getByLabel( 'Message', { exact: true } ).fill( message );
	await page.getByRole( 'button', { name: 'Send' } ).click();
	await expect( turns ).toHaveCount( before + 1 );
	await expect( turns.last() ).toContainText( reply, { timeout: 30000 } );
}

test.describe( 'AI Workspace chat history', () => {
	test.beforeEach( async ( { page, requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await deleteAllChats( requestUtils );
		await page.setViewportSize( { width: 1280, height: 900 } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deleteAllChats( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
	} );

	test( 'starts closed, then starts, finds and renames chats', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'starts with the Spaces panel closed', async () => {
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await expect(
				page.getByRole( 'button', { name: 'Spaces', exact: true } )
			).toHaveAttribute( 'aria-expanded', 'false' );
			await expect(
				page.getByRole( 'complementary', { name: 'Spaces' } )
			).toBeHidden();
		} );

		await test.step( 'starts a new chat, then finds the old one and carries on in it', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );

			await sendAndWait( page, 'Plan the spring newsletter' );
			await sendAndWait( page, 'And the summer one' );

			const panel = await openSpacesPanel( page );
			const row = panel.getByRole( 'button', {
				name: 'Plan the spring newsletter',
				exact: true,
			} );

			await expect( row ).toBeVisible();

			await panel.getByRole( 'button', { name: 'New space' } ).click();

			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				0
			);
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();
			await expect( row ).toBeVisible();

			await row.click();

			const turns = page.locator( '.ai-workspace__turn' );

			await expect( turns ).toHaveCount( 2 );
			await expect( turns.first() ).toContainText(
				'Plan the spring newsletter'
			);
			await expect( turns.first() ).toContainText( MOCKED_RESPONSE );
			await expect( page ).toHaveURL( /[?&]chat=[A-Za-z0-9-]+/ );

			// A further message continues the same chat, not a new one.
			await sendAndWait( page, 'One more thing' );
			await expect( panel.getByRole( 'listitem' ) ).toHaveCount( 1 );

			await page.reload();
			await expect( turns ).toHaveCount( 3, { timeout: 30000 } );
		} );

		await test.step( 'renames a chat, and the name survives a reload', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Original name' );

			const panel = await openSpacesPanel( page );

			await panel
				.getByRole( 'button', { name: 'Actions for “Original name”' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Rename' } ).click();

			const field = panel.getByRole( 'textbox', { name: 'Space name' } );

			await field.fill( 'Launch plan' );
			await field.press( 'Enter' );

			await expect(
				panel.getByRole( 'button', {
					name: 'Launch plan',
					exact: true,
				} )
			).toBeVisible();

			// Leaving the name empty keeps the old one.
			await panel
				.getByRole( 'button', { name: 'Actions for “Launch plan”' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Rename' } ).click();
			await field.fill( '   ' );
			await field.press( 'Enter' );

			await expect(
				panel.getByRole( 'button', {
					name: 'Launch plan',
					exact: true,
				} )
			).toBeVisible();

			await page.reload();
			await expect(
				( await openSpacesPanel( page ) ).getByRole( 'button', {
					name: 'Launch plan',
					exact: true,
				} )
			).toBeVisible();
		} );

		await test.step( 'returns focus to the chat after saving a rename', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Original name' );

			const panel = await openSpacesPanel( page );

			await panel
				.getByRole( 'button', { name: 'Actions for “Original name”' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Rename' } ).click();

			const field = panel.getByRole( 'textbox', { name: 'Space name' } );

			await field.fill( 'Launch plan' );
			await field.press( 'Enter' );

			await expect(
				panel.getByRole( 'button', {
					name: 'Launch plan',
					exact: true,
				} )
			).toBeFocused();
		} );
	} );

	test( 'archives, restores and deletes chats', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'archives, shows and restores a chat', async () => {
			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Old idea' );

			const panel = await openSpacesPanel( page );

			await panel
				.getByRole( 'button', { name: 'Actions for “Old idea”' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Archive' } ).click();

			await expect(
				panel.getByRole( 'button', { name: 'Old idea', exact: true } )
			).toHaveCount( 0 );
			// The archived row held focus, and no row is left to take it.
			await expect(
				panel.getByRole( 'button', { name: 'New space' } )
			).toBeFocused();

			await panel.getByRole( 'button', { name: 'Archived' } ).click();
			await expect(
				panel.getByRole( 'button', { name: 'Old idea', exact: true } )
			).toBeVisible();

			await panel
				.getByRole( 'button', { name: 'Actions for “Old idea”' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Restore' } ).click();

			await expect( panel ).toContainText( 'No archived spaces.' );

			await panel.getByRole( 'button', { name: 'Archived' } ).click();
			await expect(
				panel.getByRole( 'button', { name: 'Old idea', exact: true } )
			).toBeVisible();
		} );

		await test.step( 'deletes a chat only once confirmed', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Throwaway' );

			const panel = await openSpacesPanel( page );
			const row = panel.getByRole( 'button', {
				name: 'Throwaway',
				exact: true,
			} );
			const actions = panel.getByRole( 'button', {
				name: 'Actions for “Throwaway”',
			} );

			await actions.click();
			await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
			await page.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( row ).toBeVisible();

			await actions.click();
			await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
			await page
				.getByRole( 'dialog' )
				.getByRole( 'button', { name: 'Delete' } )
				.click();

			await expect( row ).toHaveCount( 0 );
			await expect( panel ).toContainText( 'No spaces yet.' );
			await expect(
				panel.getByRole( 'button', { name: 'New space' } )
			).toBeFocused();

			// The chat on screen was the one deleted, so the screen starts afresh.
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();
		} );

		await test.step( 'deleting a chat moves focus to the next one in the list', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Keep this one' );

			const panel = await openSpacesPanel( page );

			await panel.getByRole( 'button', { name: 'New space' } ).click();
			await sendAndWait( page, 'Delete this one' );

			const kept = panel.getByRole( 'button', {
				name: 'Keep this one',
				exact: true,
			} );

			await panel
				.getByRole( 'button', {
					name: 'Actions for “Delete this one”',
				} )
				.click();
			await page.getByRole( 'menuitem', { name: 'Delete' } ).click();
			await page
				.getByRole( 'dialog' )
				.getByRole( 'button', { name: 'Delete' } )
				.click();

			await expect(
				panel.getByRole( 'button', {
					name: 'Delete this one',
					exact: true,
				} )
			).toHaveCount( 0 );
			await expect( kept ).toBeFocused();
		} );
	} );

	test( 'handles chats that are loading, missing or left mid-turn, and works as a drawer', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'a chat that fails to load stays in the address', async () => {
			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'Keep me in the address' );
			await expect( page ).toHaveURL( /[?&]chat=[A-Za-z0-9-]+/ );

			const address = page.url();

			// The chat's own route fails, as it would with the network down.
			await page.route(
				( url ) =>
					decodeURIComponent( url.href ).includes(
						'/workspace/conversations/'
					),
				( route ) => route.abort()
			);

			await page.goto( address );

			await expect(
				page.locator( '.components-notice__content', {
					hasText: 'That space could not be opened.',
				} )
			).toBeVisible( { timeout: 30000 } );
			await expect( page ).toHaveURL( /[?&]chat=[A-Za-z0-9-]+/ );

			await page.unrouteAll( { behavior: 'ignoreErrors' } );
		} );

		await test.step( 'nothing can be sent while a chat is still loading', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'A chat to come back to' );

			const panel = await openSpacesPanel( page );

			await panel.getByRole( 'button', { name: 'New space' } ).click();

			let release: () => void = () => undefined;
			const gate = new Promise< void >( ( resolve ) => {
				release = resolve;
			} );

			await page.route(
				( url ) =>
					decodeURIComponent( url.href ).includes(
						'/workspace/conversations/'
					),
				async ( route ) => {
					await gate;
					await route.continue();
				}
			);

			await panel
				.getByRole( 'button', {
					name: 'A chat to come back to',
					exact: true,
				} )
				.click();

			// Read-only rather than disabled, so focus is not lost; Send stays unavailable.
			await expect(
				page.getByLabel( 'Message', { exact: true } )
			).not.toBeEditable();
			await expect(
				page.getByRole( 'button', { name: 'Send' } )
			).toBeDisabled();

			release();

			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				1
			);
			await expect(
				page.getByLabel( 'Message', { exact: true } )
			).toBeEditable();

			await page.unrouteAll( { behavior: 'ignoreErrors' } );
		} );

		await test.step( 'leaving a chat mid-turn cancels the turn and keeps its reply out', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage( WORKSPACE_PAGE );
			await sendAndWait( page, 'A chat with a slow second turn' );

			// The next turn is held, so it is still running when the chat is left.
			await page.route(
				( url ) => {
					const href = decodeURIComponent( url.href );

					return (
						href.includes( '/workspace/messages' ) &&
						! href.includes( '/cancel' )
					);
				},
				async ( route ) => {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 3000 )
					);
					await route.continue().catch( () => undefined );
				}
			);

			const cancelled = page.waitForRequest(
				( request ) =>
					'POST' === request.method() &&
					decodeURIComponent( request.url() ).includes(
						'/workspace/messages/cancel'
					)
			);

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'Slow one' );
			await page.getByRole( 'button', { name: 'Send' } ).click();
			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				2
			);

			await (
				await openSpacesPanel( page )
			)
				.getByRole( 'button', { name: 'New space' } )
				.click();

			await cancelled;

			// Once the held request would have answered, nothing of it appears.
			await page.waitForTimeout( 4000 );
			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				0
			);
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();

			await page.unrouteAll( { behavior: 'ignoreErrors' } );
		} );

		await test.step( 'a chat that is not there says so', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await admin.visitAdminPage(
				WORKSPACE_PAGE + '&chat=00000000-0000-4000-8000-000000000000'
			);

			await expect(
				page.locator( '.components-notice__content', {
					hasText: 'That space was not found.',
				} )
			).toBeVisible( { timeout: 30000 } );
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();
		} );

		await test.step( 'opens and closes as a drawer by keyboard on a narrow screen', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await deleteAllChats( requestUtils );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await page.setViewportSize( { width: 1280, height: 900 } );

			await page.setViewportSize( { width: 390, height: 800 } );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			const toggle = page.getByRole( 'button', { name: 'Spaces' } );
			const panel = page.getByRole( 'complementary', { name: 'Spaces' } );

			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( panel ).toBeHidden();

			await toggle.focus();
			await page.keyboard.press( 'Enter' );

			await expect( panel ).toBeVisible();
			await expect(
				panel.getByRole( 'button', { name: 'New space' } )
			).toBeFocused();

			await page.keyboard.press( 'Escape' );

			await expect( panel ).toBeHidden();
			await expect( toggle ).toBeFocused();
		} );
	} );
} );

test.describe( 'AI Workspace chat history with proposals', () => {
	test.beforeEach( async ( { page, requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await seedCredentials( requestUtils, [ 'anthropic' ] );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await deleteAllChats( requestUtils );
		await activateMockScenario( requestUtils, 'workspace-proposal' );
		await page.setViewportSize( { width: 1280, height: 900 } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await deleteAllChats( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedCredentials( requestUtils, [ 'openai' ] );
		await requestUtils.deleteAllPosts();
	} );

	test( 'a reopened chat shows the drafts it created, with their links', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( WORKSPACE_PAGE );

		await page
			.getByLabel( 'Message', { exact: true } )
			.fill( 'Draft me something about the site.' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		const review = page.getByRole( 'region', {
			name: /^Create \d+ drafts?$/,
		} );
		await expect( review ).toBeVisible( { timeout: 30000 } );
		await review.getByRole( 'checkbox' ).first().check();
		await review.getByRole( 'button', { name: /^Create / } ).click();
		await expect(
			page.getByRole( 'link', { name: 'Open draft' } )
		).toBeVisible();

		const panel = await openSpacesPanel( page );

		await panel.getByRole( 'button', { name: 'New space' } ).click();
		await panel
			.getByRole( 'button', {
				name: 'Draft me something about the site.',
				exact: true,
			} )
			.click();

		await expect(
			page.getByRole( 'link', { name: 'Open draft' } )
		).toBeVisible( { timeout: 30000 } );
		await expect( page.getByRole( 'checkbox' ) ).toHaveCount( 0 );
	} );
} );

test.describe( 'AI Workspace chat history with a question', () => {
	test.beforeEach( async ( { page, requestUtils } ) => {
		await seedCredentials( requestUtils, [ 'anthropic' ] );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await deleteAllChats( requestUtils );
		await activateMockScenario( requestUtils, 'workspace-ask' );
		await page.setViewportSize( { width: 1280, height: 900 } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await deleteAllChats( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedCredentials( requestUtils, [ 'openai' ] );
	} );

	test( 'a dismissed question stays dismissed when the chat is reopened', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( WORKSPACE_PAGE );

		await page
			.getByLabel( 'Message', { exact: true } )
			.fill( 'Plan a series about the block editor.' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		const card = page.getByRole( 'group', {
			name: 'How would you like to go on?',
		} );
		await expect( card ).toBeVisible( { timeout: 30000 } );

		await card.getByRole( 'button', { name: 'Dismiss question' } ).click();
		await expect( card ).toContainText( 'Dismissed' );

		await page.reload();

		await expect( card ).toBeVisible( { timeout: 30000 } );
		await expect( card ).toContainText( 'Dismissed' );
		await expect(
			card.getByRole( 'button', { name: 'Dismiss question' } )
		).toHaveCount( 0 );
		await expect(
			card.getByRole( 'button', { name: 'Fewer parts' } )
		).toBeDisabled();
		await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount( 1 );
	} );
} );
