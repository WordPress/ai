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
	'Artificial intelligence is rapidly changing how content is created, edited, and published across the web today. Writers increasingly rely on automated tools to draft outlines, summarize research, and suggest improvements to their work. These systems analyze large amounts of text and surface patterns that would take a human many hours to find on their own. As the technology matures, editors are learning to combine their own judgment with machine generated suggestions to produce stronger results. This paragraph exists only to provide enough characters for the title generation experiment to run, because the feature now requires a reasonable amount of content before it will offer to generate a brand new title for the post.';

/**
 * Toggles the "Show template" option in the editor View menu.
 *
 * @param {Object} page The page object.
 */
async function toggleShowTemplate( page ) {
	await page.getByRole( 'button', { name: 'View', exact: true } ).click();
	await page
		.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
		.click();
	await page.keyboard.press( 'Escape' );
}

test.describe( 'Title Generation Experiment', () => {
	test( 'Can enable the title generation experiment', async ( {
		admin,
		page,
	} ) => {
		// Enable the Title Generation Experiment.
		await enableExperiment( admin, page, 'Title Generation' );
	} );

	test( 'keeps the title aligned with constrained content', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment( admin, page, 'Title Generation' );

		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Title Alignment',
			content: LONG_CONTENT,
		} );

		await editor.saveDraft();
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();

		const toolbar = editor.canvas.getByRole( 'toolbar', {
			name: 'Generate title toolbar',
		} );
		await expect( toolbar ).toBeVisible();
		await expect(
			toolbar.getByRole( 'button', { name: 'Regenerate' } )
		).toBeEnabled();

		await editor.canvas.locator( 'body' ).evaluate( ( body ) => {
			const style = body.ownerDocument.createElement( 'style' );
			style.textContent = `
				.edit-post-visual-editor__post-title-wrapper > .ai-title-toolbar-wrapper {
					max-width: 600px;
					margin-left: 0;
					margin-right: 0;
				}
				.block-editor-block-list__layout.is-root-container p {
					max-width: 600px;
					margin-left: auto;
					margin-right: auto;
				}
			`;
			body.ownerDocument.head.appendChild( style );
		} );

		const getAlignment = async () => {
			const title = await editor.canvas
				.locator( '.editor-post-title__input' )
				.boundingBox();
			const paragraph = await editor.canvas
				.locator(
					'.block-editor-block-list__layout.is-root-container p'
				)
				.first()
				.boundingBox();

			if ( ! title || ! paragraph ) {
				return {
					x: Number.POSITIVE_INFINITY,
					width: Number.POSITIVE_INFINITY,
				};
			}

			return {
				x: Math.abs( title.x - paragraph.x ),
				width: Math.abs( title.width - paragraph.width ),
			};
		};

		await expect
			.poll( async () => ( await getAlignment() ).x )
			.toBeLessThan( 1 );
		await expect
			.poll( async () => ( await getAlignment() ).width )
			.toBeLessThan( 1 );
	} );

	test( 'Can use the Title Generation Experiment with a post with no title', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Title Generation Experiment.
		await enableExperiment( admin, page, 'Title Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: '',
			content: LONG_CONTENT,
		} );

		// Save the post.
		await editor.saveDraft();

		// Click into the title field.
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();

		const generateTitleToolbar = editor.canvas.getByRole( 'toolbar', {
			name: 'Generate title toolbar',
		} );

		// Ensure the title toolbar is visible with "Generate" label.
		await expect(
			generateTitleToolbar.filter( { hasText: 'Generate' } )
		).toBeVisible();

		// Click the Generate button.
		await generateTitleToolbar
			.getByRole( 'button', { name: 'Generate' } )
			.click();

		const modal = page.getByRole( 'dialog', {
			name: 'Title suggestion',
		} );

		// Ensure the title modal is visible.
		await expect( modal ).toBeVisible();

		// Ensure the generated title textarea is visible.
		await expect(
			page.getByRole( 'textbox', { name: 'Generated title' } )
		).toBeVisible();

		// Click Insert to apply the generated title.
		await modal.getByRole( 'button', { name: 'Insert' } ).click();

		// Ensure the title modal is closed.
		await expect( modal ).not.toBeVisible();

		// Ensure the title is updated.
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Add Title' } )
		).toHaveText(
			'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure',
			{ timeout: 10000 }
		);

		// Save the post.
		await editor.saveDraft();
	} );

	test( 'Can use the Title Generation Experiment with a post with a title', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Title Generation Experiment.
		await enableExperiment( admin, page, 'Title Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Title Generation',
			content: LONG_CONTENT,
		} );

		// Save the post.
		await editor.saveDraft();

		// Click into the title field.
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();

		const generateTitleToolbar = editor.canvas.getByRole( 'toolbar', {
			name: 'Generate title toolbar',
		} );

		// Ensure the title toolbar is visible.
		await expect( generateTitleToolbar ).toBeVisible();

		// Click the Regenerate button.
		await generateTitleToolbar
			.getByRole( 'button', { name: 'Regenerate' } )
			.click();

		const modal = page.getByRole( 'dialog', { name: 'Title suggestion' } );

		// Ensure the title modal is visible.
		await expect( modal ).toBeVisible();

		// Ensure the generated title textarea is visible.
		await expect(
			page.getByRole( 'textbox', { name: 'Generated title' } )
		).toBeVisible();

		// Click Insert to apply the generated title.
		await modal.getByRole( 'button', { name: 'Insert' } ).click();

		// Ensure the title modal is closed.
		await expect( modal ).not.toBeVisible();

		// Ensure the title is updated.
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Add Title' } )
		).toHaveText(
			'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure',
			{ timeout: 10000 }
		);

		// Save the post.
		await editor.saveDraft();
	} );

	test( 'Generate button is disabled when there is not enough content', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Title Generation Experiment.
		await enableExperiment( admin, page, 'Title Generation' );

		// Create a new post with content well below the minimum length.
		await admin.createNewPost( {
			postType: 'post',
			title: '',
			content: 'Too short.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Click into the title field to reveal the toolbar.
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();

		const generateTitleToolbar = editor.canvas.getByRole( 'toolbar', {
			name: 'Generate title toolbar',
		} );

		// The toolbar is visible with the "Generate" label.
		await expect( generateTitleToolbar ).toBeVisible();

		await expect(
			generateTitleToolbar
				.getByRole( 'button' )
				.filter( { hasText: 'Generate' } )
		).toBeDisabled();
	} );

	test( 'Ensure the Title Generation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Title Generation Experiment.
		await disableExperiment( admin, page, 'Title Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Title Generation Experiment Disabled',
			content:
				'This is some test content for the Title Generation Experiment.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Click into the title field.
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();

		// Ensure the title toolbar is not there.
		await expect(
			editor.canvas.getByRole( 'toolbar', {
				name: 'Generate title toolbar',
			} )
		).not.toBeVisible();
	} );

	test( 'Can generate title from the Rename modal in the Post tab', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Enable the Title Generation Experiment.
		await enableExperiment( admin, page, 'Title Generation' );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Initial Post Title',
			content: LONG_CONTENT,
		} );

		// Save the post.
		await editor.saveDraft();

		// Open the Settings sidebar and switch to the Post tab if needed.
		await editor.openDocumentSettingsSidebar();

		// Click the Actions dropdown (three dots) in the post summary panel.
		const actionsButton = page
			.getByRole( 'region', { name: 'Editor settings' } )
			.getByRole( 'button', { name: 'Actions' } );
		await actionsButton.click();

		// Click "Rename" from the dropdown menu.
		await page.getByRole( 'menuitem', { name: 'Rename' } ).click();

		// Ensure the Rename modal is visible.
		const renameModal = page.getByRole( 'dialog', { name: 'Rename' } );
		await expect( renameModal ).toBeVisible();

		// Ensure the generate title button is visible right before Cancel.
		const regenerateButton = renameModal.getByRole( 'button', {
			name: 'Generate title',
		} );
		await expect( regenerateButton ).toBeVisible();

		// Click Generate title.
		await regenerateButton.click();

		// Ensure the title textbox in the modal is updated with the generated title.
		const nameInput = renameModal.getByRole( 'textbox', { name: 'Name' } );
		await expect( nameInput ).toHaveValue(
			'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure',
			{ timeout: 10000 }
		);

		// Click Save to commit the rename.
		await renameModal.getByRole( 'button', { name: 'Save' } ).click();

		// Ensure the Rename modal is closed.
		await expect( renameModal ).not.toBeVisible();

		// Ensure the title is updated in the canvas.
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Add Title' } )
		).toHaveText(
			'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure',
			{ timeout: 10000 }
		);
	} );
} );

test.describe( 'Title Generation Experiment in Template Mode', () => {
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

	test( 'Title toolbar is shown again after switching to the Code editor and toggling Show template', async ( {
		admin,
		editor,
		page,
		pageUtils,
	} ) => {
		await enableExperiment( admin, page, 'Title Generation' );

		await admin.createNewPost( {
			postType: 'post',
			title: '',
			content: LONG_CONTENT,
		} );

		await editor.saveDraft();

		const titleInput = editor.canvas.getByRole( 'textbox', {
			name: 'Add Title',
		} );
		const generateTitleToolbar = editor.canvas.getByRole( 'toolbar', {
			name: 'Generate title toolbar',
		} );

		// The toolbar is attached shortly after the editor iframe loads or
		// the title is re-rendered, so retry if the title was clicked before.
		const expectToolbarOnTitleClick = () =>
			expect( async () => {
				await titleInput.click();
				await expect( generateTitleToolbar ).toBeVisible( {
					timeout: 1000,
				} );
			} ).toPass();

		await expectToolbarOnTitleClick();

		await pageUtils.pressKeys( 'secondary+M' );
		await expect(
			page.getByRole( 'button', { name: 'Exit code editor' } )
		).toBeVisible();
		await pageUtils.pressKeys( 'secondary+M' );

		await expectToolbarOnTitleClick();

		await toggleShowTemplate( page );
		await expect( titleInput ).toBeHidden();
		await toggleShowTemplate( page );

		await expectToolbarOnTitleClick();
	} );
} );
