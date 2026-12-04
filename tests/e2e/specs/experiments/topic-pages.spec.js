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
	seedCredentials,
} = require( '../../utils/helpers' );

test.describe( 'Topic Pages in the Site Editor', () => {
	let category;
	let posts;
	let template;
	let stylesheet;
	let initialTemplatePostIds;

	test.beforeEach( async ( { requestUtils } ) => {
		category = null;
		posts = [];
		template = null;
		initialTemplatePostIds = null;
		await requestUtils.activatePlugin( 'ai' );
		await requestUtils.activatePlugin( 'ai-provider-for-openai' );
		await seedCredentials( requestUtils );
		const themes = await requestUtils.rest( {
			path: '/wp/v2/themes',
			params: { status: 'active' },
		} );
		stylesheet = themes[ 0 ].stylesheet;
		await requestUtils.activateTheme( 'twentytwentyfive' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: {
				'wpai_feature_topic-pages_enabled': true,
				'wpai_feature_connector-approval_enabled': false,
			},
		} );
		category = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: {
				name: 'Garden Site Editor',
				slug: `garden-editor-${ Date.now() }`,
			},
		} );
		const templates = await requestUtils.rest( {
			path: '/wp/v2/templates',
			params: { context: 'edit' },
		} );
		initialTemplatePostIds = new Set(
			templates
				.filter( ( item ) => item.wp_id )
				.map( ( item ) => item.wp_id )
		);
		for ( let index = 1; index <= 5; index++ ) {
			posts.push(
				await requestUtils.createPost( {
					title: `Garden report ${ index }`,
					content:
						'Residents plant vegetables and share a watering rota in their community garden.',
					status: 'publish',
					categories: [ category.id ],
					date: `2025-01-0${ index }T10:00:00`,
				} )
			);
		}
	} );

	test.afterEach( async ( { requestUtils } ) => {
		if ( initialTemplatePostIds ) {
			const templates = await requestUtils.rest( {
				path: '/wp/v2/templates',
				params: { context: 'edit' },
			} );
			for ( const item of templates ) {
				if (
					item.wp_id &&
					! initialTemplatePostIds.has( item.wp_id )
				) {
					await requestUtils.rest( {
						method: 'DELETE',
						path: `/wp/v2/templates/${ item.id.replace(
							/%/g,
							'%25'
						) }`,
						params: { force: true },
					} );
				}
			}
		}
		for ( const post of posts ?? [] ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/posts/${ post.id }`,
				params: { force: true },
			} );
		}
		if ( category ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ category.id }`,
				params: { force: true },
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { 'wpai_feature_topic-pages_enabled': false },
		} );
		await requestUtils.activateTheme( stylesheet );
	} );

	function escapeRegExp( text ) {
		return text.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	}

	function btn( scope, name ) {
		return scope.getByRole( 'button', { name, exact: true } );
	}

	function topicRoute( termId ) {
		return ( url ) =>
			decodeURIComponent( url.href ).includes(
				`/ai/v1/topic-pages/${ termId }`
			);
	}

	async function createCategoryTemplateUi( admin, page, term ) {
		await admin.visitSiteEditor();
		await btn( page, 'Templates' ).click();
		await btn( page, 'Add Template' ).click();
		// This record query enables WordPress's specific-category choice.
		await page.waitForFunction( () => {
			const categories = window.wp.data
				.select( 'core' )
				.getEntityRecords( 'taxonomy', 'category', {
					per_page: 1,
					_fields: 'id',
					context: 'view',
				} );
			return categories?.length > 0;
		} );
		await btn( page, 'Category Archives' ).click();
		await btn( page, 'Category For a specific item' ).click();
		const [ response ] = await Promise.all( [
			page.waitForResponse(
				( result ) =>
					result.request().method() === 'POST' &&
					decodeURIComponent( result.url() ).includes(
						'/wp/v2/templates'
					) &&
					result.status() === 201
			),
			page
				.getByRole( 'option', {
					name: `${ term.name } ${ term.link }`,
					exact: true,
				} )
				.click(),
		] );
		const created = await response.json();
		expect( created.slug ).toBe( `category-${ term.slug }` );
		await expect(
			page.locator( 'iframe[name="editor-canvas"]' )
		).toBeVisible();
		return created;
	}

	async function createCategoryTemplateRest( requestUtils, term, slug ) {
		return requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: slug ?? `category-${ term.slug }`,
				title: `Category: ${ term.name }`,
			},
		} );
	}

	async function openTemplate( admin, page, requestUtils, item ) {
		if ( ! item ) {
			if ( ! template ) {
				template = await createCategoryTemplateRest(
					requestUtils,
					category
				);
			}
			item = template;
		}
		await admin.visitSiteEditor( {
			postId: item.id,
			postType: 'wp_template',
			canvas: 'edit',
		} );
		const welcome = btn( page, 'Get started' );
		if ( await welcome.isVisible() ) {
			await welcome.click();
		}
		const skip = btn( page, 'Skip' );
		if ( await skip.isVisible() ) {
			await skip.click();
		}
		await expect(
			page.locator( 'iframe[name="editor-canvas"]' )
		).toBeVisible();
	}

	async function selectBlock( page, name ) {
		await page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.locator( `[data-type="ai/topic-${ name }"]` )
			.click();
		const settings = btn( page, 'Settings' );
		if ( ( await settings.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await settings.click();
		}
		const blockTab = page.getByRole( 'tab', {
			name: 'Block',
			exact: true,
		} );
		if ( await blockTab.isVisible() ) {
			await blockTab.click();
		}
		const content = btn( page, 'Topic content' );
		if ( ( await content.getAttribute( 'aria-expanded' ) ) === 'false' ) {
			await content.click();
		}
	}

	async function switchTemplate( page, title ) {
		await page.keyboard.press( 'ControlOrMeta+k' );
		await page.getByRole( 'combobox' ).fill( title );
		await page
			.getByRole( 'option', {
				name: new RegExp( escapeRegExp( title ) ),
			} )
			.click();
	}

	test( 'Settings toggles remove and restore public Topic blocks', async ( {
		admin,
		page,
	} ) => {
		await disableExperiment( admin, page, 'Topic Pages' );
		await page.goto( category.link );
		await expect( page.locator( '.wpai-topic-block' ) ).toHaveCount( 0 );
		await expect(
			page.locator( '.wp-block-post-template > li' )
		).toHaveCount( 5 );
		await enableExperiment( admin, page, 'Topic Pages' );
		await page.goto( category.link );
		await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount( 5 );
	} );

	test( 'Generate, publish, regenerate and discard through the native template flow', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		template = await createCategoryTemplateUi( admin, page, category );
		const archive = await page.context().newPage();
		await archive.goto( category.link );
		await expect(
			archive.locator( 'header.wp-block-template-part' )
		).toBeVisible();
		await expect(
			archive.locator( 'footer.wp-block-template-part' )
		).toBeVisible();
		await expect(
			archive.locator( '.wp-block-post-template > li' )
		).toHaveCount( 5 );
		await expect( archive.locator( '.wpai-topic-summary' ) ).toHaveCount(
			0
		);

		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		await selectBlock( page, 'summary' );
		await btn( page, 'Generate Summary' ).click();
		await expect( canvas.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-summary' ) ).toHaveCount(
			0
		);

		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);

		await selectBlock( page, 'overview' );
		await btn( page, 'Generate Narrative overview' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-overview' ) ).toContainText(
			'Based on selected article excerpts.'
		);
		await expect( canvas.locator( '.wpai-topic-overview' ) ).toContainText(
			'Based on selected article excerpts.'
		);
		await expect( archive.locator( '.wpai-topic-events a' ) ).toHaveCount(
			5
		);

		await page.setViewportSize( { width: 390, height: 844 } );
		await selectBlock( page, 'overview' );
		await expect(
			btn( page, 'Regenerate Narrative overview' )
		).toBeVisible();
		await page.setViewportSize( { width: 960, height: 700 } );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 4 ].id }`,
			data: {
				title: 'Garden report 5 updated',
				content: 'Residents opened another vegetable bed.',
			},
		} );
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'summary' );
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Source articles changed.'
		);
		await btn( page, 'Regenerate Summary' ).click();
		await expect( canvas.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5 updated'
		);
		await archive.reload();
		await expect(
			archive.locator( '.wpai-topic-summary' )
		).not.toContainText( 'Garden report 5 updated' );
		await btn( page, 'Discard preview' ).click();
		await expect( btn( page, 'Discard preview' ) ).toHaveCount( 0 );
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'private' },
		} );
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-block' ) ).toHaveCount( 0 );
		await archive.close();
	} );

	test( 'Category screen, shared templates, and ineligible categories limit generation', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'term.php',
			`taxonomy=category&tag_ID=${ category.id }`
		);
		await expect( page.locator( '#ai-topic-review' ) ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', {
				name: /Generate Summary|Publish section/,
			} )
		).toHaveCount( 0 );

		await admin.visitSiteEditor( {
			postId: 'twentytwentyfive//topic-category',
			postType: 'wp_template',
			canvas: 'edit',
		} );
		await selectBlock( page, 'summary' );
		const settings = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		await expect( settings ).toContainText(
			'Open or create a template for a specific category to generate its topic content.'
		);
		await expect( btn( page, 'Generate Summary' ) ).toHaveCount( 0 );
		await selectBlock( page, 'timeline' );
		await expect( settings ).toContainText(
			'It does not need AI generation.'
		);
		await expect( settings ).toContainText( 'preview its timeline' );
		await expect( settings ).not.toContainText(
			'generate its topic content'
		);

		template = await createCategoryTemplateRest( requestUtils, category );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'draft' },
		} );
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'summary' );
		await expect( btn( page, 'Generate Summary' ) ).toBeDisabled();
		await expect(
			page.locator( '.ai-topic-review .components-notice.is-warning' )
		).toHaveCount( 1 );
		await selectBlock( page, 'timeline' );
		await expect(
			page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.wpai-topic-timeline' )
		).toContainText( 'at least 5 public posts' );
		await expect( settings ).not.toContainText( 'at least 5 public posts' );
	} );

	test( 'Provider errors stay per section and stale tabs can reload', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const route = topicRoute( category.id );
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'summary' );
		await btn( page, 'Generate Summary' ).click();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );

		await page.route( route, ( item ) =>
			item.request().method() !== 'POST'
				? item.continue()
				: item.fulfill( {
						status: 503,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'provider_unavailable',
							message:
								item.request().postDataJSON().section ===
								'overview'
									? 'Overview provider unavailable.'
									: 'Provider unavailable. Try again.',
						} ),
					} )
		);
		await btn( page, 'Regenerate Summary' ).click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Provider unavailable. Try again.'
		);
		await expect(
			page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.wpai-topic-overview' )
		).not.toContainText( 'Provider unavailable. Try again.' );
		await selectBlock( page, 'overview' );
		await expect( page.locator( '.ai-topic-review' ) ).not.toContainText(
			'Provider unavailable. Try again.'
		);
		await btn( page, 'Generate Narrative overview' ).click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Overview provider unavailable.'
		);

		await page.unroute( route );
		await btn( page, 'Generate Narrative overview' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await selectBlock( page, 'summary' );
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Provider unavailable. Try again.'
		);

		const latest = await requestUtils.rest( {
			path: `/ai/v1/topic-pages/${ category.id }`,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/ai/v1/topic-pages/${ category.id }`,
			data: {
				action: 'generate',
				section: 'summary',
				revision: latest.revision,
			},
		} );
		await btn( page, 'Regenerate Summary' ).click();
		await btn( page, 'Load latest version' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		const archive = await page.context().newPage();
		await archive.goto( category.link );
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);
		await archive.close();
	} );

	test( 'A delayed generation stays with its category after switching templates', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const otherCategory = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: 'Orchard topic', slug: `orchard-${ Date.now() }` },
		} );
		for ( const post of posts ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ post.id }`,
				data: { categories: [ category.id, otherCategory.id ] },
			} );
		}
		const otherTemplate = await createCategoryTemplateRest(
			requestUtils,
			otherCategory
		);
		let release;
		const waitForRelease = new Promise( ( resolve ) => {
			release = resolve;
		} );
		let started;
		const waitForRequest = new Promise( ( resolve ) => {
			started = resolve;
		} );
		await page.route( topicRoute( category.id ), async ( item ) => {
			if ( item.request().method() !== 'POST' ) {
				await item.continue();
				return;
			}
			const response = await item.fetch();
			started();
			await waitForRelease;
			await item.fulfill( { response } );
		} );
		try {
			await openTemplate( admin, page, requestUtils );
			await selectBlock( page, 'summary' );
			await btn( page, 'Generate Summary' ).click();
			await waitForRequest;
			await switchTemplate( page, 'Category: Orchard topic' );
			await selectBlock( page, 'summary' );
			await expect( page.locator( '.ai-topic-review' ) ).toContainText(
				otherCategory.name
			);
			release();
			await page.unrouteAll( { behavior: 'wait' } );
			await expect(
				page.locator( '.ai-topic-review' )
			).not.toContainText( category.name );
			await expect(
				page
					.frameLocator( 'iframe[name="editor-canvas"]' )
					.locator( '.wpai-topic-summary' )
			).not.toContainText( 'Garden report' );
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ posts[ 0 ].id }`,
				data: { status: 'private' },
			} );
			await switchTemplate( page, `Category: ${ category.name }` );
			await selectBlock( page, 'summary' );
			await expect( page.locator( '.ai-topic-review' ) ).toContainText(
				'at least 5 public posts'
			);
			await expect( btn( page, 'Publish section' ) ).toBeDisabled();
		} finally {
			release();
			await page.unrouteAll( { behavior: 'wait' } );
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/templates/${ otherTemplate.id }`,
				params: { force: true },
			} );
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ otherCategory.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'Archive blocks follow the active category, enforce five posts, and ignore pagination', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const other = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: 'Space' },
		} );
		try {
			for ( let index = 1; index <= 5; index++ ) {
				posts.push(
					await requestUtils.createPost( {
						title: `Space report ${ index }`,
						content: 'A report about space.',
						status: 'publish',
						categories: [ other.id ],
					} )
				);
			}
			await openTemplate( admin, page, requestUtils );
			await page.goto( category.link );
			await expect( page.locator( '.wpai-topic-events' ) ).toContainText(
				'Garden report'
			);
			await expect(
				page.locator( '.wpai-topic-events' )
			).not.toContainText( 'Space report' );
			await page.goto( other.link );
			await expect( page.locator( '.wpai-topic-events' ) ).toContainText(
				'Space report'
			);
			await expect(
				page.locator( '.wpai-topic-events' )
			).not.toContainText( 'Garden report' );

			const ordinary = await requestUtils.createPost( {
				title: 'An ordinary post with a Topic block',
				status: 'publish',
				content: `<!-- wp:ai/topic-timeline {"termId":${ category.id }} /-->`,
			} );
			posts.push( ordinary );
			await page.goto( ordinary.link );
			await expect( page.locator( '.wpai-topic-block' ) ).toHaveCount(
				0
			);

			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ posts[ 4 ].id }`,
				data: { status: 'draft' },
			} );
			await page.goto( category.link );
			await expect( page.locator( '.wpai-topic-block' ) ).toHaveCount(
				0
			);
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ posts[ 4 ].id }`,
				data: { status: 'publish' },
			} );
			for ( let index = 6; index <= 12; index++ ) {
				posts.push(
					await requestUtils.createPost( {
						title: `Garden report ${ index }`,
						content:
							'Volunteers record the next stage of the garden project.',
						status: 'publish',
						categories: [ category.id ],
						date: `2025-02-${ String( index ).padStart(
							2,
							'0'
						) }T10:00:00`,
					} )
				);
			}
			await page.goto( category.link );
			await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount(
				10
			);
			await page.locator( '.wp-block-query-pagination-next' ).click();
			await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount(
				10
			);
			await expect(
				page.locator( '.wp-block-post-template > li' )
			).toHaveCount( 2 );
		} finally {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ other.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'Invalid drafts show the approved version and layout saving stays independent', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const route = topicRoute( category.id );
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'overview' );
		await btn( page, 'Generate Narrative overview' ).click();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );

		const extra = await requestUtils.createPost( {
			title: 'Extra garden report',
			content: 'The garden expanded its vegetable beds.',
			status: 'publish',
			categories: [ category.id ],
			date: '2025-02-01T10:00:00',
		} );
		posts.push( extra );
		await btn( page, 'Regenerate Narrative overview' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ extra.id }`,
			data: { status: 'private' },
		} );
		const rejected = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				route( new URL( response.url() ) )
		);
		await btn( page, 'Publish section' ).click();
		expect( ( await rejected ).status() ).toBe( 400 );
		await expect( btn( page, 'Publish section' ) ).toBeDisabled();
		await expect(
			page.locator( '.ai-topic-review .components-notice.is-warning' )
		).toHaveCount( 1 );
		await expect(
			page.locator( '.ai-topic-review .components-notice.is-error' )
		).toHaveCount( 0 );
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		await expect( canvas.locator( '.wpai-topic-overview' ) ).toContainText(
			'Showing the published version.'
		);
		await expect( canvas.locator( '.wpai-topic-overview' ) ).toContainText(
			'Garden report 5'
		);
		await expect(
			canvas.locator( '.wpai-topic-overview' )
		).not.toContainText( 'Extra garden report' );

		await btn( page, 'Discard preview' ).click();
		await btn( page, 'Regenerate Narrative overview' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await btn( page, 'Align' ).click();
		await page.getByRole( 'menuitemradio', { name: /Wide width/ } ).click();
		await expect( btn( page, 'Save' ) ).toBeEnabled();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );
		await expect( btn( page, 'Save' ) ).toBeEnabled();
	} );

	test( 'Failed reads retry cleanly and Timeline recovers cached reload errors', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const route = topicRoute( category.id );
		await page.route( route, ( item ) =>
			item.fulfill( {
				status: 503,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'read_unavailable',
					message: 'Could not load the topic.',
				} ),
			} )
		);
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'summary' );
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const summary = canvas.locator( '.wpai-topic-summary' );
		await expect( btn( summary, 'Try again' ) ).toBeVisible();
		await expect(
			page
				.getByRole( 'region', { name: 'Editor settings' } )
				.locator( '.components-notice.is-error' )
		).toHaveCount( 0 );
		await page.unroute( route );
		await btn( summary, 'Try again' ).click();
		await expect( btn( page, 'Generate Summary' ) ).toBeEnabled();

		const extra = await requestUtils.createPost( {
			title: 'Extra garden report',
			content: 'New planting beds.',
			status: 'publish',
			categories: [ category.id ],
			date: '2025-02-01T10:00:00',
		} );
		posts.push( extra );
		await btn( page, 'Generate Summary' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ extra.id }`,
			data: { status: 'private' },
		} );
		let rejected = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				route( new URL( response.url() ) )
		);
		await btn( page, 'Publish section' ).click();
		expect( ( await rejected ).status() ).toBe( 400 );
		await expect( btn( page, 'Publish section' ) ).toBeDisabled();
		await expect( summary ).toContainText(
			'A source used for this section is no longer public'
		);
		await expect( btn( summary, 'Try again' ) ).toHaveCount( 0 );

		await btn( page, 'Regenerate Summary' ).click();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'private' },
		} );
		await page.route( route, ( item ) =>
			item.request().method() === 'GET'
				? item.fulfill( {
						status: 503,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'read_unavailable',
							message: 'Could not reload the topic.',
						} ),
					} )
				: item.continue()
		);
		rejected = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				route( new URL( response.url() ) )
		);
		await btn( page, 'Regenerate Summary' ).click();
		expect( ( await rejected ).status() ).toBe( 400 );
		await expect( btn( page, 'Load latest version' ) ).toBeEnabled();
		await expect( btn( page, 'Regenerate Summary' ) ).toBeDisabled();
		await page.unroute( route );
		await btn( page, 'Load latest version' ).click();
		await expect( btn( page, 'Regenerate Summary' ) ).toBeDisabled();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Published text is hidden.'
		);

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'publish' },
		} );
		await switchTemplate( page, 'Topic category' );
		await page.route( route, ( item ) =>
			item.fulfill( {
				status: 503,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'read_unavailable',
					message: 'Could not reload the topic.',
				} ),
			} )
		);
		await switchTemplate( page, `Category: ${ category.name }` );
		await selectBlock( page, 'timeline' );
		const settings = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		await expect( settings ).toContainText( 'Could not reload the topic.' );
		await expect( btn( settings, 'Load latest version' ) ).toBeEnabled();
		await page.unroute( route );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'private' },
		} );
		await btn( settings, 'Load latest version' ).click();
		await expect( settings ).not.toContainText(
			'Could not reload the topic.'
		);
	} );

	test( 'Resolves numeric and encoded non-English category templates safely', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		category = await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/categories/${ category.id }`,
			data: { name: '庭園', slug: `庭園-${ Date.now() }` },
		} );
		template = await createCategoryTemplateRest(
			requestUtils,
			category,
			`category-${ category.id }`
		);
		await openTemplate( admin, page, requestUtils, template );
		await selectBlock( page, 'summary' );
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			category.name,
			{ timeout: 15000 }
		);
		await expect( btn( page, 'Generate Summary' ) ).toBeEnabled();

		category = await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/categories/${ category.id }`,
			data: { name: 'Café encoded topic', slug: 'caf%c3%a9' },
		} );
		const plainCategory = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: 'Plain cafe topic', slug: 'cafe' },
		} );
		try {
			await createCategoryTemplateRest( requestUtils, category );
			await admin.visitSiteEditor();
			await btn( page, 'Templates' ).click();
			await btn( page, `Category: ${ category.name }` ).first().click();
			await expect(
				page.locator( 'iframe[name="editor-canvas"]' )
			).toBeVisible();
			await selectBlock( page, 'summary' );
			await expect( page.locator( '.ai-topic-review' ) ).toContainText(
				category.name
			);
			await expect(
				page.locator( '.ai-topic-review' )
			).not.toContainText( plainCategory.name );
			await expect( btn( page, 'Generate Summary' ) ).toBeEnabled();
		} finally {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ plainCategory.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'Category permission failures expose no generation controls', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page, requestUtils );
		await page.route( topicRoute( category.id ), ( route ) =>
			route.fulfill( {
				status: 403,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'rest_forbidden',
					message: 'Sorry, you are not allowed to do that.',
					data: { status: 403 },
				} ),
			} )
		);
		await page.reload();
		await selectBlock( page, 'summary' );
		await expect(
			page.getByRole( 'region', { name: 'Editor settings' } )
		).toContainText( 'You need permission to manage this category' );
		await expect( btn( page, 'Generate Summary' ) ).toHaveCount( 0 );
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );
	} );
} );
