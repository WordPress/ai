/**
 * External dependencies
 */
const path = require( 'path' );

/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	clearCredentials,
	disableExperiment,
	enableExperiment,
	seedCredentials,
} = require( '../../utils/helpers' );

// Path to a test image (1x1 PNG) used for media upload in E2E tests.
const TEST_IMAGE_PATH = path.join( __dirname, '../../../data/sample.png' );

/**
 * Prepares an image block in the editor for testing the Alt Text Generation Experiment.
 * Creates a new post, and inserts an image block with the first image from the Media Library.
 * To be invoked after the experiment is enabled.
 *
 * @param {Object} admin        Admin utilities.
 * @param {Object} editor       Editor utilities.
 * @param {Object} page         Playwright page.
 * @param {Object} requestUtils Playwright request utilities.
 */
const prepareImageBlockInEditor = async (
	admin,
	editor,
	page,
	requestUtils
) => {
	// Upload a test image so we have a URL the editor can load.
	await requestUtils.uploadMedia( TEST_IMAGE_PATH );

	// Create a new post.
	await admin.createNewPost( {
		postType: 'post',
		title: 'Test Alt Text Generation Experiment',
		content:
			'This is some test content for the Alt Text Generation Experiment.',
	} );

	// Save the post.
	await editor.saveDraft();

	// Insert a blank image block.
	await editor.insertBlock( {
		name: 'core/image',
	} );

	// Click the Media Library button in the image block.
	const imageBlock = editor.canvas
		.getByRole( 'document', { name: 'Block: Image', exact: true } )
		.first();
	const mediaLibraryButton = imageBlock
		.getByRole( 'button', { name: 'Media Library' } )
		.first();
	await mediaLibraryButton.click();

	// Click on the first image in the Media Library.
	await page.getByRole( 'checkbox' ).first().click();

	// Click the Select button.
	await page.getByRole( 'button', { name: 'Select', exact: true } ).click();
};

test.describe( 'Alt Text Generation Experiment', () => {
	test( 'Can enable the alt text generation experiment', async ( {
		admin,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );
	} );

	test( 'Can use the Alt Text Generation Experiment in the Media Library', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Go to the Media Library.
		await admin.visitAdminPage( 'upload.php', 'mode=grid' );

		// Click on the first image in the Media Library.
		await page.getByRole( 'checkbox' ).first().click();

		// Ensure the alt text generation button is visible and says Generate
		await expect(
			page.getByRole( 'button', { name: 'Generate' } )
		).toBeVisible();

		// Click the alt text generation button.
		await page.getByRole( 'button', { name: 'Generate' } ).click();

		// Ensure the alt text generation button now says Regenerate
		await expect(
			page.getByRole( 'button', { name: 'Regenerate' } )
		).toBeVisible();

		// Ensure the alt text textarea is visible.
		const altTextarea = page
			.getByRole( 'dialog' )
			.getByLabel( 'Alternative Text', { exact: true } );
		await expect( altTextarea ).toBeVisible();

		// Ensure it has the generated alt text (value from mocked AI response).
		await expect( altTextarea ).toHaveValue(
			/Edit or Delete Your First WordPress Post/
		);
	} );

	test( 'Sends one request per click when the media modal is reused', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await enableExperiment( admin, page, 'Alt Text Generation' );
		const media = await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		let requests = 0;
		await page.route(
			/\/wp-abilities\/v1\/abilities\/ai\/alt-text-generation\/run/,
			async ( route ) => {
				requests++;
				await route.fulfill( {
					json: {
						alt_text: 'Generated alt text',
						is_decorative: false,
					},
				} );
			}
		);

		await admin.createNewPost();

		// Open one modal three times, as the classic editor does for "Set featured image".
		await page.evaluate( () => {
			const frame = window.wp.media();
			frame.open();
			frame.close();
			frame.open();
			frame.close();
			frame.open();
			frame.content.mode( 'browse' );
		} );

		const modal = page.getByRole( 'dialog' );
		await modal.locator( `li[data-id="${ media.id }"]` ).click();
		await modal
			.getByRole( 'button', { name: 'Generate', exact: true } )
			.click();

		await expect(
			modal.getByLabel( 'Alt Text', { exact: true } )
		).toHaveValue( 'Generated alt text' );
		expect( requests ).toBe( 1 );
	} );

	test( 'Regenerate in the media modal keeps existing alt text for decorative images', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		await enableExperiment( admin, page, 'Alt Text Generation' );

		const media = await requestUtils.uploadMedia( TEST_IMAGE_PATH );
		const altText = 'Hand-written alt text';

		try {
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/media/${ media.id }`,
				data: { alt_text: altText },
			} );

			// Mock the AI response to return the decorative result.
			await page.route(
				/\/wp-abilities\/v1\/abilities\/ai\/alt-text-generation\/run/,
				( route ) =>
					route.fulfill( {
						json: { alt_text: '', is_decorative: true },
					} )
			);

			await admin.visitAdminPage( 'upload.php', 'mode=grid' );
			await page.locator( `li[data-id="${ media.id }"]` ).click();

			const modal = page.getByRole( 'dialog' );
			await modal
				.getByRole( 'button', { name: 'Regenerate', exact: true } )
				.click();

			await expect(
				modal.getByText(
					'Image identified as decorative. Alt text left unchanged.'
				)
			).toBeVisible();
			await expect(
				modal.getByLabel( 'Alternative Text', { exact: true } )
			).toHaveValue( altText );
		} finally {
			await requestUtils.deleteMedia( media.id );
		}
	} );

	test( 'Can use the Alt Text Generation Experiment in the editor', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image so we have a URL the editor can load.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Alt Text Generation Experiment',
			content:
				'This is some test content for the Alt Text Generation Experiment.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Insert a blank image block.
		await editor.insertBlock( {
			name: 'core/image',
		} );

		// Click the Media Library button in the image block.
		const imageBlock = editor.canvas
			.getByRole( 'document', { name: 'Block: Image', exact: true } )
			.first();
		const mediaLibraryButton = imageBlock
			.getByRole( 'button', { name: 'Media Library' } )
			.first();
		await mediaLibraryButton.click();

		// Click on the first image in the Media Library.
		await page.getByRole( 'checkbox' ).first().click();

		// Ensure the alt text generation button is visible and says Generate
		await expect(
			page.getByRole( 'button', { name: 'Generate' } )
		).toBeVisible();

		// Click the alt text generation button.
		await page.getByRole( 'button', { name: 'Generate' } ).click();

		// Ensure the alt text generation button now says Regenerate
		await expect(
			page.getByRole( 'button', { name: 'Regenerate' } )
		).toBeVisible();

		// Ensure the alt text textarea is visible.
		const altTextarea = page
			.getByRole( 'dialog' )
			.getByLabel( 'Alt Text', { exact: true } );
		await expect( altTextarea ).toBeVisible();

		// Ensure it has the generated alt text (value from mocked AI response).
		await expect( altTextarea ).toHaveValue(
			/Edit or Delete Your First WordPress Post/
		);

		// Click the Select button.
		await page
			.getByRole( 'button', { name: 'Select', exact: true } )
			.click();

		// Clear the alt text textarea.
		await page.getByLabel( 'Alternative text' ).first().fill( '' );

		// Ensure the Generate button is visible in the sidebar.
		await expect(
			page.getByRole( 'button', { name: 'Generate Alt Text' } )
		).toBeVisible();

		// Click the Generate button.
		await page.getByRole( 'button', { name: 'Generate Alt Text' } ).click();

		// Ensure the generated alt text shows in the textarea.
		await expect( page.getByLabel( 'Generated Alt Text' ) ).toHaveValue(
			/Edit or Delete Your First WordPress Post/
		);

		// Click the Apply button.
		await page
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();

		// Ensure the generated alt text shows in the textarea.
		await expect(
			page.getByLabel( 'Alternative text' ).first()
		).toHaveValue( /Edit or Delete Your First WordPress Post/ );

		// Ensure the generate button text is updated.
		await expect(
			page.getByRole( 'button', { name: 'Regenerate Alt Text' } )
		).toBeVisible();

		// Remove alt text.
		await page.getByLabel( 'Alternative text' ).first().fill( '' );

		// Ensure the generate button text is updated.
		await expect(
			page.getByRole( 'button', { name: 'Generate Alt Text' } )
		).toBeVisible();

		// Generate alt text again.
		await page.getByRole( 'button', { name: 'Generate Alt Text' } ).click();

		// Click the Dismiss button.
		await page
			.getByRole( 'button', { name: 'Dismiss', exact: true } )
			.click();

		// Ensure the generated alt text is not visible.
		await expect(
			page.getByLabel( 'Generated Alt Text', { exact: true } )
		).not.toBeVisible();

		// Save the post.
		await editor.saveDraft();
	} );

	test( 'Hides Generate Alt Text when the Image block is marked decorative', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		await prepareImageBlockInEditor( admin, editor, page, requestUtils );

		const generateButton = page.getByRole( 'button', {
			name: 'Generate Alt Text',
		} );

		// Ensure the alt text generation button is visible
		await expect( generateButton ).toBeVisible();

		// Mark the image block as decorative.
		await page
			.getByRole( 'checkbox', { name: 'Mark as decorative' } )
			.check();

		// Ensure the alt text generation button is not visible.
		await expect( generateButton ).toBeHidden();

		// Ensure the Enable alt text generation button is visible.
		await expect(
			page.getByRole( 'button', { name: 'Enable alt text generation' } )
		).toBeVisible();

		// Click the Enable alt text generation button.
		await page
			.getByRole( 'button', { name: 'Enable alt text generation' } )
			.click();

		// Ensure the "Mark as decorative" checkbox is now unchecked.
		await expect(
			page.getByRole( 'checkbox', { name: 'Mark as decorative' } )
		).not.toBeChecked();

		// Ensure the alt text generation button is visible.
		await expect( generateButton ).toBeVisible();
	} );

	test( 'Suggests marking the image decorative instead of applying alt text', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		await prepareImageBlockInEditor( admin, editor, page, requestUtils );

		// Mock the AI response to return an empty alt text and a decorative flag.
		await page.route(
			/\/wp-abilities\/v1\/abilities\/ai\/alt-text-generation\/run/,
			async ( route ) => {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						alt_text: '',
						is_decorative: true,
					} ),
				} );
			}
		);

		const generateButton = page.getByRole( 'button', {
			name: 'Generate Alt Text',
		} );

		// Ensure the alt text generation button is visible
		await expect( generateButton ).toBeVisible();

		// Click the alt text generation button.
		await page.getByRole( 'button', { name: 'Generate Alt Text' } ).click();

		// Ensure the "Mark as decorative" button is visible.
		await expect(
			page.getByRole( 'button', { name: 'Mark as decorative' } )
		).toBeVisible();

		// Ensure the "Generated Alt Text" label and Apply button are not visible.
		await expect( page.getByLabel( 'Generated Alt Text' ) ).toBeHidden();
		await expect(
			page.getByRole( 'button', { name: 'Apply', exact: true } )
		).toBeHidden();

		// Ensure the "Mark as decorative" checkbox is not checked.
		await expect(
			page.getByRole( 'checkbox', { name: 'Mark as decorative' } )
		).not.toBeChecked();

		// Click the "Mark as decorative" button.
		await page
			.getByRole( 'button', { name: 'Mark as decorative' } )
			.click();

		// Ensure the alt text generation button is not visible.
		await expect( generateButton ).toBeHidden();

		// Ensure the "Enable alt text generation" button is visible.
		await expect(
			page.getByRole( 'button', { name: 'Enable alt text generation' } )
		).toBeVisible();

		// Ensure the "Mark as decorative" checkbox is now checked.
		await expect(
			page.getByRole( 'checkbox', { name: 'Mark as decorative' } )
		).toBeChecked();
	} );

	test( 'Ensure the Alt Text Generation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		requestUtils,
		page,
	} ) => {
		// Disable the Alt Text Generation Experiment.
		await disableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Go to the Media Library.
		await admin.visitAdminPage( 'upload.php', 'mode=grid' );

		// Click on the first image in the Media Library.
		await page.getByRole( 'checkbox' ).first().click();

		// Ensure the alt text generation button is not visible.
		await expect(
			page.getByRole( 'button', { name: 'Generate' } )
		).toBeHidden();

		// Create a new post.
		await admin.createNewPost( {
			postType: 'post',
			title: 'Test Alt Text Generation Experiment Disabled',
			content:
				'This is some test content for the Alt Text Generation Experiment.',
		} );

		// Save the post.
		await editor.saveDraft();

		// Insert a blank image block.
		await editor.insertBlock( {
			name: 'core/image',
		} );

		// Click the Media Library button in the image block.
		const imageBlock = editor.canvas
			.getByRole( 'document', { name: 'Block: Image', exact: true } )
			.first();
		const mediaLibraryButton = imageBlock
			.getByRole( 'button', { name: 'Media Library' } )
			.first();
		await mediaLibraryButton.click();

		// Click on the first image in the Media Library.
		await page.getByRole( 'checkbox' ).first().click();

		// Ensure the alt text generation button is not visible.
		await expect(
			page.getByRole( 'button', { name: 'Generate' } )
		).toBeHidden();

		// Click the Select button.
		await page
			.getByRole( 'button', { name: 'Select', exact: true } )
			.click();

		// Ensure the Generate button is not visible in the sidebar.
		await expect(
			page.getByRole( 'button', { name: 'Generate Alt Text' } )
		).toBeHidden();

		await editor.saveDraft();
	} );

	test( 'Bulk action appears in the Media Library list view', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Navigate to Media Library in list mode.
		await admin.visitAdminPage( 'upload.php', 'mode=list' );

		// Verify the bulk actions dropdown contains the Generate Alt Text option.
		const bulkSelect = page.getByLabel( 'Select bulk action' ).first();
		await expect( bulkSelect ).toBeVisible();
		await expect(
			bulkSelect.getByRole( 'option', {
				name: 'Generate Alt Text',
				exact: true,
			} )
		).toHaveCount( 1 );
	} );

	test( 'Bulk action generates alt text for selected images', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload two test images.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Navigate to Media Library in list mode.
		await admin.visitAdminPage( 'upload.php', 'mode=list' );

		// Select all items via the header checkbox.
		await page
			.getByRole( 'checkbox', { name: 'Select All' } )
			.first()
			.check();

		// Choose the bulk action.
		await page
			.getByLabel( 'Select bulk action' )
			.first()
			.selectOption( 'wpai_generate_alt_text' );

		// Click Apply.
		await page.getByRole( 'button', { name: 'Apply' } ).first().click();

		// After redirect, the progress notice should appear.
		await expect(
			page
				.getByRole( 'main' )
				.getByText( /Generating alt text|Alt text generated/ )
		).toBeVisible( { timeout: 30000 } );

		// Wait for the completion message.
		await expect(
			page.getByRole( 'main' ).getByText( /Alt text generated/ )
		).toBeVisible( { timeout: 60000 } );

		// Verify query args have been stripped from the URL.
		expect( page.url() ).not.toContain( 'wpai_bulk_alt_text' );
		expect( page.url() ).not.toContain( 'wpai_attachment_ids' );
	} );

	test( 'Bulk action keeps existing alt text for decorative images', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		await enableExperiment( admin, page, 'Alt Text Generation' );

		const media = await requestUtils.uploadMedia( TEST_IMAGE_PATH );
		const altText = 'Hand-written alt text';

		try {
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/media/${ media.id }`,
				data: { alt_text: altText },
			} );

			// Mock the AI response to return the decorative result.
			await page.route(
				/\/wp-abilities\/v1\/abilities\/ai\/alt-text-generation\/run/,
				( route ) =>
					route.fulfill( {
						json: { alt_text: '', is_decorative: true },
					} )
			);

			await admin.visitAdminPage( 'upload.php', 'mode=list' );
			await page.locator( `#cb-select-${ media.id }` ).check();
			await page
				.getByLabel( 'Select bulk action' )
				.first()
				.selectOption( 'wpai_generate_alt_text' );
			await page.getByRole( 'button', { name: 'Apply' } ).first().click();

			const notice = page
				.getByRole( 'main' )
				.getByText( /Alt text generated/ );
			await expect( notice ).toBeVisible( { timeout: 60000 } );

			const updated = await requestUtils.rest( {
				path: `/wp/v2/media/${ media.id }`,
			} );
			expect( updated.alt_text ).toBe( altText );
			await expect( notice ).toContainText( 'identified as decorative' );
		} finally {
			await requestUtils.deleteMedia( media.id );
		}
	} );

	test( 'Bulk action shows an error notice when no provider is configured', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		await clearCredentials( requestUtils );

		try {
			// Enable the Alt Text Generation Experiment.
			await enableExperiment( admin, page, 'Alt Text Generation' );

			// Upload a test image.
			await requestUtils.uploadMedia( TEST_IMAGE_PATH );

			// Navigate to Media Library in list mode.
			await admin.visitAdminPage( 'upload.php', 'mode=list' );

			// Select all items via the header checkbox.
			await page
				.getByRole( 'checkbox', { name: 'Select All' } )
				.first()
				.check();

			// Choose the bulk action.
			await page
				.getByLabel( 'Select bulk action' )
				.first()
				.selectOption( 'wpai_generate_alt_text' );

			// Click Apply.
			await page.getByRole( 'button', { name: 'Apply' } ).first().click();

			await expect(
				page.locator( '.notice-error p', {
					hasText:
						'This feature requires a valid AI Connector to function properly.',
				} )
			).toBeVisible( { timeout: 30000 } );

			// Verify query args have been stripped from the URL.
			expect( page.url() ).not.toContain( 'wpai_bulk_alt_text' );
			expect( page.url() ).not.toContain( 'wpai_attachment_ids' );
		} finally {
			await seedCredentials( requestUtils );
		}
	} );

	test( 'Query args are stripped from URL after generation completes', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Navigate to Media Library in list mode.
		await admin.visitAdminPage( 'upload.php', 'mode=list' );

		// Select all items.
		await page
			.getByRole( 'checkbox', { name: 'Select All' } )
			.first()
			.check();

		// Choose the bulk action and apply.
		await page
			.getByLabel( 'Select bulk action' )
			.first()
			.selectOption( 'wpai_generate_alt_text' );
		await page.getByRole( 'button', { name: 'Apply' } ).first().click();

		// Wait for completion.
		await expect(
			page.getByRole( 'main' ).getByText( /Alt text generated/ )
		).toBeVisible( { timeout: 60000 } );

		// Confirm query args are removed — refreshing should not re-trigger generation.
		const currentUrl = page.url();
		expect( currentUrl ).not.toContain( 'wpai_bulk_alt_text' );
		expect( currentUrl ).not.toContain( 'wpai_attachment_ids' );
	} );

	test( 'Sorting after a bulk run does not re-trigger generation', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Enable the Alt Text Generation Experiment.
		await enableExperiment( admin, page, 'Alt Text Generation' );

		// Upload two test images.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Navigate to Media Library in list mode and run the bulk action.
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		await page
			.getByRole( 'checkbox', { name: 'Select All' } )
			.first()
			.check();
		await page
			.getByLabel( 'Select bulk action' )
			.first()
			.selectOption( 'wpai_generate_alt_text' );
		await page.getByRole( 'button', { name: 'Apply' } ).first().click();

		// Wait for completion.
		await expect(
			page.getByRole( 'main' ).getByText( /Alt text generated/ )
		).toBeVisible( { timeout: 60000 } );

		// The links the list table rendered must not carry the bulk trigger
		// params, otherwise every sort and pagination click re-runs generation.
		const sortLink = page
			.getByRole( 'columnheader' )
			.getByRole( 'link', { name: /^File\b/ } )
			.first();
		await expect( sortLink ).not.toHaveAttribute(
			'href',
			/wpai_bulk_alt_text/
		);
		await expect( sortLink ).not.toHaveAttribute(
			'href',
			/wpai_attachment_ids/
		);

		// Click the sort header. The resulting page must not carry the trigger
		// params, which is what would re-run generation; asserting on the URL is
		// deterministic, unlike waiting for the absence of a notice.
		await sortLink.click();
		await page.waitForURL( /orderby=title/ );

		expect( page.url() ).not.toContain( 'wpai_bulk_alt_text' );
		expect( page.url() ).not.toContain( 'wpai_attachment_ids' );
	} );

	test( 'Bulk action is not visible when experiment is disabled', async ( {
		admin,
		requestUtils,
		page,
	} ) => {
		// Disable the alt text generation experiment.
		await disableExperiment( admin, page, 'Alt Text Generation' );

		// Upload a test image.
		await requestUtils.uploadMedia( TEST_IMAGE_PATH );

		// Navigate to Media Library in list mode.
		await admin.visitAdminPage( 'upload.php', 'mode=list' );

		// Verify the bulk actions dropdown does NOT contain the Generate Alt Text option.
		const bulkSelect = page.getByLabel( 'Select bulk action' ).first();
		await expect( bulkSelect ).toBeVisible();
		await expect(
			bulkSelect.getByRole( 'option', {
				name: 'Generate Alt Text',
				exact: true,
			} )
		).toHaveCount( 0 );
	} );
} );
