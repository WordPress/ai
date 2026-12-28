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
	openListView,
	seedCredentials,
} = require( '../../utils/helpers' );

const SUGGESTION =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

const LONG_TEXT =
	'This is a paragraph with enough content inside the group block for label generation to analyze and suggest a concise title.';

const SHORT_TEXT = 'Short';

/**
 * Inserts a group block with a paragraph child into the post.
 *
 * @param {Object} editor  The editor fixture.
 * @param {string} content The paragraph text content.
 */
async function insertGroupWithParagraph( editor, content ) {
	await editor.insertBlock( {
		name: 'core/group',
		innerBlocks: [
			{
				name: 'core/paragraph',
				attributes: {
					content,
				},
			},
		],
	} );
	await editor.saveDraft();
}

test.describe( 'Block Container Label Generation Experiment', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await seedCredentials( requestUtils );
	} );

	test( 'Can enable the block container label generation experiment', async ( {
		admin,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);
	} );

	test( 'Can generate block labels in List View for container blocks', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );

		// Open List View.
		await openListView( page );

		const generateButton = page.getByRole( 'button', {
			name: 'Generate Block Labels',
			exact: true,
		} );

		await expect( generateButton ).toBeVisible();
		await expect( generateButton ).toBeEnabled();

		// Click the Generate Block Labels button.
		await generateButton.click();

		// Ensure the generated label appears for the container block in List View.
		const groupRow = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByText( SUGGESTION, { exact: true } );

		await expect( groupRow ).toBeVisible( { timeout: 15000 } );
	} );

	test( 'Continues generating block labels in List View when one request fails', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );
		await insertGroupWithParagraph( editor, LONG_TEXT );

		// The first request fails with a rate limit, the second succeeds.
		let requests = 0;
		await page.route(
			( url ) =>
				url.href.includes( 'wp-abilities' ) &&
				url.href.includes( 'block-container-label-generation' ),
			async ( route ) => {
				requests++;

				if ( requests === 1 ) {
					await route.fulfill( {
						status: 429,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'rest_rate_limited',
							message: 'Rate limit reached.',
							data: { status: 429 },
						} ),
					} );
					return;
				}

				await route.fulfill( {
					contentType: 'application/json',
					body: JSON.stringify( 'Second group label' ),
				} );
			}
		);

		await openListView( page );
		await page
			.getByRole( 'button', {
				name: 'Generate Block Labels',
				exact: true,
			} )
			.click();

		// The second group still gets its label.
		const secondGroupRow = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByText( 'Second group label', { exact: true } );

		await expect( secondGroupRow ).toBeVisible( { timeout: 15000 } );

		// The failure is reported once the run ends.
		const noticeContent = () =>
			page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core/notices' )
						.getNotices()
						.find( ( notice ) => notice.id === id )?.content,
				'ai-block-container-label-generation-notice'
			);

		await expect
			.poll( noticeContent )
			.toBe(
				'Could not generate labels for 1 of 2 blocks. Rate limit reached.'
			);
		expect( requests ).toBe( 2 );
	} );

	test( 'Generate button in List View is disabled when container block content is too short', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, SHORT_TEXT );

		// Open List View.
		await openListView( page );

		const generateButton = page.getByRole( 'button', {
			name: /^Block label generation will be available when the post content has at least \d+ characters\.$/,
		} );

		await expect( generateButton ).toBeVisible();
		await expect( generateButton ).toBeDisabled();
	} );

	test( 'Can generate a block label within the Rename modal', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );

		// Select the container group block in the canvas.
		const groupBlock = editor.canvas.getByRole( 'document', {
			name: 'Block: Group',
			exact: true,
		} );
		await editor.selectBlocks( groupBlock );

		// Open the block options menu and click Rename.
		await editor.clickBlockOptionsMenuItem( 'Rename' );

		const modal = page.getByRole( 'dialog', { name: 'Rename' } );
		await expect( modal ).toBeVisible();

		const generateBtn = modal.getByRole( 'button', {
			name: 'Generate label',
			exact: true,
		} );
		await expect( generateBtn ).toBeVisible();
		await expect( generateBtn ).toHaveText( 'Generate label' );
		await expect( generateBtn ).toBeEnabled();

		const nameInput = modal.getByRole( 'textbox', { name: 'Name' } );

		// Click the Generate label button inside the Rename modal.
		await generateBtn.click();

		// The input should be populated with the generated suggestion.
		await expect( nameInput ).toHaveValue( SUGGESTION, {
			timeout: 15000,
		} );

		// Button should update to "Regenerate label".
		await expect(
			modal.getByRole( 'button', {
				name: 'Regenerate label',
				exact: true,
			} )
		).toBeVisible();

		// Save the renamed block.
		await modal.getByRole( 'button', { name: 'Save' } ).click();

		// The modal should close.
		await expect( modal ).not.toBeVisible();

		// Save the post draft.
		await editor.saveDraft();

		// Verify the updated label appears in List View.
		await openListView( page );
		const renamedRow = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByText( SUGGESTION, { exact: true } );
		await expect( renamedRow ).toBeVisible();
	} );

	test( 'Shows label generation errors inside the Rename modal and allows retrying', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);
		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );

		const errorMessage = 'Label generation is temporarily unavailable.';
		let requests = 0;
		let resumeRetry;
		const retryResponse = new Promise( ( resolve ) => {
			resumeRetry = resolve;
		} );

		await page.route(
			( url ) =>
				decodeURIComponent( url.href ).includes(
					'/abilities/ai/block-container-label-generation/run'
				),
			async ( route ) => {
				requests++;
				if ( requests === 1 ) {
					await route.fulfill( {
						status: 503,
						json: {
							code: 'provider_unavailable',
							message: errorMessage,
							data: { status: 503 },
						},
					} );
					return;
				}

				await retryResponse;
				await route.fulfill( { json: 'A recovered block label' } );
			}
		);

		const groupBlock = editor.canvas.getByRole( 'document', {
			name: 'Block: Group',
			exact: true,
		} );
		await editor.selectBlocks( groupBlock );
		await editor.clickBlockOptionsMenuItem( 'Rename' );

		const modal = page.getByRole( 'dialog', { name: 'Rename' } );
		const nameInput = modal.getByRole( 'textbox', { name: 'Name' } );
		const generateButton = modal.getByRole( 'button', {
			name: 'Generate label',
			exact: true,
		} );
		const error = modal
			.locator( '.components-notice' )
			.getByText( errorMessage );
		const announcement = modal.getByRole( 'alert' );

		await nameInput.fill( 'My edited label' );
		await generateButton.click();
		await expect( error ).toBeVisible();
		await expect( announcement ).toHaveText( errorMessage );
		await expect( nameInput ).toHaveValue( 'My edited label' );
		await expect( generateButton ).toBeEnabled();
		expect(
			await page.evaluate( () =>
				window.wp.data
					.select( 'core/notices' )
					.getNotices()
					.some(
						( notice ) =>
							notice.id ===
							'ai-block-container-label-generation-notice'
					)
			)
		).toBe( false );

		try {
			await generateButton.click();
			await expect(
				modal.getByRole( 'button', {
					name: 'Generating…',
					exact: true,
				} )
			).toBeVisible();
			await expect( error ).toHaveCount( 0 );
			await expect( announcement ).toBeEmpty();
			await expect( nameInput ).toHaveValue( 'My edited label' );
		} finally {
			resumeRetry();
		}

		await expect( nameInput ).toHaveValue( 'A recovered block label' );
		await expect( nameInput ).toBeFocused();
		await modal
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( modal ).not.toBeVisible();
		await openListView( page );
		await expect(
			page
				.getByRole( 'treegrid', { name: 'Block navigation structure' } )
				.getByText( 'A recovered block label', { exact: true } )
		).toBeVisible();
	} );

	test( 'Clears label generation errors when the Rename modal is closed', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);
		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );

		const errorMessage = 'Label generation is temporarily unavailable.';
		await page.route(
			( url ) =>
				decodeURIComponent( url.href ).includes(
					'/abilities/ai/block-container-label-generation/run'
				),
			( route ) =>
				route.fulfill( {
					status: 503,
					json: {
						code: 'provider_unavailable',
						message: errorMessage,
						data: { status: 503 },
					},
				} )
		);

		const groupBlock = editor.canvas.getByRole( 'document', {
			name: 'Block: Group',
			exact: true,
		} );
		await editor.selectBlocks( groupBlock );
		await editor.clickBlockOptionsMenuItem( 'Rename' );
		const modal = page.getByRole( 'dialog', { name: 'Rename' } );
		await modal
			.getByRole( 'button', { name: 'Generate label', exact: true } )
			.click();
		await expect(
			modal.locator( '.components-notice' ).getByText( errorMessage )
		).toBeVisible();
		await modal
			.getByRole( 'button', { name: 'Cancel', exact: true } )
			.click();
		await expect( modal ).not.toBeVisible();
		await expect(
			page.getByText( errorMessage, { exact: true } )
		).toHaveCount( 0 );
		// Dismiss the block options menu restored when Rename closes.
		await page.keyboard.press( 'Escape' );

		await editor.selectBlocks( groupBlock );
		await editor.clickBlockOptionsMenuItem( 'Rename' );
		await expect(
			modal.getByRole( 'button', { name: 'Generate label', exact: true } )
		).toBeVisible();
		await expect( modal.locator( '.components-notice' ) ).toHaveCount( 0 );
		await expect( modal.getByRole( 'alert' ) ).toBeEmpty();
		await modal
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Manually renamed group' );
		await modal
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( modal ).not.toBeVisible();
	} );

	test( 'Generate button in Rename modal is disabled when block content is too short', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, SHORT_TEXT );

		// Select the container group block in the canvas.
		const groupBlock = editor.canvas.getByRole( 'document', {
			name: 'Block: Group',
			exact: true,
		} );
		await editor.selectBlocks( groupBlock );

		// Open the block options menu and click Rename.
		await editor.clickBlockOptionsMenuItem( 'Rename' );

		const modal = page.getByRole( 'dialog', { name: 'Rename' } );
		await expect( modal ).toBeVisible();

		const generateBtn = modal.getByRole( 'button', {
			name: /^Label generation will be available when the block content has at least \d+ characters\.$/,
		} );
		await expect( generateBtn ).toBeVisible();
		await expect( generateBtn ).toBeDisabled();

		// Close the modal.
		await modal.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( modal ).not.toBeVisible();
	} );

	test( 'Ensure the Block Container Label Generation Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		await disableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost();
		await insertGroupWithParagraph( editor, LONG_TEXT );

		// Open List View and verify the Generate Block Labels button is not visible.
		await openListView( page );
		await expect(
			page.getByRole( 'button', {
				name: 'Generate Block Labels',
				exact: true,
			} )
		).not.toBeVisible();

		// Select the container block and open the Rename modal.
		const groupBlock = editor.canvas.getByRole( 'document', {
			name: 'Block: Group',
			exact: true,
		} );
		await editor.selectBlocks( groupBlock );
		await editor.clickBlockOptionsMenuItem( 'Rename' );

		const modal = page.getByRole( 'dialog', { name: 'Rename' } );
		await expect( modal ).toBeVisible();

		// The Generate label button must not be present in the Rename modal.
		await expect(
			modal.getByRole( 'button', {
				name: 'Generate label',
				exact: true,
			} )
		).not.toBeVisible();

		// Close the modal.
		await modal.getByRole( 'button', { name: 'Cancel' } ).click();
	} );
} );

test.describe( 'Block Container Label Generation Experiment in Template Mode', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activateTheme( 'twentytwentyfive' );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await seedCredentials( requestUtils );

		// "Show template" persists the rendering mode in user preferences.
		// Reset before each test so it starts in post-only mode regardless
		// of state leaked from previous tests or test files in the shard.
		await requestUtils.resetPreferences();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.activateTheme( 'twentytwentyone' );
		await requestUtils.resetPreferences();
	} );

	test( 'Generates block labels when "Show template" is enabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment(
			admin,
			page,
			'Block Container Label Generation'
		);

		await admin.createNewPost( {
			title: 'Show Template Block Label Generation Test',
		} );
		await insertGroupWithParagraph( editor, LONG_TEXT );

		// Enable the template mode.
		await page.getByRole( 'button', { name: 'View', exact: true } ).click();
		await page
			.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
			.click();
		await page.keyboard.press( 'Escape' );

		// Wait for the post blocks to render inside `core/post-content`.
		const groupBlock = editor.canvas
			.getByRole( 'document', { name: 'Block: Content' } )
			.getByRole( 'document', { name: 'Block: Group', exact: true } );
		await expect( groupBlock ).toBeVisible();

		// Select the group so List View expands the template tree down to its row.
		await editor.selectBlocks( groupBlock );
		await openListView( page );

		const generateButton = page.getByRole( 'button', {
			name: 'Generate Block Labels',
			exact: true,
		} );

		await expect( generateButton ).toBeVisible();
		await expect( generateButton ).toBeEnabled();

		await generateButton.click();

		// Ensure the generated label appears for the nested group in List View.
		const groupRow = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByRole( 'link', { name: SUGGESTION, exact: true } );

		await expect( groupRow ).toBeVisible();
	} );
} );
