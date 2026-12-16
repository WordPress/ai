/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	disableExperiment,
	enableExperiment,
	selectFirstParagraph,
} from '../../utils/helpers';

const EXPERIMENT_LABEL = 'Content Resizing';

// Long enough to satisfy the 25-character minimum for the Shorten action.
const SAMPLE_PARAGRAPH =
	'This paragraph contains enough characters for the resize toolbar to work against.';

// The mocked OpenAI response returns this string for the generic completions fixture
// (see tests/e2e-testing/responses/OpenAI/completions.json).
const MOCKED_RESPONSE =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

test.describe( 'Content Resizing Experiment', () => {
	test.beforeEach( async ( { admin, page } ) => {
		// Enable the Content Resizing Experiment.
		await enableExperiment( admin, page, EXPERIMENT_LABEL );
	} );

	test( 'Rephrases and shortens blocks from the toolbar', async ( {
		admin,
		editor,
		page,
	} ) => {
		await test.step( 'Toolbar dropdown is visible on a selected paragraph block', async () => {
			await admin.createNewPost( {
				title: 'Content Resizing Toolbar Test',
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: { content: SAMPLE_PARAGRAPH },
			} );

			await selectFirstParagraph( editor );

			// The Gutenberg block toolbar renders in the parent document (top
			// chrome), not inside the canvas iframe, so all block-toolbar lookups
			// use `page` rather than `editor.canvas`.
			await expect(
				page.getByRole( 'button', { name: 'Resize Content' } )
			).toBeVisible();
		} );

		await test.step( 'Rephrase flow shows both panels, replaces content, and flags the block as resized', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.createNewPost( {
				title: 'Content Resizing Rephrase Test',
			} );

			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: { content: SAMPLE_PARAGRAPH },
			} );

			const paragraph = await selectFirstParagraph( editor );

			// Block toolbar lives in the parent document, not the iframe canvas.
			await page
				.getByRole( 'button', { name: 'Resize Content' } )
				.click();

			// DropdownMenu items render via a Popover portal attached to the parent
			// document, so the menuitems are also on `page`.
			await page.getByRole( 'menuitem', { name: 'Rephrase' } ).click();

			// Wait for the modal to be visible.
			const modal = page.getByRole( 'dialog', {
				name: 'Suggested replacement',
				exact: true,
			} );
			await expect( modal ).toBeVisible();

			// Both the original and suggested panels should be visible.
			const originalPanel = modal.getByRole( 'region', {
				name: 'Original content',
			} );
			const suggestedPanel = modal.getByRole( 'region', {
				name: 'Suggested content',
			} );
			await expect( originalPanel ).toBeVisible();
			await expect( suggestedPanel ).toBeVisible();

			// Original panel should reflect the current block content.
			await expect( originalPanel ).toContainText( SAMPLE_PARAGRAPH );

			// Suggested panel should reflect the mocked AI response.
			await expect( suggestedPanel ).toContainText( MOCKED_RESPONSE, {
				timeout: 15000,
			} );

			// Word-diff chip should appear once the suggestion is loaded.
			await expect(
				suggestedPanel.getByLabel(
					/characters? (added|removed)$|^No change in character count$/
				)
			).toBeVisible();

			// The Accept button should be focused after content generation completes.
			await expect(
				modal.getByRole( 'button', { name: 'Accept' } )
			).toBeFocused();

			// Accept the suggestion.
			await modal.getByRole( 'button', { name: 'Accept' } ).click();

			// Modal closes and the block content is replaced.
			await expect( modal ).toBeHidden();
			await expect( paragraph ).toContainText( MOCKED_RESPONSE );

			// The aiResized attribute should now be true on the paragraph block.
			const aiResized = await page.evaluate( () => {
				const blocks = window.wp.data
					.select( 'core/block-editor' )
					.getBlocks();
				return blocks[ 0 ]?.attributes?.aiResized ?? false;
			} );
			expect( aiResized ).toBe( true );

			// The toolbar group should carry the accent-color modifier.
			await expect(
				page.locator( '.ai-content-resizing-toolbar--has-changes' )
			).toBeVisible();
		} );

		await test.step( 'Shorten action with too few characters shows an error notice without opening the modal', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.createNewPost( {
				title: 'Content Resizing Shorten Error Test',
			} );

			// Fewer than 25 characters so the client-side validation fires.
			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: { content: 'Too few characters.' },
			} );

			await selectFirstParagraph( editor );

			await page
				.getByRole( 'button', { name: 'Resize Content' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Shorten' } ).click();

			// The modal must not open on a client-side validation failure.
			await expect(
				page.getByRole( 'dialog', {
					name: 'Suggested replacement',
					exact: true,
				} )
			).toHaveCount( 0 );

			// The error notice should be registered in the core/notices store.
			const errorNotice = await page.evaluate( () => {
				const notices = window.wp.data
					.select( 'core/notices' )
					.getNotices();
				return notices.find(
					( notice ) => notice.id === 'ai_content_resizing_error'
				);
			} );
			expect( errorNotice ).toBeDefined();
			expect( errorNotice.status ).toBe( 'error' );
		} );

		await test.step( 'Shorten opens the modal when the block meets the minimum length', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await enableExperiment( admin, page, EXPERIMENT_LABEL );

			await admin.createNewPost( {
				title: 'Content Resizing Minimum Length Test',
			} );

			// SAMPLE_PARAGRAPH has more than the 25-character minimum, so Shorten is allowed.
			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: { content: SAMPLE_PARAGRAPH },
			} );

			await selectFirstParagraph( editor );

			await page
				.getByRole( 'button', { name: 'Resize Content' } )
				.click();
			await page.getByRole( 'menuitem', { name: 'Shorten' } ).click();

			// The minimum-length gate passes, so the modal opens.
			const modal = page.getByRole( 'dialog', {
				name: 'Suggested replacement',
				exact: true,
			} );
			await expect( modal ).toBeVisible();

			// The suggested panel renders the exact mocked AI response (await the
			// async generation), and the original panel renders the exact block text.
			await expect(
				modal
					.getByRole( 'region', {
						name: 'Suggested content',
						exact: true,
					} )
					.getByText( MOCKED_RESPONSE, { exact: true } )
			).toHaveText( MOCKED_RESPONSE, { timeout: 15000 } );
			await expect(
				modal
					.getByRole( 'region', {
						name: 'Original content',
						exact: true,
					} )
					.getByText( SAMPLE_PARAGRAPH, { exact: true } )
			).toHaveText( SAMPLE_PARAGRAPH );

			// The Accept button should be focused after content generation completes.
			await expect(
				modal.getByRole( 'button', { name: 'Accept' } )
			).toBeFocused();

			// No client-side validation error notice should be registered.
			const errorNotice = await page.evaluate( () => {
				const notices = window.wp.data
					.select( 'core/notices' )
					.getNotices();
				return notices.find(
					( notice ) => notice.id === 'ai_content_resizing_error'
				);
			} );
			expect( errorNotice ).toBeUndefined();
		} );
	} );

	test( 'Toolbar is hidden when the experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		await disableExperiment( admin, page, EXPERIMENT_LABEL );

		await admin.createNewPost( {
			title: 'Content Resizing Disabled Test',
		} );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: SAMPLE_PARAGRAPH },
		} );

		await selectFirstParagraph( editor );

		await expect(
			page.getByRole( 'button', { name: 'Resize Content' } )
		).toHaveCount( 0 );
	} );
} );
