/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import { disableExperiment, enableExperiment } from '../../utils/helpers';

const EXPERIMENT_LABEL = 'Editorial Updates';

test.describe( 'Editorial Updates Experiment', () => {
	test.beforeEach( async ( { admin, page } ) => {
		// Enable the Refine Notes Experiment.
		await enableExperiment( admin, page, EXPERIMENT_LABEL );
	} );

	test( 'Button is hidden when there are no notes', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Refine Notes Test' } );

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// The button should NOT be visible initially since there are no notes.
		await expect(
			page.getByRole( 'button', { name: 'Apply Editorial Updates' } )
		).toBeHidden();
	} );

	test( 'Shows the button and runs refinement when pending notes exist', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Refine with Notes Test' } );

		// Add a block to attach a note to.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This <a href="https://example.com">paragraph</a> needs <strong>refinement</strong>.',
			},
		} );
		await editor.saveDraft();

		// Create a note via API and attach it to the block.
		const noteId = await page.evaluate( async () => {
			const postId = window.wp.data
				.select( 'core/editor' )
				.getCurrentPostId();
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const blockClientId = blocks[ 0 ].clientId;

			// Ensure comments are open on the post (draft posts default to closed).
			await window.wp.apiFetch( {
				path: `/wp/v2/posts/${ postId }`,
				method: 'POST',
				data: { comment_status: 'open' },
			} );

			const note = await window.wp.apiFetch( {
				path: '/wp/v2/comments',
				method: 'POST',
				data: {
					post: postId,
					content: 'Make this better.',
					type: 'note',
					status: 'hold',
					meta: {
						wpai_note: true,
					},
				},
			} );

			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( blockClientId, {
					metadata: { noteId: note.id },
				} );

			return note.id;
		} );

		await editor.saveDraft();

		// Track whether refinement has completed so the checkPendingNotes
		// mock can switch from returning a note to returning empty.
		let refinementComplete = false;

		// Mock note for the checkPendingNotes response.
		const mockNote = {
			id: noteId,
			parent: 0,
			content: { rendered: '<p>Make this better.</p>' },
			meta: { wpai_note: true },
		};

		// Intercept all /wp/v2/comments requests to guarantee stable results.
		// WordPress may return 500 for type=note queries in some environments.
		await page.route( /\/wp\/v2\/comments/, async ( route ) => {
			const url = route.request().url();
			const method = route.request().method();
			const hasTypeNote =
				url.includes( 'type=note' ) || url.includes( 'type%3Dnote' );
			const isResolveNote =
				method === 'PUT' && /\/wp\/v2\/comments\/\d+/.test( url );

			if ( hasTypeNote ) {
				// fetchPendingNotes (type=note queries from WP core or hook).
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify(
						refinementComplete ? [] : [ mockNote ]
					),
					headers: {
						'X-WP-Total': refinementComplete ? '0' : '1',
						'X-WP-TotalPages': refinementComplete ? '0' : '1',
					},
				} );
			} else if ( isResolveNote ) {
				// Resolving a note marks refinement complete so that subsequent
				// getEntityRecords calls return [] and the button permanently
				// disappears (not just transiently during the refetch null state).
				refinementComplete = true;
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( { id: noteId, status: 'approve' } ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.reload();

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		// WordPress doesn't persist custom `metadata` keys (like `noteId`)
		// through block serialization. After reload, re-inject the noteId
		// so `refineableBlocks` can find the matching block.
		await page.evaluate( ( id ) => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const blockClientId = blocks[ 0 ].clientId;
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( blockClientId, {
					metadata: { noteId: id },
				} );
		}, noteId );

		// The button should be visible now.
		const refineButton = page.getByRole( 'button', {
			name: 'Apply Editorial Updates',
		} );
		await expect( refineButton ).toBeVisible( { timeout: 10000 } );

		// Set up the ability-request waiter BEFORE clicking so there is no race
		// between the click and the Playwright network listener.  waitForRequest
		// intercepts at the network layer (fetch, XHR, etc.) regardless of how
		// wp.apiFetch internally dispatches the call.
		const abilityRequestPromise = page.waitForRequest(
			( req ) => {
				const url = decodeURIComponent( req.url() );
				return (
					url.includes( 'wp-abilities' ) &&
					url.includes( 'editorial-updates' )
				);
			},
			{ timeout: 15000 }
		);

		// Click the button and check for loading text.
		await refineButton.click();
		// Button accessible name changes while loading, so use a separate locator.
		await expect(
			page.getByRole( 'button', { name: /Refining block/ } )
		).toBeVisible( { timeout: 5000 } );

		// Verify the ability endpoint was called with the block's inline formatting.
		const abilityRequest = await abilityRequestPromise;
		expect( abilityRequest.postDataJSON().input.block_content ).toBe(
			'This <a href="https://example.com">paragraph</a> needs <strong>refinement</strong>.'
		);

		// Verify the block content was updated by the refinement.
		// waitForFunction polls until the update lands (the response is async).
		await page.waitForFunction(
			() => {
				const blocks = window.wp.data
					.select( 'core/block-editor' )
					.getBlocks();
				return ( blocks[ 0 ]?.attributes?.content ?? '' ).includes(
					'refined block content'
				);
			},
			{ timeout: 20000 }
		);

		const blockContent = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			return blocks[ 0 ]?.attributes?.content ?? '';
		} );
		expect( blockContent ).toContain( 'refined block content' );

		// Click the success snackbar's "Review in Revisions" action and
		// verify the visual revisions view opens with its Show changes control.
		const reviewInRevisionsButton = page.getByRole( 'button', {
			name: 'Review in Revisions',
		} );
		await expect( reviewInRevisionsButton ).toBeVisible( {
			timeout: 10000,
		} );
		await reviewInRevisionsButton.click();

		await expect(
			page
				.getByRole( 'region', { name: 'Editor top bar', exact: true } )
				.getByRole( 'button', { name: 'Show changes', exact: true } )
		).toBeVisible( { timeout: 10000 } );
	} );

	test( 'Keeps Editorial Notes and Updates grouped with Content Summarization enabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment( admin, page, 'Editorial Notes' );
		await enableExperiment( admin, page, 'Content Summarization' );

		await admin.createNewPost( {
			title: 'Grouped Editorial Controls Test',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content:
					'This post has enough content to meet the minimum character requirement for the summarization feature and show the editor sidebar controls.',
			},
		} );
		await editor.saveDraft();

		const noteId = await page.evaluate( async () => {
			const postId = window.wp.data
				.select( 'core/editor' )
				.getCurrentPostId();

			await window.wp.apiFetch( {
				path: `/wp/v2/posts/${ postId }`,
				method: 'POST',
				data: { comment_status: 'open' },
			} );

			const note = await window.wp.apiFetch( {
				path: '/wp/v2/comments',
				method: 'POST',
				data: {
					post: postId,
					content: 'Make this clearer.',
					type: 'note',
					status: 'hold',
					meta: {
						wpai_note: true,
					},
				},
			} );

			return note.id;
		} );

		const mockNote = {
			id: noteId,
			parent: 0,
			content: { rendered: '<p>Make this clearer.</p>' },
			meta: { wpai_note: true },
		};

		await page.route( /\/wp\/v2\/comments/, async ( route ) => {
			const url = route.request().url();
			const hasTypeNote =
				url.includes( 'type=note' ) || url.includes( 'type%3Dnote' );

			if ( hasTypeNote ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [ mockNote ] ),
					headers: {
						'X-WP-Total': '1',
						'X-WP-TotalPages': '1',
					},
				} );
				return;
			}

			await route.continue();
		} );

		await page.reload();
		await editor.openDocumentSettingsSidebar();

		// Re-inject noteId after reload.
		await page.evaluate( ( id ) => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();

			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( blocks[ 0 ].clientId, {
					metadata: { noteId: id },
				} );
		}, noteId );

		const notesButton = page.getByRole( 'button', {
			name: 'Generate Editorial Notes',
		} );
		const updatesButton = page.getByRole( 'button', {
			name: 'Apply Editorial Updates',
		} );
		const summaryButton = page.getByRole( 'button', {
			name: 'Generate Summary',
		} );

		await expect( notesButton ).toBeVisible();
		await expect( updatesButton ).toBeVisible( { timeout: 10000 } );
		await expect( summaryButton ).toBeVisible();

		const notesBox = await notesButton.boundingBox();
		const updatesBox = await updatesButton.boundingBox();
		const summaryBox = await summaryButton.boundingBox();

		expect( notesBox ).not.toBeNull();
		expect( updatesBox ).not.toBeNull();
		expect( summaryBox ).not.toBeNull();
		expect( summaryBox.y ).toBeLessThan( notesBox.y );
		expect( notesBox.y ).toBeLessThan( updatesBox.y );
	} );

	test( 'Button is hidden when experiment is disabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Disable the Refine Notes Experiment.
		await disableExperiment( admin, page, EXPERIMENT_LABEL );

		// Create a new post and verify button is absent.
		await admin.createNewPost( { title: 'Disabled Experiment Test' } );

		// Ensure the sidebar is visible.
		await editor.openDocumentSettingsSidebar();

		await expect(
			page.getByRole( 'button', { name: 'Apply Editorial Updates' } )
		).toHaveCount( 0 );
	} );

	test( 'Shows an error snackbar when the refine ability fails', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { title: 'Refine Error Test' } );

		// Add a block with a note.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: 'Content that will fail refinement.',
			},
		} );
		await editor.saveDraft();

		const noteId = await page.evaluate( async () => {
			const postId = window.wp.data
				.select( 'core/editor' )
				.getCurrentPostId();
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const blockClientId = blocks[ 0 ].clientId;

			await window.wp.apiFetch( {
				path: `/wp/v2/posts/${ postId }`,
				method: 'POST',
				data: { comment_status: 'open' },
			} );

			const note = await window.wp.apiFetch( {
				path: '/wp/v2/comments',
				method: 'POST',
				data: {
					post: postId,
					content: 'Fix this.',
					type: 'note',
					status: 'hold',
					meta: { wpai_note: true },
				},
			} );

			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( blockClientId, {
					metadata: { noteId: note.id },
				} );

			return note.id;
		} );

		await editor.saveDraft();

		// Mock note for responses.
		const mockNote = {
			id: noteId,
			parent: 0,
			content: { rendered: '<p>Fix this.</p>' },
			meta: { wpai_note: true },
		};

		// Intercept note queries — always return the note so the button stays visible.
		await page.route( /\/wp\/v2\/comments/, async ( route ) => {
			const url = route.request().url();
			const hasTypeNote =
				url.includes( 'type=note' ) || url.includes( 'type%3Dnote' );

			if ( hasTypeNote ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [ mockNote ] ),
					headers: {
						'X-WP-Total': '1',
						'X-WP-TotalPages': '1',
					},
				} );
			} else if (
				url.includes( 'post=' ) &&
				url.includes( 'per_page=' )
			) {
				// checkPendingNotes: return the note so hasPendingNotes=true.
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [ mockNote ] ),
				} );
			} else {
				await route.continue();
			}
		} );

		// Mock the AI ability call to return a 500 error. Use a URL predicate
		// instead of a regex so the match is reliable regardless of URL encoding.
		await page.route(
			( url ) =>
				url.href.includes( 'wp-abilities' ) &&
				url.href.includes( 'editorial-updates' ),
			async ( route ) => {
				await route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'internal_error',
						message: 'AI service unavailable',
						data: { status: 500 },
					} ),
				} );
			}
		);

		await page.reload();

		await editor.openDocumentSettingsSidebar();

		// Re-inject noteId after reload.
		await page.evaluate( ( id ) => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const blockClientId = blocks[ 0 ].clientId;
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( blockClientId, {
					metadata: { noteId: id },
				} );
		}, noteId );

		const refineButton = page.getByRole( 'button', {
			name: 'Apply Editorial Updates',
		} );
		await expect( refineButton ).toBeVisible( { timeout: 10000 } );

		// Override the ability at the JavaScript level so it always fails.
		// This works regardless of whether wp.abilities or the REST path is used.
		await page.evaluate( () => {
			// Override executeAbility to throw.
			window.wp = window.wp || {};
			window.wp.abilities = window.wp.abilities || {};
			window.wp.abilities.executeAbility = async function () {
				throw Object.assign( new Error( 'AI service unavailable' ), {
					code: 'ability_error_test',
				} );
			};

			// Also override fetch for the REST fallback path.
			const origFetch = window.fetch.bind( window );
			window.fetch = function ( resource, init ) {
				const url =
					typeof resource === 'string'
						? resource
						: ( resource?.url ?? '' );
				const decoded = decodeURIComponent( url );
				if (
					decoded.includes( 'wp-abilities' ) &&
					decoded.includes( 'editorial-updates' )
				) {
					return Promise.resolve(
						new Response(
							JSON.stringify( {
								code: 'internal_error',
								message: 'AI service unavailable',
								data: { status: 500 },
							} ),
							{
								status: 500,
								headers: { 'Content-Type': 'application/json' },
							}
						)
					);
				}
				return origFetch( resource, init );
			};
		} );

		await refineButton.click();

		// Button should return to idle state after the error.
		await expect( refineButton ).toHaveText( 'Apply Editorial Updates', {
			timeout: 15000,
		} );

		// Verify createErrorNotice was called — check the `core/notices` store
		// rather than the DOM, since panel notices (non-snackbar) may not
		// render visibly in all editor environments.
		const errorNotice = await page.evaluate( () => {
			const notices = window.wp.data
				.select( 'core/notices' )
				.getNotices();
			return notices.find(
				( n ) => n.id === 'wpai_editorial_updates_error'
			);
		} );
		expect( errorNotice ).toBeDefined();
		expect( errorNotice.status ).toBe( 'error' );

		// Verify the block content was not changed.
		const blockContent = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			return blocks[ 0 ]?.attributes?.content ?? '';
		} );
		expect( blockContent ).toContain( 'Content that will fail refinement' );
	} );

	test( 'Updates the correct text attribute for different block types', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			title: 'Editorial Updates Attribute Test',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: 'This paragraph needs refinement.',
			},
		} );

		await editor.insertBlock( {
			name: 'core/pullquote',
			attributes: {
				value: 'This pullquote needs refinement.',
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

		const noteIds = await page.evaluate( async () => {
			const postId = window.wp.data
				.select( 'core/editor' )
				.getCurrentPostId();

			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();

			// Verify the post is open for comments.
			await window.wp.apiFetch( {
				path: `/wp/v2/posts/${ postId }`,
				method: 'POST',
				data: { comment_status: 'open' },
			} );

			return Promise.all(
				blocks.map( async ( block ) => {
					// Add a note for the block.
					const note = await window.wp.apiFetch( {
						path: '/wp/v2/comments',
						method: 'POST',
						data: {
							post: postId,
							content: `Improve this ${ block.name }.`,
							type: 'note',
							status: 'hold',
							meta: { ai_note: true },
						},
					} );

					// Link the note to the block.
					window.wp.data
						.dispatch( 'core/block-editor' )
						.updateBlockAttributes( block.clientId, {
							metadata: { noteId: note.id },
						} );

					return note.id;
				} )
			);
		} );

		await editor.saveDraft();

		const mockNotes = noteIds.map( ( noteId ) => ( {
			id: noteId,
			parent: 0,
			content: { rendered: '<p>Improve this block.</p>' },
			meta: { ai_note: true },
		} ) );

		// Track the notes that have been resolved.
		const resolvedNoteIds = new Set();

		// Intercept note queries — always return the note so the button stays visible.
		await page.route( /\/wp\/v2\/comments/, async ( route ) => {
			const url = route.request().url();
			const method = route.request().method();
			const hasTypeNote =
				url.includes( 'type=note' ) || url.includes( 'type%3Dnote' );
			const resolvedNoteMatch =
				method === 'PUT' && url.match( /\/wp\/v2\/comments\/(\d+)/ );

			if ( hasTypeNote ) {
				const pendingNotes = mockNotes.filter(
					( note ) => ! resolvedNoteIds.has( note.id )
				);

				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( pendingNotes ),
					headers: {
						'X-WP-Total': String( pendingNotes.length ),
						'X-WP-TotalPages': pendingNotes.length ? '1' : '0',
					},
				} );
			} else if ( resolvedNoteMatch ) {
				const resolvedNoteId = Number( resolvedNoteMatch[ 1 ] );

				// Mark the note as resolved.
				resolvedNoteIds.add( resolvedNoteId );

				// Mock the note update response.
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						id: resolvedNoteId,
						status: 'approve',
					} ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.reload();
		await editor.openDocumentSettingsSidebar();

		// Re-inject noteIds after reload.
		await page.evaluate( ( ids ) => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();

			blocks.forEach( ( block, index ) => {
				window.wp.data
					.dispatch( 'core/block-editor' )
					.updateBlockAttributes( block.clientId, {
						metadata: { noteId: ids[ index ] },
					} );
			} );
		}, noteIds );

		const refineButton = page.getByRole( 'button', {
			name: 'Apply Editorial Updates',
		} );

		const imageRequest = page.waitForRequest( ( request ) => {
			const url = decodeURIComponent( request.url() );
			return (
				url.includes( 'ai/editorial-updates/run' ) &&
				request.postDataJSON()?.input?.block_type === 'core/image'
			);
		} );

		await expect( refineButton ).toBeVisible();
		await refineButton.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: '3 blocks refined with AI.',
			} )
		).toBeVisible();

		const attributes = await page.evaluate( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.map( ( block ) => block.attributes )
		);

		// Verify the paragraph content was updated.
		expect( attributes[ 0 ].content ).toBe(
			'This is the refined block content.'
		);
		expect( attributes[ 0 ].value ).toBeUndefined();

		// Verify the pullquote content was updated.
		expect( attributes[ 1 ].value ).toBe(
			'This is the refined block content.'
		);
		expect( attributes[ 1 ].content ).toBeUndefined();

		// Verify only the image alt text was refined, with its caption as context.
		const { input } = ( await imageRequest ).postDataJSON();
		expect( input.block_content ).toBe( 'Dog' );
		expect( input.context ).toContain(
			'Image has a visible caption: "Photo by Jane"'
		);
		expect( attributes[ 2 ].alt ).toBe(
			'This is the refined block content.'
		);
	} );
} );

test.describe( 'Editorial Updates Experiment in Template Mode', () => {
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

	test( 'Shows the button and refines post blocks when "Show template" is enabled', async ( {
		admin,
		editor,
		page,
	} ) => {
		await enableExperiment( admin, page, EXPERIMENT_LABEL );

		await admin.createNewPost( {
			title: 'Show Template Editorial Updates Test',
		} );

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: 'This paragraph needs refinement.',
			},
		} );
		await editor.saveDraft();

		// Create a pending note via the API.
		const noteId = await page.evaluate( async () => {
			const postId = window.wp.data
				.select( 'core/editor' )
				.getCurrentPostId();

			// Ensure comments are open on the post (draft posts default to closed).
			await window.wp.apiFetch( {
				path: `/wp/v2/posts/${ postId }`,
				method: 'POST',
				data: { comment_status: 'open' },
			} );

			const note = await window.wp.apiFetch( {
				path: '/wp/v2/comments',
				method: 'POST',
				data: {
					post: postId,
					content: 'Make this better.',
					type: 'note',
					status: 'hold',
					meta: { wpai_note: true },
				},
			} );

			return note.id;
		} );

		const mockNote = {
			id: noteId,
			parent: 0,
			content: { rendered: '<p>Make this better.</p>' },
			meta: { wpai_note: true },
		};

		let refinementComplete = false;

		await page.route( /\/wp\/v2\/comments/, async ( route ) => {
			const url = route.request().url();
			const method = route.request().method();
			const hasTypeNote =
				url.includes( 'type=note' ) || url.includes( 'type%3Dnote' );
			const isResolveNote =
				method === 'PUT' && /\/wp\/v2\/comments\/\d+/.test( url );

			if ( hasTypeNote ) {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify(
						refinementComplete ? [] : [ mockNote ]
					),
					headers: {
						'X-WP-Total': refinementComplete ? '0' : '1',
						'X-WP-TotalPages': refinementComplete ? '0' : '1',
					},
				} );
			} else if ( isResolveNote ) {
				refinementComplete = true;
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						id: noteId,
						status: 'approve',
					} ),
				} );
			} else {
				await route.continue();
			}
		} );

		await page.reload();

		// Enable the template mode.
		await page.getByRole( 'button', { name: 'View', exact: true } ).click();
		await page
			.getByRole( 'menuitemcheckbox', { name: 'Show template' } )
			.click();

		await editor.openDocumentSettingsSidebar();
		await page.getByRole( 'tab', { name: 'Post' } ).click();

		// Wait for the post blocks to render inside `core/post-content`.
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Content' } )
				.getByLabel( 'Block: Paragraph' )
				.first()
		).toBeVisible();

		// Link the note to the post block nested in `core/post-content`.
		await page.evaluate( ( id ) => {
			const blockEditor = window.wp.data.select( 'core/block-editor' );
			const postContentId = blockEditor
				.getBlocksByName( 'core/post-content' )
				.find(
					( clientId ) =>
						blockEditor.getBlockParentsByBlockName(
							clientId,
							'core/query'
						).length === 0
				);
			const [ block ] = blockEditor.getBlocks( postContentId );

			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( block.clientId, {
					metadata: { noteId: id },
				} );
		}, noteId );

		const refineButton = page.getByRole( 'button', {
			name: 'Apply Editorial Updates',
		} );
		await expect( refineButton ).toBeVisible( { timeout: 10000 } );
		await refineButton.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: '1 block refined with AI.',
			} )
		).toBeVisible( { timeout: 20000 } );

		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Content' } )
				.getByLabel( 'Block: Paragraph' )
				.first()
		).toHaveText( 'This is the refined block content.' );
	} );
} );
