/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const { seedCredentials } = require( '../../utils/helpers' );

test.describe( 'Topic Pages in the Site Editor', () => {
	let category;
	let posts;
	let template;
	let stylesheet;

	test.beforeEach( async ( { requestUtils } ) => {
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
		posts = [];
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
		template = null;
	} );

	test.afterEach( async ( { requestUtils } ) => {
		if ( template ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/templates/${ template.id }`,
				params: { force: true },
			} );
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

	async function createCategoryTemplate( admin, page, term ) {
		await admin.visitSiteEditor();
		await page
			.getByRole( 'button', { name: 'Templates', exact: true } )
			.click();
		await page
			.getByRole( 'button', { name: 'Add Template', exact: true } )
			.click();
		await page
			.getByRole( 'button', {
				name: 'Category Archives',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'button', {
				name: 'Category For a specific item',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'option', {
				name: `${ term.name } ${ term.link }`,
				exact: true,
			} )
			.click();
		await expect(
			page.locator( 'iframe[name="editor-canvas"]' )
		).toBeVisible();
		return { id: `twentytwentyfive//category-${ term.slug }` };
	}

	async function openTemplate( admin, page ) {
		if ( ! template ) {
			template = await createCategoryTemplate( admin, page, category );
			return;
		}
		await admin.visitSiteEditor( {
			postId: template.id,
			postType: 'wp_template',
			canvas: 'edit',
		} );
		const welcome = page.getByRole( 'button', {
			name: 'Get started',
			exact: true,
		} );
		if ( await welcome.isVisible() ) {
			await welcome.click();
		}
		const skip = page.getByRole( 'button', { name: 'Skip', exact: true } );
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
		const settings = page.getByRole( 'button', {
			name: 'Settings',
			exact: true,
		} );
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
		const content = page.getByRole( 'button', {
			name: 'Topic content',
			exact: true,
		} );
		if ( ( await content.getAttribute( 'aria-expanded' ) ) === 'false' ) {
			await content.click();
		}
	}

	test( 'Generate, publish, regenerate and discard from the block sidebar', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		const publicPage = await page.context().newPage();
		await publicPage.goto( category.link );
		await expect(
			publicPage.locator( 'header.wp-block-template-part' )
		).toBeVisible();
		await expect(
			publicPage.locator( 'footer.wp-block-template-part' )
		).toBeVisible();
		await expect(
			publicPage.locator( '.wp-block-post-template > li' )
		).toHaveCount( 5 );
		await publicPage.close();
		await selectBlock( page, 'summary' );
		await page
			.getByRole( 'button', { name: 'Generate Summary', exact: true } )
			.click();
		await expect(
			page
				.locator( '.ai-topic-review' )
				.getByText(
					'Preview ready. Publish this section when you have reviewed it.',
					{ exact: true }
				)
		).toBeVisible();
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		await expect( canvas.locator( '.wpai-topic-summary' ) ).toContainText(
			'Private preview'
		);
		const archive = await page.context().newPage();
		await archive.goto( category.link );
		await expect( archive.locator( '.wpai-topic-summary' ) ).toHaveCount(
			0
		);
		await page
			.getByRole( 'button', { name: 'Publish section', exact: true } )
			.click();
		await expect(
			page
				.locator( '.ai-topic-review' )
				.getByText( 'Section published.', { exact: true } )
		).toBeVisible();
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);
		await selectBlock( page, 'overview' );
		await page
			.getByRole( 'button', {
				name: 'Generate Narrative overview',
				exact: true,
			} )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeEnabled();
		await page
			.getByRole( 'button', { name: 'Publish section', exact: true } )
			.click();
		await expect(
			page
				.locator( '.ai-topic-review' )
				.getByText( 'Section published.', { exact: true } )
		).toBeVisible();
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-overview' ) ).toContainText(
			'Based on selected article excerpts.'
		);
		await expect( canvas.locator( '.wpai-topic-overview' ) ).toContainText(
			'Based on selected article excerpts.'
		);
		await page.setViewportSize( { width: 390, height: 844 } );
		await selectBlock( page, 'overview' );
		await expect(
			page.getByRole( 'button', {
				name: 'Regenerate Narrative overview',
				exact: true,
			} )
		).toBeVisible();
		await page.setViewportSize( { width: 960, height: 700 } );
		await expect( archive.locator( '.wpai-topic-events a' ) ).toHaveCount(
			5
		);
		await selectBlock( page, 'summary' );
		await page
			.getByRole( 'button', { name: 'Regenerate Summary', exact: true } )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Discard preview', exact: true } )
		).toBeEnabled();
		await page
			.getByRole( 'button', { name: 'Discard preview', exact: true } )
			.click();
		await expect(
			page
				.locator( '.ai-topic-review' )
				.getByText( 'Preview discarded.', { exact: true } )
		).toBeVisible();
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

	test( 'Category screen has no generation panel and shared templates cannot generate', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'term.php',
			`taxonomy=category&tag_ID=${ category.id }`
		);
		await expect( page.locator( '#ai-topic-review' ) ).toHaveCount( 0 );
		await admin.visitSiteEditor( {
			postId: 'twentytwentyfive//topic-category',
			postType: 'wp_template',
			canvas: 'edit',
		} );
		await selectBlock( page, 'summary' );
		await expect(
			page
				.getByRole( 'region', { name: 'Editor settings' } )
				.getByText(
					'Open or create a template for a specific category to generate its topic content.',
					{ exact: true }
				)
		).toBeVisible();
		await expect(
			page.getByRole( 'button', {
				name: 'Generate Summary',
				exact: true,
			} )
		).toHaveCount( 0 );
		await selectBlock( page, 'timeline' );
		const settings = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		await expect( settings ).toContainText(
			'It does not need AI generation.'
		);
		await expect( settings ).not.toContainText(
			'Generate and publish its content'
		);
		await expect( settings ).toContainText( 'preview its timeline' );
		await expect( settings ).not.toContainText(
			'generate its topic content'
		);
	} );

	test( 'An ineligible category explains why generation is unavailable', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'draft' },
		} );
		await openTemplate( admin, page );
		await selectBlock( page, 'summary' );
		await expect(
			page.getByRole( 'button', {
				name: 'Generate Summary',
				exact: true,
			} )
		).toBeDisabled();
		await expect(
			page.locator( '.ai-topic-review .components-notice' )
		).toBeVisible();
		await selectBlock( page, 'timeline' );
		await expect(
			page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.wpai-topic-timeline' )
		).toContainText( 'at least 5 public posts' );
		await expect(
			page.getByRole( 'region', { name: 'Editor settings' } )
		).toContainText( 'at least 5 public posts' );
		await expect(
			page.getByRole( 'region', { name: 'Editor settings' } )
		).not.toContainText( 'generate its topic content' );
	} );
	test( 'Provider errors preserve published text and stale tabs can reload', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		await selectBlock( page, 'summary' );
		await page
			.getByRole( 'button', { name: 'Generate Summary', exact: true } )
			.click();
		await page
			.getByRole( 'button', { name: 'Publish section', exact: true } )
			.click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Section published.'
		);
		const match = ( url ) =>
			decodeURIComponent( url.toString() ).includes(
				`/ai/v1/topic-pages/${ category.id }`
			);
		await page.route( match, ( route ) =>
			route.request().method() !== 'POST'
				? route.continue()
				: route.fulfill( {
						status: 503,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'provider_unavailable',
							message: 'Provider unavailable. Try again.',
						} ),
				  } )
		);
		await page
			.getByRole( 'button', { name: 'Regenerate Summary', exact: true } )
			.click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Provider unavailable. Try again.'
		);
		await expect(
			page.getByRole( 'button', {
				name: 'Regenerate Summary',
				exact: true,
			} )
		).toBeEnabled();
		await expect(
			page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.wpai-topic-overview' )
		).not.toContainText( 'Provider unavailable. Try again.' );
		await selectBlock( page, 'overview' );
		await expect( page.locator( '.ai-topic-review' ) ).not.toContainText(
			'Provider unavailable. Try again.'
		);
		await selectBlock( page, 'summary' );
		await page.unroute( match );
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
		await page
			.getByRole( 'button', { name: 'Regenerate Summary', exact: true } )
			.click();
		await expect(
			page.getByRole( 'button', {
				name: 'Load latest version',
				exact: true,
			} )
		).toBeVisible();
		await page
			.getByRole( 'button', { name: 'Load latest version', exact: true } )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeEnabled();
		await expect(
			page.getByRole( 'button', {
				name: 'Regenerate Summary',
				exact: true,
			} )
		).toBeFocused();
		const archive = await page.context().newPage();
		await archive.goto( category.link );
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);
		await archive.close();
	} );
	test( 'Resolve a non-English category through a numeric template', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		category = await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/categories/${ category.id }`,
			data: { name: '庭園', slug: `庭園-${ Date.now() }` },
		} );
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/templates/${ template.id }`,
			params: { force: true },
		} );
		template = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: `category-${ category.id }`,
				title: 'Japanese category',
			},
		} );
		await openTemplate( admin, page );
		await selectBlock( page, 'summary' );
		await expect(
			page.getByRole( 'button', {
				name: 'Generate Summary',
				exact: true,
			} )
		).toBeEnabled();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			category.name
		);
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
		const otherTemplate = await createCategoryTemplate(
			admin,
			page,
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
		const topicRoute = ( url ) =>
			decodeURIComponent( url.href ).includes(
				`/ai/v1/topic-pages/${ category.id }`
			);
		await page.route( topicRoute, async ( route ) => {
			if ( route.request().method() !== 'POST' ) {
				await route.continue();
				return;
			}
			const response = await route.fetch();
			started();
			await waitForRelease;
			await route.fulfill( { response } );
		} );
		try {
			await openTemplate( admin, page );
			await selectBlock( page, 'summary' );
			await page
				.getByRole( 'button', {
					name: 'Generate Summary',
					exact: true,
				} )
				.click();
			await waitForRequest;
			await page.keyboard.press( 'ControlOrMeta+k' );
			await page
				.getByRole( 'combobox' )
				.fill( 'Category: Orchard topic' );
			await page
				.getByRole( 'option', { name: /Category: Orchard topic/ } )
				.click();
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
			const state = await requestUtils.rest( {
				path: `/ai/v1/topic-pages/${ category.id }`,
			} );
			expect( state.sections.summary.draft ).toBeTruthy();
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ posts[ 0 ].id }`,
				data: { status: 'private' },
			} );
			await page.keyboard.press( 'ControlOrMeta+k' );
			await page
				.getByRole( 'combobox' )
				.fill( `Category: ${ category.name }` );
			await page
				.getByRole( 'option', {
					name: new RegExp( `Category: ${ category.name }` ),
				} )
				.click();
			await selectBlock( page, 'summary' );
			await expect( page.locator( '.ai-topic-review' ) ).toContainText(
				'at least 5 public posts'
			);
			await expect(
				page.getByRole( 'button', {
					name: 'Publish section',
					exact: true,
				} )
			).toBeDisabled();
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
	test( 'Blocks follow the current category archive and stay hidden on ordinary posts', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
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
			await page.goto( category.link );
			await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount(
				5
			);
			await expect( page.locator( '.wpai-topic-events' ) ).toContainText(
				'Garden report'
			);
			await expect(
				page.locator( '.wpai-topic-events' )
			).not.toContainText( 'Space report' );
			await page.goto( other.link );
			await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount(
				5
			);
			await expect( page.locator( '.wpai-topic-events' ) ).toContainText(
				'Space report'
			);
			await expect(
				page.locator( '.wpai-topic-events' )
			).not.toContainText( 'Garden report' );
			const post = await requestUtils.createPost( {
				title: 'An ordinary post with a Topic block',
				status: 'publish',
				content: `<!-- wp:ai/topic-timeline {"termId":${ category.id }} /-->`,
			} );
			posts.push( post );
			await page.goto( post.link );
			await expect( page.locator( '.wpai-topic-block' ) ).toHaveCount(
				0
			);
		} finally {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ other.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'Requires five public posts and keeps timeline sampling separate from archive pagination', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 4 ].id }`,
			data: { status: 'draft' },
		} );
		await page.goto( category.link );
		await expect( page.locator( '.wpai-topic-block' ) ).toHaveCount( 0 );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 4 ].id }`,
			data: { status: 'publish' },
		} );
		await page.reload();
		await expect( page.locator( '.wpai-topic-events a' ) ).toHaveCount( 5 );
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
		await page.reload();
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
	} );
	test( 'Invalid drafts show the approved version and layout saving stays independent', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await openTemplate( admin, page );
		await selectBlock( page, 'overview' );
		await page
			.getByRole( 'button', {
				name: 'Generate Narrative overview',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'button', { name: 'Publish section', exact: true } )
			.click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Section published.'
		);
		const extra = await requestUtils.createPost( {
			title: 'Extra garden report',
			content: 'The garden expanded its vegetable beds.',
			status: 'publish',
			categories: [ category.id ],
			date: '2025-02-01T10:00:00',
		} );
		posts.push( extra );
		await page
			.getByRole( 'button', {
				name: 'Regenerate Narrative overview',
				exact: true,
			} )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeEnabled();
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ extra.id }`,
			data: { status: 'private' },
		} );
		await page.reload();
		await selectBlock( page, 'overview' );
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Preview needs regeneration.'
		);
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeDisabled();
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
		await page
			.getByRole( 'button', { name: 'Discard preview', exact: true } )
			.click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Preview discarded.'
		);
		await page
			.getByRole( 'button', {
				name: 'Regenerate Narrative overview',
				exact: true,
			} )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeEnabled();
		// Change layout through the native toolbar without saving it.
		await page
			.getByRole( 'button', { name: 'Align', exact: true } )
			.click();
		await page.getByRole( 'menuitemradio', { name: /Wide width/ } ).click();
		await expect(
			page.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeEnabled();
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toBeEnabled();
		await page
			.getByRole( 'button', { name: 'Publish section', exact: true } )
			.click();
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			'Section published.'
		);
		await expect(
			page.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeEnabled();
	} );

	test( 'Category permission failures expose no generation controls', async ( {
		admin,
		page,
	} ) => {
		await openTemplate( admin, page );
		await page.route(
			( url ) =>
				decodeURIComponent( url.href ).includes(
					`/ai/v1/topic-pages/${ category.id }`
				),
			( route ) =>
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
		await expect(
			page.getByRole( 'button', {
				name: 'Generate Summary',
				exact: true,
			} )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: 'Publish section', exact: true } )
		).toHaveCount( 0 );
	} );
} );
