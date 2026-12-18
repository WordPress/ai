/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	enableAdvancedSettings,
	enableExperiment,
	disableExperiment,
	setMinContentLength,
	visitSettingsPage,
} = require( '../../utils/helpers' );

/**
 * Picks a target language in the translation modal's combobox.
 *
 * @param {import('@playwright/test').Page} page The page object.
 * @param {string}                          name The language name.
 */
const selectLanguage = async ( page, name ) => {
	await page.getByRole( 'combobox', { name: 'Translate to' } ).click();
	await page.getByRole( 'option', { name, exact: true } ).click();
};

const MOCKED_RESPONSE =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

test.describe( 'Content Translation Experiment', () => {
	test( 'Can enable the content translation experiment', async ( {
		admin,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );
	} );

	test( 'Can use the Content Translation Experiment', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Experiment',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This is some test content for the Content Translation Experiment. It needs to have enough words to meet the minimum content length requirement for translation to be enabled. The translation feature requires a substantial amount of text before it will allow the user to generate a translation of the post content. This ensures that the generated translation is meaningful and provides value to readers who want to read the post content in a different language. Adding more words here to make sure we exceed the minimum threshold that is configured for this experiment in the plugin settings and server side filters.',
			},
		} );

		// Save the post.
		await editor.saveDraft();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Switch to the Post tab (if not already on it).
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		// Ensure the Generate Translation button exists, is visible, and has the correct text.
		const generateButton = page.getByRole( 'button', {
			name: 'Generate Translation',
		} );

		await expect( generateButton ).toBeVisible();

		// Initiate the translation process.
		await generateButton.click();

		// Fill up the modal with the required information.
		await selectLanguage( page, 'French' );

		await page.getByLabel( 'Also translate the title' ).check();

		// Click the Translate button.
		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// Ensure the generated translation is replaced at both the post title, and the first paragraph.
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Add title' } )
		).toHaveText( MOCKED_RESPONSE );

		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.first()
		).toHaveText( MOCKED_RESPONSE );

		// Save the post.
		await editor.saveDraft();
	} );

	test( 'Can add, reorder, translate into, and reset languages', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await enableExperiment( admin, page, 'Content Translation' );

		try {
			await visitSettingsPage( admin );
			await enableAdvancedSettings( page );

			const field = page.getByRole( 'group', {
				name: 'Available Languages',
			} );
			const rows = field.getByRole( 'listitem' );
			const saveSettings = async () => {
				await page
					.getByRole( 'button', {
						name: /Save Content Translation/,
					} )
					.click();
				await expect(
					page.getByTestId( 'snackbar' ).filter( {
						hasText: /Content Translation settings saved\./,
					} )
				).toBeVisible();
			};

			// Default languages are listed and can be removed.
			await expect( rows ).toHaveCount( 8 );
			await expect(
				field.getByRole( 'button', { name: 'Remove French' } )
			).toBeVisible();

			// Languages already in the list cannot be re-added.
			await field.getByLabel( 'Language name' ).fill( 'Another French' );
			await field.getByLabel( 'Language code' ).fill( 'fr' );
			await field.getByRole( 'button', { name: 'Add language' } ).click();
			await expect(
				field.getByText( 'The language code "fr" is already in use.' )
			).toBeVisible();

			await field.getByLabel( 'Language name' ).fill( 'Marathi' );
			await field.getByLabel( 'Language code' ).fill( 'mr' );
			await field.getByRole( 'button', { name: 'Add language' } ).click();
			await expect( rows.last() ).toContainText( 'Marathi' );

			// Reorder with the move buttons and by dragging.
			await field
				.getByRole( 'button', { name: 'Move Marathi up' } )
				.click();
			await expect( rows.nth( 7 ) ).toContainText( 'Marathi' );
			await rows.nth( 7 ).dragTo( rows.first() );
			await expect( rows.first() ).toContainText( 'Marathi' );

			await field
				.getByRole( 'button', { name: 'Remove Arabic' } )
				.click();
			await expect( rows ).toHaveCount( 8 );
			await saveSettings();

			await admin.createNewPost( {
				postType: 'post',
				title: 'Test Content Translation Custom Language',
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: {
					content:
						'This is some test content for translating into a custom language.',
				},
			} );

			await editor.saveDraft();
			await editor.openDocumentSettingsSidebar();
			await page.getByRole( 'tab', { name: 'Post' } ).click();

			await page
				.getByRole( 'button', { name: 'Generate Translation' } )
				.click();

			// Admins get a link to manage the languages.
			await expect(
				page.getByRole( 'link', { name: /Settings → AI/ } )
			).toHaveAttribute(
				'href',
				/options-general\.php\?page=ai-wp-admin/
			);

			// The first language is preselected and removed ones are gone.
			const picker = page.getByRole( 'combobox', {
				name: 'Translate to',
			} );
			await expect( picker ).toHaveText( 'Marathi' );
			await picker.click();
			await expect(
				page.getByRole( 'option', { name: 'Hindi' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'option', { name: 'Arabic' } )
			).toHaveCount( 0 );
			await page.getByRole( 'option', { name: 'Marathi' } ).click();
			await page.getByRole( 'button', { name: 'Translate' } ).click();

			await expect(
				editor.canvas
					.getByRole( 'document', { name: 'Block: Paragraph' } )
					.first()
			).toHaveText( MOCKED_RESPONSE );

			await editor.saveDraft();

			// Resetting restores the default languages.
			await visitSettingsPage( admin );
			await field
				.getByRole( 'button', { name: 'Reset to default languages' } )
				.click();
			await expect( rows.first() ).toContainText( 'Arabic' );
			await expect(
				field.getByRole( 'button', { name: 'Remove Marathi' } )
			).toHaveCount( 0 );
			await saveSettings();
		} finally {
			await requestUtils.rest( {
				path: '/wp/v2/settings',
				method: 'POST',
				data: {
					'wpai_feature_content-translation_field_languages': [],
				},
			} );
		}
	} );

	test( 'Ensure the Content Translation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Content Translation Experiment.
		await disableExperiment( admin, page, 'Content Translation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Experiment Disabled',
			content:
				'This is some test content for the Content Translation Experiment.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Ensure the Generate Translation button doesn't exist.
		await expect(
			page.getByRole( 'button', { name: 'Generate Translation' } )
		).toHaveCount( 0 );
	} );

	test( 'Shows an error when the post has no translatable blocks', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation No Translatable Blocks',
		} );

		// A Code block carries enough characters to pass the post-level minimum
		// but is excluded from translation because it holds source code.
		await editor.insertBlock( {
			name: 'core/code',
			attributes: {
				content:
					'const translate = ( content ) => content; // Not a translatable block type.',
			},
		} );

		await editor.saveDraft();

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		const generateButton = page.getByRole( 'button', {
			name: 'Generate Translation',
		} );

		// The post-level content check passes, so the button is available.
		await expect( generateButton ).toBeEnabled();
		await generateButton.click();

		await selectLanguage( page, 'French' );

		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// The translation should report that there was nothing to translate.
		await expect(
			page
				.getByRole( 'main' )
				.getByText( 'No translatable content found in the post.', {
					exact: true,
				} )
		).toBeVisible();
	} );

	test( 'Translates every rich text attribute of core blocks', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Rich Text Attributes',
		} );

		const text =
			'This text is long enough to meet the minimum content length required for translation.';

		await editor.insertBlock( {
			name: 'core/list',
			innerBlocks: [
				{ name: 'core/list-item', attributes: { content: text } },
			],
		} );

		await editor.insertBlock( {
			name: 'core/pullquote',
			attributes: { value: text, citation: text },
		} );

		await editor.insertBlock( {
			name: 'core/buttons',
			innerBlocks: [ { name: 'core/button', attributes: { text } } ],
		} );

		await editor.insertBlock( {
			name: 'core/table',
			attributes: {
				body: [
					{
						cells: [
							{ content: text, tag: 'td' },
							{ content: text, tag: 'td' },
						],
					},
				],
				caption: text,
			},
		} );

		await editor.saveDraft();

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		await page
			.getByRole( 'button', { name: 'Generate Translation' } )
			.click();

		await selectLanguage( page, 'French' );

		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// Each rich text attribute is translated on its own, including
		// secondary attributes (citation, caption) and nested table cells.
		await expect
			.poll( () => editor.getBlocks() )
			.toMatchObject( [
				{
					name: 'core/list',
					innerBlocks: [
						{ attributes: { content: MOCKED_RESPONSE } },
					],
				},
				{
					name: 'core/pullquote',
					attributes: {
						value: MOCKED_RESPONSE,
						citation: MOCKED_RESPONSE,
					},
				},
				{
					name: 'core/buttons',
					innerBlocks: [ { attributes: { text: MOCKED_RESPONSE } } ],
				},
				{
					name: 'core/table',
					attributes: {
						body: [
							{
								cells: [
									{ content: MOCKED_RESPONSE },
									{ content: MOCKED_RESPONSE },
								],
							},
						],
						caption: MOCKED_RESPONSE,
					},
				},
			] );
	} );

	test( 'Shows a retry button when the translation fails', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Retry Button',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph is comfortably longer than the minimum content length required for translation, so it should be translated and replaced with the generated content.',
			},
		} );

		await editor.saveDraft();

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		await page
			.getByRole( 'button', { name: 'Generate Translation' } )
			.click();

		await selectLanguage( page, 'French' );

		// Mock the translation failure by returning a 500 error.
		await page.route(
			( url ) =>
				url.href.includes( 'wp-abilities' ) &&
				url.href.includes( 'content-translation' ),
			async ( route ) => {
				await route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'translation_failed',
						message: 'Simulated translation failure',
						data: { status: 500 },
					} ),
				} );
			},
			{ times: 1 }
		);

		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// Ensure the retry button is visible and clickable.
		const retryButton = page.getByRole( 'button', {
			name: 'Retry failed translation',
		} );

		await expect( retryButton ).toBeVisible();
		await retryButton.click();

		// The retry reaches the normal E2E mock and applies its successful response.
		await expect(
			editor.canvas.getByRole( 'document', {
				name: 'Block: Paragraph',
			} )
		).toHaveText( MOCKED_RESPONSE );
	} );
} );

test.describe( 'Content Translation Experiment with a raised minimum content length', () => {
	// The default minimum is a single character, so raise it to exercise the
	// too-short handling sites get when filtering `wpai_min_content_length`.
	test.beforeEach( async ( { requestUtils } ) => {
		await setMinContentLength( requestUtils, 'content-translation', 5 );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setMinContentLength( requestUtils, 'content-translation' );
	} );

	test( 'Translation button is disabled when content is shorter than the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		// Create a new post with content shorter than the minimum length.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Short Content',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: 'A',
			},
		} );

		// Save the post.
		await editor.saveDraft();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Switch to the Post tab (if not already on it).
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		// Ensure the Generate Translation button is visible but disabled.
		const generateButton = page.getByRole( 'button', {
			name: 'Generate Translation',
		} );
		await expect( generateButton ).toBeVisible();
		await expect( generateButton ).toBeDisabled();
	} );

	test( 'Translate title is disabled when the title is shorter than the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		// Create a new post with a title shorter than the minimum length.
		await admin.createNewPost( {
			postType: 'post',
			title: 'A',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This is some test content for the Content Translation Experiment.',
			},
		} );

		// Save the post.
		await editor.saveDraft();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Switch to the Post tab (if not already on it).
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		// Open the translation modal.
		await page
			.getByRole( 'button', { name: 'Generate Translation' } )
			.click();

		// Ensure the title translation option is visible but disabled.
		const titleTranslationCheckbox = page.getByRole( 'checkbox', {
			name: 'Also translate the title',
		} );

		await expect( titleTranslationCheckbox ).toBeVisible();
		await expect( titleTranslationCheckbox ).toBeDisabled();

		// Close the modal.
		await page.getByRole( 'button', { name: 'Cancel' } ).click();

		// Lengthen the title.
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add title' } )
			.fill( 'Longer Title' );

		// Open the translation modal again.
		await page
			.getByRole( 'button', { name: 'Generate Translation' } )
			.click();

		// Ensure the title translation option is visible and enabled.
		await expect( titleTranslationCheckbox ).toBeVisible();
		await expect( titleTranslationCheckbox ).toBeEnabled();
	} );

	test( 'Skips blocks that are shorter than the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Skips Short Blocks',
		} );

		// A block long enough to translate.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph is comfortably longer than the minimum content length required for translation, so it should be translated and replaced with the generated content.',
			},
		} );

		// A block below the minimum content length, which should be skipped
		// client-side rather than sent and reported as a failure.
		await editor.insertBlock( {
			name: 'core/heading',
			attributes: {
				content: 'FAQ',
			},
		} );

		await editor.saveDraft();

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		await page
			.getByRole( 'button', { name: 'Generate Translation' } )
			.click();

		await selectLanguage( page, 'French' );

		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// The long paragraph is translated.
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.first()
		).toHaveText( MOCKED_RESPONSE );

		// The short heading is left untouched.
		await expect(
			editor.canvas.getByRole( 'document', { name: 'Block: Heading' } )
		).toHaveText( 'FAQ' );

		// The skip is reported as a skip, not as a failure.
		const notice = page.getByRole( 'main' ).getByText( /Skipped 1 block/ );
		await expect( notice ).toBeVisible();
		await expect( notice ).not.toContainText( 'Failed to translate' );
	} );
} );

test.describe( 'Content Translation Experiment in Template Mode', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activateTheme( 'twentytwentyfive' );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		// "Show template" persists the rendering mode in user preferences.
		// Reset before each test so it starts in post-only mode regardless
		// of state leaked from previous tests or test files in the shard.
		await requestUtils.resetPreferences();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.activateTheme( 'twentytwentyone' );
		await requestUtils.resetPreferences();
	} );

	test( 'Can translate content in template mode', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Content Translation Experiment.
		await enableExperiment( admin, page, 'Content Translation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Content Translation Experiment in Template Mode',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph is comfortably longer than the minimum content length required for translation, so it should be translated and replaced with the generated content.',
			},
		} );

		// Enable the template mode.
		await page.getByRole( 'button', { name: 'View', exact: true } ).click();
		await page
			.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
			.click();

		// Ensure the sidebar is visible and on the Post tab.
		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		// Ensure the Generate Translation button exists, is visible, and has the correct text.
		const generateButton = page.getByRole( 'button', {
			name: 'Generate Translation',
		} );
		await expect( generateButton ).toBeEnabled();

		// Click the Generate Translation button.
		await generateButton.click();

		// Fill up the modal with the required information.
		await selectLanguage( page, 'French' );

		await page.getByLabel( 'Also translate the title' ).check();

		// Click the Translate button.
		await page.getByRole( 'button', { name: 'Translate' } ).click();

		// Ensure the generated translation is replaced at both the post title, and the first paragraph.
		// In template mode, the template's Query Loop also renders read-only
		// post titles, so target only the editable title of the current post.
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Title' } )
				.and( editor.canvas.locator( '[contenteditable="true"]' ) )
		).toHaveText( MOCKED_RESPONSE );

		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Content' } )
				.getByLabel( 'Block: Paragraph' )
				.first()
		).toHaveText( MOCKED_RESPONSE );
	} );
} );
