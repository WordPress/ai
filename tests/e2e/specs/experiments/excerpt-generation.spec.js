/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	disableExperiment,
	enableExperiment,
} = require( '../../utils/helpers' );

// Long enough (>250 characters) to satisfy the excerpt generation minimum content length.
const LONG_CONTENT =
	'Artificial intelligence is rapidly changing how content is created, edited, and published across the web today. Writers increasingly rely on automated tools to draft outlines, summarize research, and suggest improvements to their work. These systems analyze large amounts of text and surface patterns that would take a human many hours to find on their own. As the technology matures, editors are learning to combine their own judgment with machine generated suggestions to produce stronger results. This paragraph exists only to provide enough characters for the excerpt generation experiment to run, because the feature now requires a reasonable amount of content before it will offer to generate a brand new excerpt for the post.';

// The excerpt popover opens from the "Add an excerpt" toggle of the legacy
// excerpt panel (WordPress < 7.2) or from the "Edit Excerpt" button of the
// excerpt field (WordPress 7.2+), and its textarea is labeled accordingly.
const EXCERPT_POPOVER_TOGGLE = /Add an excerpt|Edit Excerpt/i;
const EXCERPT_TEXTBOX = /Write an excerpt \(optional\)|^Excerpt$/;

test.describe( 'Excerpt Generation Experiment', () => {
	test( 'Can generate an excerpt, and keeps it when generation fails or content is short', async ( {
		admin,
		editor,
		page,
	} ) => {
		await test.step( 'Can use the Excerpt Generation Experiment', async () => {
			// Enable the Excerpt Generation Experiment.
			await enableExperiment( admin, page, 'Excerpt Generation' );

			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Excerpt Generation Experiment',
				content: LONG_CONTENT,
			} );

			// Save the post.
			await editor.saveDraft();

			// Ensure the sidebar is visible.
			await editor.openDocumentSettingsSidebar();

			// Ensure the generate excerpt inline button exists.
			await expect(
				page.getByRole( 'button', { name: 'Generate excerpt' } ).first()
			).toBeVisible();

			// Open the excerpt popover.
			await page
				.getByRole( 'button', { name: EXCERPT_POPOVER_TOGGLE } )
				.click();

			// Ensure the generate excerpt button shows in the modal.
			await expect(
				page.getByRole( 'button', { name: 'Generate excerpt' } ).last()
			).toBeVisible();

			// Click the generate excerpt button.
			await page
				.getByRole( 'button', { name: 'Generate excerpt' } )
				.last()
				.click();

			// Ensure the excerpt is updated.
			await expect(
				page.getByRole( 'textbox', { name: EXCERPT_TEXTBOX } )
			).toHaveValue(
				'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure'
			);

			// Ensure the excerpt button text is updated.
			await expect(
				page
					.getByRole( 'button', { name: 'Regenerate excerpt' } )
					.last()
			).toBeVisible();

			// Delete the excerpt.
			await page
				.getByRole( 'textbox', { name: EXCERPT_TEXTBOX } )
				.fill( '' );

			// Close the modal.
			await page
				.getByRole( 'button', { name: 'Close', exact: true } )
				.click();

			// Click the generate excerpt inline button.
			await page
				.getByRole( 'button', { name: 'Generate excerpt' } )
				.first()
				.click();

			// Ensure the excerpt is updated.
			await expect(
				page.getByText(
					'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure'
				)
			).toBeVisible();

			// On the WordPress 7.2 inspector, clicking the excerpt itself opens the
			// popover, as it does for core's excerpt summary. The click lands on
			// the panel's edit button stretched over the row, so it is forced.
			const editExcerpt = page.getByRole( 'button', {
				name: 'Edit Excerpt',
				exact: true,
			} );
			if ( await editExcerpt.isVisible() ) {
				await page
					.getByText(
						'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure',
						{ exact: true }
					)
					.click( { force: true } );
				await expect(
					page.getByRole( 'textbox', { name: EXCERPT_TEXTBOX } )
				).toBeVisible();
				await page
					.getByRole( 'button', { name: 'Close', exact: true } )
					.click();
			}

			// Save the post.
			await editor.saveDraft();
		} );

		await test.step( 'Keeps the excerpt and shows an error when no excerpt is generated', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			await enableExperiment( admin, page, 'Excerpt Generation' );

			await page.route( /excerpt-generation(\/|%2F)run/, ( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( '' ),
				} )
			);

			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Excerpt Generation Empty Response',
				content: LONG_CONTENT,
				excerpt: 'Hand written',
			} );

			await editor.openDocumentSettingsSidebar();

			const getExcerpt = () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/editor' )
						.getEditedPostAttribute( 'excerpt' )
				);

			expect( await getExcerpt() ).toBe( 'Hand written' );

			await page
				.getByRole( 'button', { name: 'Regenerate excerpt' } )
				.first()
				.click();

			await expect(
				page
					.getByRole( 'region', { name: 'Editor content' } )
					.getByText( 'No excerpt suggestion was generated.' )
			).toBeVisible();

			expect( await getExcerpt() ).toBe( 'Hand written' );
		} );

		await test.step( 'Generate excerpt button is disabled when there is not enough content', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Excerpt Generation Experiment.
			await enableExperiment( admin, page, 'Excerpt Generation' );

			// Create a new post with content well below the minimum length.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Excerpt Generation Minimum Length',
				content: 'Too short.',
			} );

			// Ensure the sidebar is visible.
			await editor.openDocumentSettingsSidebar();

			const inlineButton = page
				.getByRole( 'button', {
					name: /Excerpt generation will be available when the post content has at least/i,
				} )
				.first();
			await expect( inlineButton ).toBeVisible();
			await expect( inlineButton ).toBeDisabled();

			// The panel button inside the excerpt popover is also disabled.
			await page
				.getByRole( 'button', { name: EXCERPT_POPOVER_TOGGLE } )
				.click();
			await expect(
				page
					.getByRole( 'button', {
						name: /Excerpt generation will be available when the post content has at least/i,
					} )
					.last()
			).toBeDisabled();
		} );
	} );

	test( 'Ensure the Excerpt Generation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Excerpt Generation Experiment.
		await disableExperiment( admin, page, 'Excerpt Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Excerpt Generation Experiment Disabled',
			content:
				'This is some test content for the Excerpt Generation Experiment.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Ensure the generate excerpt inline button doesn't exist.
		await expect(
			page.getByRole( 'button', { name: 'Generate excerpt' } ).first()
		).not.toBeVisible();

		// Open the excerpt popover.
		await page
			.getByRole( 'button', { name: EXCERPT_POPOVER_TOGGLE } )
			.click();

		// Ensure the generate excerpt button doesn't show in the modal.
		await expect(
			page.getByRole( 'button', { name: 'Generate excerpt' } ).last()
		).not.toBeVisible();
	} );
} );
