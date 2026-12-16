/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import { enableExperiment } from '../../utils/helpers';

const EXPERIMENT_LABEL = 'Content Gap Suggestions';
const SUGGESTION_TITLE = "How to Start a Vegetable Garden: A Beginner's Guide";

test.describe( 'Content Gap Suggestions Experiment', () => {
	test.beforeEach( async ( { admin, page } ) => {
		// Enable the Content Gap Suggestions Experiment.
		await enableExperiment( admin, page, EXPERIMENT_LABEL );
	} );

	test( 'Generates, explains, dismisses and drafts content gap suggestions', async ( {
		admin,
		editor,
		page,
	} ) => {
		await test.step( 'Shows the Content Opportunities widget on the dashboard', async () => {
			await admin.visitAdminPage( 'index.php' );

			await expect(
				page.getByRole( 'heading', { name: 'Content Opportunities' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Generate suggestions' } )
			).toBeVisible();
		} );

		await test.step( 'Generates a suggestion from search pattern data', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			await expect( page.getByText( SUGGESTION_TITLE ) ).toBeVisible( {
				timeout: 15000,
			} );
			await expect(
				page.getByRole( 'button', { name: 'Create draft' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Dismiss' } )
			).toBeVisible();
		} );

		await test.step( 'Keeps percentages in the suggested outline', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			// The mocked outline contains "- Mix %20 compost into your soil".
			await expect(
				page
					.getByRole( 'listitem' )
					.filter( {
						has: page.getByText( SUGGESTION_TITLE, {
							exact: true,
						} ),
					} )
					.getByText( 'Mix %20 compost into your soil' )
			).toBeVisible( {
				timeout: 15000,
			} );
		} );

		await test.step( 'Shows the error message when generation fails', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await page.route( /content-gap-suggestions(\/|%2F)run/, ( route ) =>
				route.fulfill( {
					status: 400,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'no_stats_provider',
						message: 'No connected analytics plugin was found.',
					} ),
				} )
			);

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			await expect(
				page
					.getByRole( 'main' )
					.getByText( 'No connected analytics plugin was found.' )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Try again' } )
			).toBeVisible();
		} );

		await test.step( 'Explains why there are no suggestions', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await page.route( /content-gap-suggestions(\/|%2F)run/, ( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						suggestions: [],
						message:
							'The analytics provider did not report any search terms for the last 30 days, so there is nothing to base suggestions on yet.',
					} ),
				} )
			);

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			await expect(
				page
					.getByRole( 'main' )
					.getByText( 'did not report any search terms' )
			).toBeVisible();
			await expect(
				page.getByText( 'No content opportunities found right now' )
			).toBeHidden();
		} );

		await test.step( 'Dismissing a suggestion removes it from the list', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			await expect( page.getByText( SUGGESTION_TITLE ) ).toBeVisible( {
				timeout: 15000,
			} );

			await page.getByRole( 'button', { name: 'Dismiss' } ).click();

			await expect( page.getByText( SUGGESTION_TITLE ) ).toBeHidden();
		} );

		await test.step( 'Create draft opens a new draft post in the editor, never publishing it', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.visitAdminPage( 'index.php' );

			await page
				.getByRole( 'button', { name: 'Generate suggestions' } )
				.click();

			await expect( page.getByText( SUGGESTION_TITLE ) ).toBeVisible( {
				timeout: 15000,
			} );

			await Promise.all( [
				page.waitForURL( /action=edit/ ),
				page.getByRole( 'button', { name: 'Create draft' } ).click(),
			] );

			// Dismiss the "Welcome to the editor" guide if it appears - it
			// aria-hides the rest of the page (including the Publish button)
			// while open.
			const welcomeGuide = page.getByRole( 'dialog', {
				name: 'Welcome to the editor',
			} );
			await welcomeGuide
				.waitFor( { state: 'visible', timeout: 5000 } )
				.then( () =>
					welcomeGuide
						.getByRole( 'button', { name: 'Close' } )
						.click()
				)
				.catch( () => {} );

			await expect(
				editor.canvas.getByRole( 'textbox', { name: 'Add title' } )
			).toHaveText( SUGGESTION_TITLE );

			// The draft is created directly via the REST API with status: draft,
			// so it must never be published automatically.
			await expect(
				page.getByRole( 'button', { name: 'Publish', exact: true } )
			).toBeVisible( { timeout: 15000 } );
		} );
	} );
} );
