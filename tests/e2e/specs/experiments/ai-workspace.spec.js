/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	activateMockScenario,
	deactivateMockScenario,
	openSpacesPanel,
	seedCredentials,
	setExperimentEnabled,
} from '../../utils/helpers';

const EXPERIMENT_ID = 'ai-workspace';
const WORKSPACE_PAGE = 'admin.php?page=ai-workspace';

// The mocked OpenAI responses fixture answers every workspace turn with this text.
const MOCKED_RESPONSE =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

test.describe( 'AI Workspace transcript', () => {
	test.beforeEach( async ( { admin, requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await admin.visitAdminPage( WORKSPACE_PAGE );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
	} );

	test( 'the composer hints at sending, streams a turn, and is reachable by keyboard', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'the composer carries one hint that names the send shortcut', async () => {
			const input = page.getByLabel( 'Message', { exact: true } );

			await expect( input ).toHaveAttribute(
				'placeholder',
				/⌘\/Ctrl \+ Enter to send/
			);

			await expect(
				page.locator(
					'.ai-workspace__composer .components-base-control__help'
				)
			).toHaveCount( 0 );

			await expect( input ).toHaveAccessibleDescription(
				'Press Command or Control and Enter to send.'
			);

			await input.fill( 'What should I write about next?' );
			await input.press( 'ControlOrMeta+Enter' );

			await expect( page.locator( '.ai-workspace__turn' ) ).toContainText(
				MOCKED_RESPONSE,
				{ timeout: 30000 }
			);
		} );

		await test.step( 'streams a turn into the transcript and clears it', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'What should I write about next?' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			const turn = page.locator( '.ai-workspace__turn' ).first();
			await expect( turn ).toContainText(
				'What should I write about next?'
			);
			await expect( turn ).toContainText( MOCKED_RESPONSE, {
				timeout: 30000,
			} );

			await expect(
				page.locator( '.ai-workspace__progress' )
			).toHaveCount( 0 );

			await expect(
				page.getByLabel( 'Message', { exact: true } )
			).toBeFocused();

			await (
				await openSpacesPanel( page )
			)
				.getByRole( 'button', { name: 'New space' } )
				.click();

			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				0
			);
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();
			await expect(
				page.locator( '.ai-workspace__suggestion' )
			).toHaveCount( 4 );
			await expect(
				page.getByRole( 'button', { name: 'New space' } )
			).toHaveCount( 1 );
		} );

		await test.step( 'reaches the scope control, the input and the turn controls by keyboard', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await expect(
				page.getByLabel( 'Message', { exact: true } )
			).toBeVisible();

			await page.getByLabel( 'Message', { exact: true } ).focus();

			const order = [];

			for ( let step = 0; step < 3; step++ ) {
				await page.keyboard.press( 'Tab' );

				const focused = page.locator( ':focus' );

				order.push(
					( await focused.getAttribute( 'aria-label' ) ) ||
						( await focused.textContent() ) ||
						( await focused.evaluate( ( node ) => node.tagName ) )
				);
			}

			expect( order.join( '|' ) ).toContain( 'Context scope' );
			expect( order.join( '|' ) ).toContain( 'Stop' );
			expect( order.join( '|' ) ).toContain( 'Send' );
		} );
	} );
} );

/**
 * Holds every turn request open until it is released, since the mock answers instantly.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<{ release: () => Promise<void> }>} Lets the held turns go on.
 */
async function holdTurns( page ) {
	const held = [];
	let isReleased = false;

	await page.route(
		( url ) =>
			url.href.includes( 'workspace/messages' ) &&
			! url.href.includes( 'cancel' ),
		( route ) => {
			if ( isReleased ) {
				return route.continue();
			}

			held.push( route );
		}
	);

	return {
		release: async () => {
			isReleased = true;
			await Promise.all( held.map( ( route ) => route.continue() ) );
		},
	};
}

/**
 * Reads a sprite's source as text, so a still frame can be told from a moving one.
 *
 * @param {import('@playwright/test').Locator} sprite The sprite image.
 * @return {Promise<string>} The decoded source.
 */
function spriteSource( sprite ) {
	return sprite.evaluate( ( node ) => decodeURIComponent( node.src ) );
}

/**
 * Whether a sprite image loaded and decoded.
 *
 * @param {import('@playwright/test').Locator} sprite The sprite image.
 * @return {Promise<boolean>} True when the image rendered.
 */
function spriteLoaded( sprite ) {
	return sprite.evaluate(
		( node ) => node.complete && node.naturalWidth > 0
	);
}

test.describe( 'AI Workspace Wapuu', () => {
	test.beforeEach( async ( { admin, requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await admin.visitAdminPage( WORKSPACE_PAGE );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
	} );

	test( 'the busy Wapuu holds still with reduced motion, and a failed turn shows the error Wapuu', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'with reduced motion the busy Wapuu is a still frame', async () => {
			await page.emulateMedia( { reducedMotion: 'reduce' } );
			await holdTurns( page );

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'What should I write about next?' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			const sprite = page.locator(
				'.ai-workspace__progress .ai-workspace__wapuu--busy'
			);

			await expect( sprite ).toBeVisible();

			// An image's reduced-motion query runs in its own document, so check the source instead.
			expect( await spriteSource( sprite ) ).toContain(
				'animation:none'
			);
			expect( await spriteLoaded( sprite ) ).toBe( true );
		} );

		await test.step( 'a failed turn shows the error Wapuu with the error', async () => {
			await page.emulateMedia( { reducedMotion: null } );
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await page.route(
				( url ) =>
					url.href.includes( 'workspace/messages' ) &&
					! url.href.includes( 'cancel' ),
				( route ) => route.abort( 'failed' )
			);

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'What should I write about next?' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			const failure = page
				.locator( '.ai-workspace__turn' )
				.first()
				.locator(
					'.components-notice.is-error .ai-workspace__failure'
				);

			await expect( failure ).toBeVisible();
			await expect( failure ).not.toHaveText( '' );

			const sprite = failure.locator( '.ai-workspace__wapuu--error' );

			await expect( sprite ).toBeVisible();
			await expect( sprite ).toHaveAttribute( 'alt', '' );
			expect( await spriteLoaded( sprite ) ).toBe( true );

			await expect(
				page.locator( '.ai-workspace__wapuu--busy' )
			).toHaveCount( 0 );
		} );
	} );
} );

test.describe( 'AI Workspace composer during a turn', () => {
	const DRAFT = 'Now list three more ideas.';

	test.beforeEach( async ( { admin, requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await admin.visitAdminPage( WORKSPACE_PAGE );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
	} );

	test( 'a draft written during a turn can be sent after it and survives Stop', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'the next message can be drafted while a turn runs, and sent after it', async () => {
			const turns = await holdTurns( page );
			const input = page.getByLabel( 'Message', { exact: true } );
			const send = page.getByRole( 'button', { name: 'Send' } );
			const stop = page.getByRole( 'button', { name: 'Stop' } );

			await input.fill( 'What should I write about next?' );
			await send.click();
			await expect(
				page.locator( '.ai-workspace__progress' )
			).toBeVisible();

			await expect( input ).toBeEditable();
			await input.fill( DRAFT );
			await expect( send ).toBeDisabled();
			await expect( stop ).toBeEnabled();

			// The shortcut does not send the draft mid-turn, nor clear it.
			await input.press( 'ControlOrMeta+Enter' );
			await expect( page.locator( '.ai-workspace__turn' ) ).toHaveCount(
				1
			);
			await expect( input ).toHaveValue( DRAFT );

			await turns.release();
			await expect(
				page.locator( '.ai-workspace__turn' ).first()
			).toContainText( MOCKED_RESPONSE, { timeout: 30000 } );

			await expect( input ).toHaveValue( DRAFT );
			await expect( input ).toBeFocused();
			await expect( send ).toBeEnabled();

			await send.click();
			await expect(
				page.locator( '.ai-workspace__turn' ).nth( 1 )
			).toContainText( DRAFT );
		} );

		await test.step( 'a draft written during a turn survives Stop', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			const turns = await holdTurns( page );
			const input = page.getByLabel( 'Message', { exact: true } );

			await input.fill( 'What should I write about next?' );
			await page.getByRole( 'button', { name: 'Send' } ).click();
			await input.fill( DRAFT );

			const cancel = page.waitForResponse( ( response ) =>
				decodeURIComponent( response.url() ).includes(
					'workspace/messages/cancel'
				)
			);
			await page.getByRole( 'button', { name: 'Stop' } ).click();
			await cancel;

			// Stop cancels on the server, so let the held turn reach it and end.
			await turns.release();

			await expect(
				page.locator( '.ai-workspace__progress' )
			).toHaveCount( 0 );
			await expect( input ).toHaveValue( DRAFT );
			await expect(
				page.getByRole( 'button', { name: 'Send' } )
			).toBeEnabled();
		} );
	} );
} );

// The last line of the `workspace-long-reply` scenario, served only by the Anthropic mock.
const LONG_REPLY_END = 'That is the last idea on the list.';

/**
 * Waits until the browser has dispatched any pending scroll events.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function settleScroll( page ) {
	await page.evaluate(
		() =>
			new Promise( ( resolve ) =>
				window.requestAnimationFrame( () =>
					window.requestAnimationFrame( resolve )
				)
			)
	);
}

/**
 * Reports how far the transcript is from its bottom, in pixels.
 *
 * @param {import('@playwright/test').Locator} transcript The transcript.
 * @return {Promise<number>} The distance.
 */
function distanceFromBottom( transcript ) {
	return transcript.evaluate(
		( node ) => node.scrollHeight - node.scrollTop - node.clientHeight
	);
}

test.describe( 'AI Workspace transcript scrolling', () => {
	test.beforeEach( async ( { admin, page, requestUtils } ) => {
		await seedCredentials( requestUtils, [ 'anthropic' ] );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, true );
		await activateMockScenario( requestUtils, 'workspace-long-reply' );
		await admin.visitAdminPage( WORKSPACE_PAGE );

		await page
			.getByLabel( 'Message', { exact: true } )
			.fill( 'Give me forty post ideas' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await expect(
			page.locator( '.ai-workspace__turn' ).first()
		).toContainText( LONG_REPLY_END, { timeout: 30000 } );
		await expect( page.locator( '.ai-workspace__progress' ) ).toHaveCount(
			0
		);
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await deactivateMockScenario( requestUtils );
		await setExperimentEnabled( requestUtils, EXPERIMENT_ID, false );
		await seedCredentials( requestUtils, [ 'openai' ] );
	} );

	test( 'a long reply stays in view unless the reader scrolls up', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'a reply taller than the transcript keeps its last line in view', async () => {
			const transcript = page.locator( '.ai-workspace__transcript' );

			expect(
				await transcript.evaluate(
					( node ) => node.scrollHeight > node.clientHeight * 1.5
				)
			).toBe( true );

			await expect(
				page
					.locator( '.ai-workspace__turn' )
					.first()
					.getByText( LONG_REPLY_END )
			).toBeInViewport( { ratio: 1 } );

			// Following the reply never takes focus from the composer.
			await expect(
				page.getByLabel( 'Message', { exact: true } )
			).toBeFocused();
		} );

		await test.step( 'scrolling up mid-turn holds the position as the reply arrives', async () => {
			await deactivateMockScenario( requestUtils );
			await activateMockScenario( requestUtils, 'workspace-long-reply' );
			await admin.visitAdminPage( WORKSPACE_PAGE );

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'Give me forty post ideas' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			await expect(
				page.locator( '.ai-workspace__turn' ).first()
			).toContainText( LONG_REPLY_END, { timeout: 30000 } );
			await expect(
				page.locator( '.ai-workspace__progress' )
			).toHaveCount( 0 );

			const transcript = page.locator( '.ai-workspace__transcript' );
			const turns = await holdTurns( page );

			await page
				.getByLabel( 'Message', { exact: true } )
				.fill( 'And forty more' );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			const second = page.locator( '.ai-workspace__turn' ).nth( 1 );
			await expect( second ).toContainText( 'And forty more' );
			await settleScroll( page );

			// At the bottom, the new turn is followed.
			expect(
				await distanceFromBottom( transcript )
			).toBeLessThanOrEqual( 48 );

			await transcript.evaluate( ( node ) => {
				node.scrollTop = 0;
			} );
			await settleScroll( page );

			await turns.release();

			await expect( second ).toContainText( LONG_REPLY_END, {
				timeout: 30000,
			} );
			await expect(
				page.locator( '.ai-workspace__progress' )
			).toHaveCount( 0 );
			await settleScroll( page );

			expect(
				await transcript.evaluate( ( node ) => node.scrollTop )
			).toBeLessThanOrEqual( 1 );
		} );
	} );
} );
