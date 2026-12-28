/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import { disableExperiment, enableExperiment } from '../../utils/helpers';

const EXPERIMENT_LABEL = 'Editorial Notes';
const NOTE_SAVE_ERROR = 'Sorry, you are not allowed to create this comment.';

/**
 * Makes requests that create a Note fail with a permission error.
 *
 * @param {import('@playwright/test').Page} page  The page fixture from the test context.
 * @param {number}                          limit How many requests to fail. Defaults to all of them.
 */
const failNoteSave = async ( page, limit = Infinity ) => {
	let failed = 0;

	await page.route(
		// The path is URL-encoded when the site uses plain permalinks.
		( url ) => decodeURIComponent( url.href ).includes( '/wp/v2/comments' ),
		async ( route ) => {
			if ( route.request().method() !== 'POST' || failed >= limit ) {
				await route.continue();
				return;
			}

			failed++;
			await route.fulfill( {
				status: 403,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'rest_cannot_create',
					message: NOTE_SAVE_ERROR,
					data: { status: 403 },
				} ),
			} );
		}
	);
};

test.describe( 'AI Editorial Notes Experiment', () => {
	test.beforeEach( async ( { admin, page } ) => {
		// Enable the Editorial Notes Experiment.
		await enableExperiment( admin, page, EXPERIMENT_LABEL );
	} );

	test( 'Shows the "Generate Editorial Notes" button in the post editor sidebar', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Editorial Notes Test' } );

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// The button should be visible in the post status info panel.
		await expect(
			page.getByRole( 'button', { name: 'Generate Editorial Notes' } )
		).toBeVisible();
	} );

	test( 'Disables Editorial Notes until the post content reaches the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Short Editorial Notes Test',
			content: 'Too short.',
		} );

		await editor.openDocumentSettingsSidebar();

		const reviewButton = page.getByRole( 'button', {
			name: 'Generate Editorial Notes',
		} );
		await expect( reviewButton ).toBeVisible();
		await expect( reviewButton ).toBeDisabled();

		await expect( reviewButton ).toHaveAccessibleDescription(
			/Editorial Notes will be available when the post content has at least 75 characters./
		);
	} );

	test( 'Enables Editorial Notes once the post content meets the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Long Editorial Notes Test',
			content:
				'This paragraph contains enough content for the Editorial Notes feature to become available and analyze the post block-by-block.',
		} );

		await editor.openDocumentSettingsSidebar();

		const reviewButton = page.getByRole( 'button', {
			name: 'Generate Editorial Notes',
		} );
		await expect( reviewButton ).toBeVisible();
		await expect( reviewButton ).toBeEnabled();

		await expect( reviewButton ).not.toHaveAccessibleDescription(
			/at least 75 characters./
		);
	} );

	test( 'Shows the "Review with AI" button in the block toolbar', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Editorial Notes Test' } );

		// Add reviewable blocks.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		// Click into the more menu for the block.
		await editor.clickBlockToolbarButton( 'Options' );

		// The button should be visible in the block toolbar.
		await expect(
			page.getByRole( 'menuitem', {
				name: 'Generate Editorial Note',
				exact: true,
			} )
		).toBeVisible();
	} );

	test( 'Disables single-block Editorial Notes when the post content is shorter than the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Short Single Block Review Test',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: 'Tiny text.',
			},
		} );

		await editor.clickBlockToolbarButton( 'Options' );

		await expect(
			page.getByRole( 'menuitem', { name: 'Generate Editorial Note' } )
		).toBeDisabled();
	} );

	test( 'Shows suggestion count after a successful review', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Suggestion Count Test' } );

		// Add reviewable blocks.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		await editor.saveDraft();

		// Reload the page
		await page.reload();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Run review.
		await page
			.getByRole( 'button', { name: 'Generate Editorial Notes' } )
			.click();

		// Wait for completion and check for suggestion count feedback.
		await expect(
			page.getByRole( 'status' ).filter( {
				hasText: /1 suggestion added/,
			} )
		).toBeVisible();
	} );

	test( 'Reviews only the alt text of an image and sends its caption as context', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Image Review Test' } );

		// Long enough content for the review to be enabled.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );
		await editor.insertBlock( {
			name: 'core/image',
			attributes: {
				url: '/wp-includes/images/w-logo-blue.png',
				alt: 'Dog',
				caption: 'Photo by <a href="https://example.com">Jane</a>',
			},
		} );

		await editor.saveDraft();
		await page.reload();
		await editor.openDocumentSettingsSidebar();

		const imageRequest = page.waitForRequest( ( request ) => {
			const url = decodeURIComponent( request.url() );
			return (
				url.includes( 'ai/editorial-notes/run' ) &&
				request.postDataJSON()?.input?.block_type === 'core/image'
			);
		} );

		await page
			.getByRole( 'button', { name: 'Generate Editorial Notes' } )
			.click();

		// Only the alt text is reviewed; the caption is plain-text context.
		const { input } = ( await imageRequest ).postDataJSON();
		expect( input.block_content ).toBe( 'Dog' );
		expect( input.context ).toContain(
			'Image has a visible caption: "Photo by Jane"'
		);
	} );

	test( 'Shows suggestion count after a successful single block review', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Single Block Suggestion Count Test',
		} );

		// Add reviewable block.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		// Run review on the single block.
		await editor.clickBlockOptionsMenuItem( 'Generate Editorial Note' );

		// Wait for completion and check for suggestion count feedback.
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: /1 suggestion added/,
			} )
		).toBeVisible();
	} );

	test( 'Shows an error instead of a suggestion count when the Note fails to save', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Failed Note Save Test' } );

		// Add reviewable blocks.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		await editor.saveDraft();

		// Reload the page
		await page.reload();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		await failNoteSave( page );

		// Run review.
		await page
			.getByRole( 'button', { name: 'Generate Editorial Notes' } )
			.click();

		await expect(
			page.getByRole( 'main' ).getByText( NOTE_SAVE_ERROR )
		).toBeVisible();
		await expect( page.getByText( /suggestions? added/ ) ).toHaveCount( 0 );
	} );

	test( 'Keeps the Notes that were saved when another block fails in a full review', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Partial Note Save Test' } );

		// Add reviewable blocks.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This second paragraph also contains enough content for the AI review system to analyze and provide feedback about.',
			},
		} );

		await editor.saveDraft();

		// Reload the page
		await page.reload();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// Fail the Note for one block only.
		await failNoteSave( page, 1 );

		// Run review.
		await page
			.getByRole( 'button', { name: 'Generate Editorial Notes' } )
			.click();

		await expect(
			page
				.getByRole( 'main' )
				.getByText(
					`1 block could not be reviewed: ${ NOTE_SAVE_ERROR }`,
					{ exact: true }
				)
		).toBeVisible();
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: /1 suggestion added/,
			} )
		).toBeVisible();
	} );

	test( 'Shows an error instead of a suggestion count when the Note fails to save in a single block review', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Single Block Failed Note Save Test',
		} );

		// Add reviewable block.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		await failNoteSave( page );

		// Run review on the single block.
		await editor.clickBlockOptionsMenuItem( 'Generate Editorial Note' );

		await expect(
			page.getByRole( 'main' ).getByText( NOTE_SAVE_ERROR )
		).toBeVisible();
		await expect( page.getByText( /suggestions? added/ ) ).toHaveCount( 0 );
	} );

	test( 'Disables Editorial Notes when post content is below the minimum length', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Create a post with content below the minimum threshold.
		await admin.createNewPost( { title: 'Empty Post Test' } );

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		const reviewButton = page.getByRole( 'button', {
			name: 'Generate Editorial Notes',
		} );
		await expect( reviewButton ).toBeDisabled();

		// The descriptive text should explain when the button becomes available.
		await expect( reviewButton ).toHaveAccessibleDescription(
			/Editorial Notes will be available when the post content has at least 75 characters./
		);
	} );

	test( 'Button is hidden when experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Editorial Notes Experiment.
		await disableExperiment( admin, page, EXPERIMENT_LABEL );

		// Create a new post and verify button is absent.
		await admin.createNewPost( { title: 'Disabled Experiment Test' } );

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		await expect(
			page.getByRole( 'button', { name: 'Generate Editorial Notes' } )
		).toHaveCount( 0 );

		// Add reviewable blocks.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This paragraph contains content that is long enough for the AI review system to analyze and provide feedback about.',
			},
		} );

		// Click into the more menu for the block.
		await editor.clickBlockToolbarButton( 'Options' );

		// The button should be visible in the block toolbar.
		await expect(
			page.getByRole( 'menuitem', {
				name: 'Generate Editorial Note',
				exact: true,
			} )
		).not.toBeVisible();
	} );

	test( 'Only shows reviewing spinner on the block currently being reviewed, and shows busy notice on others', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Multi-Block Editorial Notes Test',
		} );

		// Insert Paragraph Block 1
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This is paragraph number one. It contains enough content for AI review to run.',
			},
		} );

		// Insert Paragraph Block 2
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This is paragraph number two. It also contains enough content for AI review.',
			},
		} );

		// Set up a deferred promise to intercept and hold the Ability request.
		let resolveRequest;
		const requestPromise = new Promise( ( resolve ) => {
			resolveRequest = resolve;
		} );

		// Intercept the modern WP Abilities REST endpoint.
		await page.route(
			/wp-json\/wp-abilities\/v1\/abilities\/ai\/editorial-notes\/run/,
			async ( route ) => {
				await requestPromise;
				await route.continue();
			}
		);

		// Select the first block and open options menu
		const paragraphs = editor.canvas.getByRole( 'document', {
			name: 'Block: Paragraph',
			exact: true,
		} );
		await paragraphs
			.filter( { hasText: 'This is paragraph number one.' } )
			.click();
		// Click into the more menu for the block.
		await editor.clickBlockToolbarButton( 'Options' );

		// Trigger editorial note generation on block 1
		await page
			.getByRole( 'menuitem', {
				name: 'Generate Editorial Note',
				exact: true,
			} )
			.click();

		// Verify it shows "Reviewing..." with a spinner.
		const menuitem1 = page.getByRole( 'menuitem', {
			name: 'Reviewing…',
			exact: true,
		} );

		await expect( menuitem1 ).toBeVisible();
		await expect( menuitem1 ).toBeDisabled();
		// The spinner is decorative, so retain its class for this visual check.
		await expect(
			menuitem1.locator( '.components-spinner' )
		).toBeVisible();

		// Select second block and open options menu
		await paragraphs
			.filter( { hasText: 'This is paragraph number two.' } )
			.click();
		await editor.clickBlockToolbarButton( 'Options' );

		// Verify block 2 displays the help text/info and no spinner.
		// We set exact: false here because Gutenberg renders the busy helper description text
		// inside the menu item, which changes the computed accessible name of the element.
		const menuitem2 = page.getByRole( 'menuitem', {
			name: 'Generate Editorial Note',
			exact: false,
		} );
		await expect( menuitem2 ).toBeVisible();
		await expect( menuitem2 ).toBeDisabled();
		await expect( menuitem2.locator( '.components-spinner' ) ).toHaveCount(
			0
		);
		await expect(
			menuitem2.getByText( 'Another block is currently being reviewed.', {
				exact: true,
			} )
		).toBeVisible();

		// Finish the pending request
		resolveRequest();
	} );

	test.describe( 'Show template mode', () => {
		test.beforeAll( async ( { requestUtils } ) => {
			await requestUtils.activateTheme( 'twentytwentyfour' );
		} );

		test.beforeEach( async ( { requestUtils } ) => {
			await requestUtils.resetPreferences();
		} );

		test.afterAll( async ( { requestUtils } ) => {
			await requestUtils.activateTheme( 'twentytwentyone' );
			await requestUtils.resetPreferences();
		} );

		test( 'Reviews post blocks instead of template blocks when "Show template" is enabled', async ( {
			admin,
			editor,
			page,
		} ) => {
			await admin.createNewPost( {
				title: 'Show Template Block Count Test',
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: {
					content:
						'This is paragraph one with sufficient length for the editorial notes feature to analyze the post block by block.',
				},
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: {
					content:
						'This is paragraph two which also contains enough content for the editorial notes review to execute properly.',
				},
			} );

			// Enable the template mode.
			await page
				.getByRole( 'button', { name: 'View', exact: true } )
				.click();
			await page
				.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
				.click();

			let resolveRequest;
			const requestPromise = new Promise( ( resolve ) => {
				resolveRequest = resolve;
			} );

			await page.route(
				/wp-json\/wp-abilities\/v1\/abilities\/ai\/editorial-notes\/run/,
				async ( route ) => {
					await requestPromise;
					await route.continue();
				}
			);

			await editor.openDocumentSettingsSidebar();
			await page.getByRole( 'tab', { name: 'Post' } ).click();

			const reviewButton = page.getByRole( 'button', {
				name: 'Generate Editorial Notes',
			} );

			await expect( reviewButton ).toBeVisible();
			await reviewButton.click();

			await expect(
				page.getByRole( 'button', {
					name: /Reviewing blocks… \(0 of 2\)/,
				} )
			).toBeVisible();

			resolveRequest();
		} );

		test( 'Displays error notice when post content block is missing from the template', async ( {
			admin,
			editor,
			page,
		} ) => {
			await admin.createNewPost( {
				title: 'Missing Post Content Template Test',
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: {
					content:
						'This is paragraph one with sufficient length for the editorial notes feature to analyze the post block by block.',
				},
			} );

			// Enable the template mode.
			await page
				.getByRole( 'button', { name: 'View', exact: true } )
				.click();
			await page
				.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
				.click();

			// Unlock and remove the post-content block from the template.
			await page.evaluate( () => {
				const blockEditor =
					window.wp.data.select( 'core/block-editor' );
				const id =
					blockEditor.getBlocksByName( 'core/post-content' )[ 0 ];
				if ( id ) {
					window.wp.data
						.dispatch( 'core/block-editor' )
						.updateBlockAttributes( id, {
							lock: { remove: false, move: false },
						} );
					window.wp.data
						.dispatch( 'core/block-editor' )
						.removeBlock( id );
				}
			} );

			await editor.openDocumentSettingsSidebar();
			await page.getByRole( 'tab', { name: 'Post' } ).click();

			const reviewButton = page.getByRole( 'button', {
				name: 'Generate Editorial Notes',
			} );

			await expect( reviewButton ).toBeVisible();
			await reviewButton.click();

			const errorNotice = page
				.getByRole( 'main' )
				.getByText(
					'Unable to generate notes: the current template does not contain a post content block.',
					{ exact: true }
				);
			await expect( errorNotice ).toBeVisible();
			await expect(
				page.getByRole( 'main' ).getByRole( 'button', {
					name: 'Close',
					exact: true,
				} )
			).toBeVisible();
		} );
	} );
} );
