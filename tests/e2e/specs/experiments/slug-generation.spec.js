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

const LONG_CONTENT =
	'Artificial intelligence is rapidly changing how content is created, edited, and published across the web today. Writers increasingly rely on automated tools to draft outlines, summarize research, and suggest improvements to their work. These systems analyze large amounts of text and surface patterns that would take a human many hours to find on their own. As the technology matures, editors are learning to combine their own judgment with machine generated suggestions to produce stronger results. This paragraph exists only to provide enough characters for the slug generation experiment to run, because the feature now requires a reasonable amount of content before it will offer to generate slug suggestions for the post.';

/**
 * Opens the permalink popover in the post settings sidebar.
 *
 * Ensures the document sidebar is visible, then clicks the URL / permalink
 * section to reveal the popover where the "Generate Slug" button is injected.
 *
 * @param {Object} editor The editor fixture from the test context.
 * @param {Object} page   The Playwright page object.
 */
const openPermalinkPopover = async ( editor, page ) => {
	// Ensure the sidebar is visible.
	await editor.openDocumentSettingsSidebar();

	const slugHeading = page.getByRole( 'heading', {
		name: 'Slug',
		exact: true,
	} );

	// Only open the popover if its heading is not already visible.
	if ( ! ( await slugHeading.isVisible() ) ) {
		const linkButton = page.getByRole( 'button', {
			name: /^(Change (link|slug):|Edit Slug$)/i,
		} );
		await expect( linkButton ).toBeVisible( { timeout: 10000 } );
		await linkButton.click();
	}

	await expect( slugHeading ).toBeVisible( { timeout: 10000 } );
};

/**
 * Reads the slug of the post being edited, decoded as the editor shows it.
 *
 * @param {Object} page The Playwright page object.
 * @return {Promise<string>} The edited slug.
 */
const getEditedSlug = ( page ) =>
	page.evaluate( () =>
		window.wp.url.safeDecodeURIComponent(
			window.wp.data.select( 'core/editor' ).getEditedPostSlug()
		)
	);

test.describe( 'Slug Generation Experiment', () => {
	test( 'Can generate, edit and apply slugs from the permalink popover', async ( {
		admin,
		editor,
		page,
	} ) => {
		await test.step( 'Can use slug generation from the permalink popover', async () => {
			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// Create a new post with sufficient content.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Slug Generation',
				content: LONG_CONTENT,
			} );

			// Save the post so a permalink / slug section is generated.
			await editor.saveDraft();

			// Open the permalink popover.
			await openPermalinkPopover( editor, page );

			// Ensure the "Generate Slug" or "Regenerate Slug" button is visible.
			const generateButton = page.getByRole( 'button', {
				name: /Generate Slug|Regenerate Slug/i,
			} );
			await expect( generateButton.first() ).toBeVisible( {
				timeout: 10000,
			} );
			await expect( generateButton.first() ).toBeEnabled();

			// Click the Generate Slug button.
			await generateButton.first().click();

			// The slug generation modal should appear.
			const modal = page.getByRole( 'dialog', {
				name: 'Slug suggestions',
			} );
			await expect( modal ).toBeVisible( { timeout: 10000 } );

			// Wait for suggestions to load (the spinner should disappear).
			await expect(
				modal.getByText( 'Generating suggestions…' )
			).not.toBeVisible( { timeout: 15000 } );

			// Verify suggestion buttons are rendered.
			await expect( modal.getByText( 'Suggested Slugs' ) ).toBeVisible();

			// Verify the "Selected slug" text control is pre-filled with the first suggestion.
			const selectedSlugInput = modal.getByLabel( 'Selected slug' );
			await expect( selectedSlugInput ).toBeVisible();
			await expect( selectedSlugInput ).not.toHaveValue( '' );

			// Focus should move to Apply once suggestions land, rather than being
			// dropped to the document body when the loading state is replaced.
			const applyButton = modal.getByRole( 'button', { name: 'Apply' } );
			await expect( applyButton ).toBeFocused();

			// Click Apply to insert the generated slug.
			await applyButton.click();

			// Ensure the modal closes.
			await expect( modal ).not.toBeVisible();

			// Save the post.
			await editor.saveDraft();
		} );

		await test.step( 'Generate Slug button is disabled when there is not enough content', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// Create a new post with content well below the minimum length.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Slug Too Short',
				content: 'Too short.',
			} );

			// Save the post.
			await editor.saveDraft();

			// Open the permalink popover.
			await openPermalinkPopover( editor, page );

			// The Generate/Regenerate Slug button should be visible but disabled.
			const generateButton = page.getByRole( 'button', {
				name: /Generate Slug|Regenerate Slug|Slug suggestions will be available/i,
			} );
			await expect( generateButton.first() ).toBeVisible( {
				timeout: 10000,
			} );
			await expect( generateButton.first() ).toBeDisabled();
		} );

		await test.step( 'Apply is blocked with an explanation when the edited slug cannot become a slug', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// Create a new post with sufficient content.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Slug Invalid Input',
				content: LONG_CONTENT,
			} );

			// Save the post so a permalink / slug section is generated.
			await editor.saveDraft();

			// Open the permalink popover and the suggestions modal.
			await openPermalinkPopover( editor, page );
			await page
				.getByRole( 'button', {
					name: /Generate Slug|Regenerate Slug/i,
				} )
				.first()
				.click();

			const modal = page.getByRole( 'dialog', {
				name: 'Slug suggestions',
			} );
			await expect( modal ).toBeVisible( { timeout: 10000 } );

			// Wait for suggestions to load.
			const selectedSlugInput = modal.getByLabel( 'Selected slug' );
			await expect( selectedSlugInput ).not.toHaveValue( '', {
				timeout: 15000,
			} );

			// Edit the slug to text that normalizes to an empty slug.
			await selectedSlugInput.fill( '!!!' );

			// Apply must be blocked, with an explanation.
			const applyButton = modal.getByRole( 'button', { name: 'Apply' } );
			await expect( applyButton ).toBeDisabled();
			await expect(
				modal.getByText( 'This text cannot be used as a slug.' )
			).toBeVisible();

			// Even if the disabled state is bypassed, nothing may be applied and
			// the modal may not close as if something had been.
			await applyButton.click( { force: true } );
			await expect( modal ).toBeVisible();

			// The post slug must be untouched by the whole exercise.
			await modal.getByRole( 'button', { name: 'Close' } ).click();
			await openPermalinkPopover( editor, page );
			await expect.poll( () => getEditedSlug( page ) ).not.toMatch( /!/ );
		} );

		await test.step( 'An edited slug is normalized when applied from the modal', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// Create a new post with sufficient content.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Slug Normalized Input',
				content: LONG_CONTENT,
			} );

			// Save the post so a permalink / slug section is generated.
			await editor.saveDraft();

			// Open the permalink popover and the suggestions modal.
			await openPermalinkPopover( editor, page );
			await page
				.getByRole( 'button', {
					name: /Generate Slug|Regenerate Slug/i,
				} )
				.first()
				.click();

			const modal = page.getByRole( 'dialog', {
				name: 'Slug suggestions',
			} );
			await expect( modal ).toBeVisible( { timeout: 10000 } );

			// Wait for suggestions to load.
			const selectedSlugInput = modal.getByLabel( 'Selected slug' );
			await expect( selectedSlugInput ).not.toHaveValue( '', {
				timeout: 15000,
			} );

			// Edit the slug to text that needs normalizing, and verify the
			// normalized form is announced before applying.
			await selectedSlugInput.fill( 'My Custom Slug' );
			await expect(
				modal.getByText( /Will be applied as/ )
			).toBeVisible();

			// Apply and verify the normalized slug ended up on the post.
			await modal.getByRole( 'button', { name: 'Apply' } ).click();
			await expect( modal ).not.toBeVisible();

			await openPermalinkPopover( editor, page );
			await expect
				.poll( () => getEditedSlug( page ) )
				.toMatch( /my-custom-slug/ );
		} );

		await test.step( 'Pre-publish panel shows Applied after applying an edited slug', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// Create a new post with sufficient content.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Slug Prepublish Panel',
				content: LONG_CONTENT,
			} );

			// Save the post, then open the pre-publish panel.
			await editor.saveDraft();
			await page
				.getByRole( 'button', { name: 'Publish', exact: true } )
				.first()
				.click();

			// Expand the Suggest Slugs panel and generate suggestions.
			await page
				.getByRole( 'button', { name: /Suggest Slugs/i } )
				.click();
			await page
				.getByRole( 'button', { name: 'Generate Suggestions' } )
				.click();

			// Wait for suggestions to load. Scope all queries to the panel so
			// other sidebar buttons can never make the locators ambiguous.
			const panel = page.getByRole( 'region', {
				name: 'Editor publish',
				exact: true,
			} );
			const customizeInput = panel.getByLabel( 'Customize slug' );
			await expect( customizeInput ).toBeVisible( { timeout: 15000 } );

			// Input that cannot become a slug blocks Apply with an explanation.
			await customizeInput.fill( '!!!' );
			await expect(
				panel.getByRole( 'button', { name: 'Apply', exact: true } )
			).toBeDisabled();
			await expect(
				panel.getByText( 'This text cannot be used as a slug.' )
			).toBeVisible();

			// Apply an edited slug that needs normalizing.
			await customizeInput.fill( 'My Custom Slug' );
			await panel
				.getByRole( 'button', { name: 'Apply', exact: true } )
				.click();

			// The button must reflect that the normalized slug is now applied,
			// rather than staying on an enabled "Apply" forever.
			const appliedButton = panel.getByRole( 'button', {
				name: 'Applied',
				exact: true,
			} );
			await expect( appliedButton ).toBeVisible();
			await expect( appliedButton ).toBeDisabled();

			// And the normalized form is what ended up on the post.
			await expect( panel.getByText( 'my-custom-slug' ) ).toBeVisible();
		} );

		await test.step( 'Non-Latin slug suggestions are shown and applied as written', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );

			// Enable the Slug Generation Experiment.
			await enableExperiment( admin, page, 'Slug Generation' );

			// The e2e mock returns Cyrillic and Japanese suggestions for this title.
			await admin.createNewPost( {
				postType: 'post',
				title: 'Non-Latin slug test',
				content: LONG_CONTENT,
			} );
			await editor.saveDraft();

			await openPermalinkPopover( editor, page );
			await page
				.getByRole( 'button', {
					name: /Generate Slug|Regenerate Slug/i,
				} )
				.first()
				.click();

			const modal = page.getByRole( 'dialog', {
				name: 'Slug suggestions',
			} );
			await expect( modal ).toBeVisible( { timeout: 10000 } );

			// The suggestions are shown as written, not percent-encoded. A number
			// is added when another post already uses the slug.
			const selectedSlugInput = modal.getByLabel( 'Selected slug' );
			await expect( selectedSlugInput ).toHaveValue(
				/^новости-дня(-\d+)?$/,
				{
					timeout: 15000,
				}
			);
			await expect( modal.getByLabel( '今日のニュース' ) ).toBeVisible();
			await expect(
				modal.getByText( /Will be applied as/ )
			).toBeHidden();

			await modal.getByRole( 'button', { name: 'Apply' } ).click();
			await expect( modal ).not.toBeVisible();

			await openPermalinkPopover( editor, page );
			await expect
				.poll( () => getEditedSlug( page ) )
				.toMatch( /^новости-дня(-\d+)?$/ );

			// After saving, the slug comes back percent-encoded from the REST API.
			// The pre-publish panel shows it as written and marks it as applied.
			await editor.saveDraft();
			await page
				.getByRole( 'button', { name: 'Publish', exact: true } )
				.first()
				.click();
			await page
				.getByRole( 'button', { name: /Suggest Slugs/i } )
				.click();

			const panel = page.getByRole( 'region', {
				name: 'Editor publish',
				exact: true,
			} );
			await expect(
				panel.getByText( /^новости-дня(-\d+)?$/ )
			).toBeVisible();

			await page
				.getByRole( 'button', { name: 'Generate Suggestions' } )
				.click();
			const appliedButton = panel.getByRole( 'button', {
				name: 'Applied',
				exact: true,
			} );
			await expect( appliedButton ).toBeVisible( { timeout: 15000 } );
			await expect( appliedButton ).toBeDisabled();
		} );
	} );

	test( 'Ensure the Slug Generation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Slug Generation Experiment.
		await disableExperiment( admin, page, 'Slug Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Slug Generation Experiment Disabled',
			content: LONG_CONTENT,
		} );

		// Save the post.
		await editor.saveDraft();

		// Open the permalink popover.
		await openPermalinkPopover( editor, page );

		// The slug generation button should not be present.
		await expect(
			page.getByRole( 'button', {
				name: /^(Generate|Regenerate) Slug$/i,
			} )
		).not.toBeVisible();
	} );
} );
