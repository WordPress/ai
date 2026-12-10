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

const SUGGESTION =
	'Edit or Delete Your First WordPress Post to Begin Your Blogging Adventure';

/**
 * Opens the Comments screen with two comments and starts a suggestion for the
 * first one. The ability request is held until `releaseRequest()` is called,
 * so the reply form can be moved while it is running.
 *
 * @param {Object} admin        The admin fixture.
 * @param {Object} page         The page fixture.
 * @param {Object} requestUtils The request utils fixture.
 */
async function startHeldSuggestion( admin, page, requestUtils ) {
	await enableExperiment( admin, page, 'Suggest Reply' );

	const post = await requestUtils.createPost( {
		title: 'Test Suggest Reply Form Moves',
		status: 'publish',
	} );

	const firstComment = await requestUtils.createComment( {
		content: 'This is the comment the suggestion is generated for.',
		post: post.id,
	} );
	const secondComment = await requestUtils.createComment( {
		content: 'This is the comment the reply form moves to.',
		post: post.id,
	} );

	await admin.visitAdminPage( 'edit-comments.php' );

	await expect( page.getByRole( 'table' ) ).toBeVisible();

	let releaseRequest;
	const requestPromise = new Promise( ( resolve ) => {
		releaseRequest = resolve;
	} );

	await page.route(
		// The path is URL-encoded when the site uses plain permalinks.
		( url ) =>
			decodeURIComponent( url.href ).includes( 'ai/suggest-reply/run' ),
		async ( route ) => {
			await requestPromise;
			await route.continue();
		}
	);

	// Quick Edit hides the original row while its pending request completes.
	const firstRow = page.getByRole( 'row', { includeHidden: true } ).filter( {
		hasText: firstComment.content.raw,
	} );
	const secondRow = page.getByRole( 'row' ).filter( {
		hasText: secondComment.content.raw,
	} );
	const suggestReplyLink = firstRow.getByRole( 'link', {
		name: 'Suggest a reply to this comment',
		includeHidden: true,
	} );
	const replyTextarea = page.getByRole( 'textbox', {
		name: 'Comment',
		exact: true,
	} );
	// The active comment ID is a hidden field without a user-facing locator.
	const replyCommentId = page.locator( '#replyrow #comment_ID' );

	await firstRow.hover();
	await suggestReplyLink.click();

	await expect( replyCommentId ).toHaveValue( String( firstComment.id ) );
	await expect( replyTextarea ).toBeDisabled();

	return {
		firstComment,
		secondComment,
		firstRow,
		secondRow,
		suggestReplyLink,
		replyTextarea,
		replyCommentId,
		releaseRequest,
	};
}

test.describe( 'Suggest Reply Experiment', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllComments();
	} );

	test( 'Suggests replies on the Comments page and the Activity widget, only into the right form', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Can use the Suggest Reply Experiment on the Comments admin page', async () => {
			await enableExperiment( admin, page, 'Suggest Reply' );

			// Create a new post and comment.
			const post = await requestUtils.createPost( {
				title: 'Test Suggest Reply Experiment',
				status: 'publish',
			} );

			await requestUtils.createComment( {
				content: 'This is a test comment for suggest reply.',
				post: post.id,
			} );

			await admin.visitAdminPage( 'edit-comments.php' );

			await expect( page.getByRole( 'table' ) ).toBeVisible();

			// Row actions are revealed on hover.
			const firstCommentRow = page.getByRole( 'row' ).filter( {
				hasText: 'This is a test comment for suggest reply.',
			} );
			await firstCommentRow.hover();

			const suggestReplyLink = firstCommentRow.getByRole( 'link', {
				name: 'Suggest a reply to this comment',
			} );
			await expect( suggestReplyLink ).toHaveAttribute(
				'aria-label',
				'Suggest a reply to this comment'
			);

			const suggestReplyButton = page.getByRole( 'button', {
				name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
			} );
			await firstCommentRow
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();
			await expect( suggestReplyButton ).toHaveText( 'Suggest Reply' );
			await page
				.getByRole( 'button', { name: 'Cancel', exact: true } )
				.click();
			await expect(
				page.getByRole( 'group', {
					name: 'Reply to Comment',
					exact: true,
				} )
			).not.toBeVisible();
			await firstCommentRow.hover();

			await suggestReplyLink.click();

			await expect(
				page.getByRole( 'group', {
					name: 'Reply to Comment',
					exact: true,
				} )
			).toBeVisible( {
				timeout: 5000,
			} );

			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toBeVisible();

			const replyTextarea = page.getByRole( 'textbox', {
				name: 'Comment',
				exact: true,
			} );
			await expect( replyTextarea ).toBeVisible();
			await expect( replyTextarea ).toHaveValue( SUGGESTION );

			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Regenerate Reply' );

			// Regeneration replaces manual edits and keeps its label.
			await replyTextarea.fill( 'My edited suggestion.' );
			await suggestReplyButton.click();
			await expect( replyTextarea ).toHaveValue( SUGGESTION );
			await expect( suggestReplyButton ).toHaveText( 'Regenerate Reply' );

			// Open the tone dropdown and verify all three options.
			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toBeVisible();
			await page
				.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
				.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toHaveAttribute( 'aria-expanded', 'true' );
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', {
					name: 'Professional',
					exact: true,
				} )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Casual', exact: true } )
			).toBeVisible();

			// Friendly should be selected by default.
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toHaveClass( /is-selected/ );
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toHaveAttribute( 'aria-selected', 'true' );

			await page
				.getByRole( 'button', { name: 'Cancel', exact: true } )
				.click();
			await expect(
				page.getByRole( 'group', {
					name: 'Reply to Comment',
					exact: true,
				} )
			).not.toBeVisible();
			await firstCommentRow.hover();
			await firstCommentRow
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();
			await expect( suggestReplyButton ).toHaveText( 'Suggest Reply' );
		} );

		await test.step( 'Suggest Reply controls are hidden in Quick Edit mode', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await requestUtils.deleteAllComments();

			await enableExperiment( admin, page, 'Suggest Reply' );

			const post = await requestUtils.createPost( {
				title: 'Test Suggest Reply Quick Edit Visibility',
				status: 'publish',
			} );

			await requestUtils.createComment( {
				content: 'This is a test comment for quick edit visibility.',
				post: post.id,
			} );

			await admin.visitAdminPage( 'edit-comments.php' );
			await expect( page.getByRole( 'table' ) ).toBeVisible();

			const firstCommentRow = page.getByRole( 'row' ).filter( {
				hasText: 'This is a test comment for quick edit visibility.',
			} );

			// Row actions are revealed on hover.
			await firstCommentRow.hover();
			await firstCommentRow
				.getByRole( 'button', {
					name: 'Quick edit this comment inline',
				} )
				.click();

			await expect(
				page.getByRole( 'group', { name: 'Edit Comment', exact: true } )
			).toBeVisible( {
				timeout: 5000,
			} );

			// In Quick Edit mode the Suggest Reply controls must be hidden.
			await expect(
				page.getByRole( 'button', {
					name: 'Suggest Reply',
					exact: true,
				} )
			).not.toBeVisible();
			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).not.toBeVisible();
		} );

		await test.step( 'Can use the Suggest Reply Experiment on the Activity dashboard widget', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await requestUtils.deleteAllComments();

			await enableExperiment( admin, page, 'Suggest Reply' );

			// Create a new post and comment so the Activity widget has content.
			const post = await requestUtils.createPost( {
				title: 'Test Suggest Reply Activity Widget',
				status: 'publish',
			} );

			await requestUtils.createComment( {
				content: 'This is an activity widget test comment.',
				post: post.id,
			} );

			await admin.visitAdminPage( 'index.php' );

			const activityWidget = page.getByRole( 'region', {
				name: 'Activity',
				exact: true,
			} );
			await expect( activityWidget ).toBeVisible( { timeout: 10000 } );

			// Row actions are revealed on hover.
			const firstCommentItem = activityWidget
				.getByRole( 'listitem' )
				.filter( {
					hasText: 'This is an activity widget test comment.',
				} );
			await expect( firstCommentItem ).toBeVisible( { timeout: 10000 } );
			await firstCommentItem.hover();

			const suggestReplyLink = firstCommentItem.getByRole( 'link', {
				name: 'Suggest a reply to this comment',
			} );
			await expect( suggestReplyLink ).toHaveAttribute(
				'aria-label',
				'Suggest a reply to this comment'
			);

			await suggestReplyLink.click();

			await expect(
				page.getByRole( 'group', {
					name: 'Reply to Comment',
					exact: true,
				} )
			).toBeVisible( {
				timeout: 5000,
			} );

			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toBeVisible();

			const replyTextarea = page.getByRole( 'textbox', {
				name: 'Comment',
				exact: true,
			} );
			await expect( replyTextarea ).toBeVisible();
			await expect( replyTextarea ).toHaveValue( SUGGESTION );

			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Regenerate Reply' );

			// Open the tone dropdown and verify all three options.
			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toBeVisible();
			await page
				.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
				.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Change reply tone',
					exact: true,
				} )
			).toHaveAttribute( 'aria-expanded', 'true' );
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', {
					name: 'Professional',
					exact: true,
				} )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Casual', exact: true } )
			).toBeVisible();

			// Friendly should be selected by default.
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toHaveClass( /is-selected/ );
			await expect(
				page.getByRole( 'button', { name: /Friendly$/ } )
			).toHaveAttribute( 'aria-selected', 'true' );

			// Close the reply form using the Cancel button.
			await page
				.getByRole( 'button', { name: 'Cancel', exact: true } )
				.click();
			await expect(
				page.getByRole( 'group', {
					name: 'Reply to Comment',
					exact: true,
				} )
			).not.toBeVisible();
			await firstCommentItem.hover();
			await firstCommentItem
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Suggest Reply' );
		} );

		await test.step( 'Does not insert a suggestion into the reply form of another comment', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await requestUtils.deleteAllComments();

			const {
				secondComment,
				secondRow,
				suggestReplyLink,
				replyTextarea,
				replyCommentId,
				releaseRequest,
			} = await startHeldSuggestion( admin, page, requestUtils );

			// Move the reply form to the second comment before the suggestion arrives.
			await secondRow.hover();
			await secondRow
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();

			await expect( replyCommentId ).toHaveValue(
				String( secondComment.id )
			);

			// The second comment's reply form is usable right away.
			await expect( replyTextarea ).toBeEnabled();
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Suggest Reply' );

			releaseRequest();

			// The link returns to its idle text once the request has finished.
			await expect( suggestReplyLink ).toHaveText( 'Suggest reply' );

			await expect( replyCommentId ).toHaveValue(
				String( secondComment.id )
			);
			await expect( replyTextarea ).toHaveValue( '' );
		} );

		await test.step( 'Inserts the suggestion when the reply form returns to its comment', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await requestUtils.deleteAllComments();

			const {
				firstComment,
				secondComment,
				firstRow,
				secondRow,
				suggestReplyLink,
				replyTextarea,
				replyCommentId,
				releaseRequest,
			} = await startHeldSuggestion( admin, page, requestUtils );

			await secondRow.hover();
			await secondRow
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();

			await expect( replyCommentId ).toHaveValue(
				String( secondComment.id )
			);
			await expect( replyTextarea ).toBeEnabled();

			await firstRow.hover();
			await firstRow
				.getByRole( 'button', {
					name: 'Reply to this comment',
					exact: true,
				} )
				.click();

			await expect( replyCommentId ).toHaveValue(
				String( firstComment.id )
			);

			// The form is locked again because the request is still running.
			await expect( replyTextarea ).toBeDisabled();
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Generating…' );

			releaseRequest();

			await expect( suggestReplyLink ).toHaveText( 'Suggest reply' );
			await expect( replyTextarea ).toBeEnabled();
			await expect( replyTextarea ).toHaveValue( SUGGESTION );
			await expect(
				page.getByRole( 'button', {
					name: /^(Suggest Reply|Regenerate Reply|Generating…)$/,
				} )
			).toHaveText( 'Regenerate Reply' );
		} );

		await test.step( 'Does not insert a suggestion into the Quick Edit form of the same comment', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await requestUtils.deleteAllComments();

			// Without animations the form switches to Quick Edit without ever
			// being hidden.
			await page.addInitScript( () => {
				window.addEventListener( 'DOMContentLoaded', () => {
					if ( window.jQuery ) {
						window.jQuery.fx.off = true;
					}
				} );
			} );

			const {
				firstRow,
				suggestReplyLink,
				replyTextarea,
				releaseRequest,
			} = await startHeldSuggestion( admin, page, requestUtils );

			await firstRow.hover();
			await firstRow
				.getByRole( 'button', {
					name: 'Quick edit this comment inline',
				} )
				.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Update Comment',
					exact: true,
				} )
			).toBeVisible();
			await expect( replyTextarea ).toBeEnabled();

			releaseRequest();

			await expect( suggestReplyLink ).toHaveText( 'Suggest reply' );
			await expect( replyTextarea ).toHaveValue(
				'This is the comment the suggestion is generated for.'
			);
		} );
	} );

	test( 'Ensure the Suggest Reply Experiment UI is not visible when the experiment is disabled', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await disableExperiment( admin, page, 'Suggest Reply' );

		const post = await requestUtils.createPost( {
			title: 'Test Suggest Reply Experiment Disabled',
			status: 'publish',
		} );

		await requestUtils.createComment( {
			content: 'This is a comment for experiment disable test.',
			post: post.id,
		} );

		await admin.visitAdminPage( 'edit-comments.php' );

		await expect( page.getByRole( 'table' ) ).toBeVisible();

		await page
			.getByRole( 'row' )
			.filter( {
				hasText: 'This is a comment for experiment disable test.',
			} )
			.hover();

		await expect(
			page.getByRole( 'link', {
				name: 'Suggest a reply to this comment',
			} )
		).toHaveCount( 0 );
	} );
} );
