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
		template = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: `category-${ category.slug }`,
				title: 'Garden category template',
				content:
					'<!-- wp:ai/topic-summary /--><!-- wp:ai/topic-overview /--><!-- wp:ai/topic-timeline /-->',
			},
		} );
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

	async function openTemplate( admin, page ) {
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

	test( 'Generate, publish, regenerate and discard from the block sidebar @firefox', async ( {
		admin,
		page,
		requestUtils,
	}, testInfo ) => {
		await openTemplate( admin, page );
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
		await page.screenshot( {
			path: testInfo.outputPath( 'block-controls.png' ),
			fullPage: true,
		} );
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
		await expect( archive.locator( '.wpai-topic-overview' ) ).toBeVisible();
		await archive.screenshot( {
			path: testInfo.outputPath( 'published-archive.png' ),
			fullPage: true,
		} );
		await page.setViewportSize( { width: 390, height: 844 } );
		await selectBlock( page, 'overview' );
		await expect(
			page.getByRole( 'button', {
				name: 'Regenerate Narrative overview',
				exact: true,
			} )
		).toBeVisible();
		await page.screenshot( {
			path: testInfo.outputPath( 'mobile.png' ),
			fullPage: true,
		} );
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

	test( 'Category screen has no generation panel and shared templates cannot generate @firefox', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'term.php',
			`taxonomy=category&tag_ID=${ category.id }`
		);
		await expect( page.locator( '#ai-topic-review' ) ).toHaveCount( 0 );
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/templates/${ template.id }`,
			params: { force: true },
		} );
		template = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: 'category',
				title: 'Shared category template',
				content: '<!-- wp:ai/topic-summary /-->',
			},
		} );
		await openTemplate( admin, page );
		await selectBlock( page, 'summary' );
		await expect(
			page.getByText(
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
	} );

	test( 'An ineligible category explains why generation is unavailable @firefox', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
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
	} );
	test( 'Provider errors preserve published text and stale tabs can reload @firefox', async ( {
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
			route.fulfill( {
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
		const archive = await page.context().newPage();
		await archive.goto( category.link );
		await expect( archive.locator( '.wpai-topic-summary' ) ).toContainText(
			'Garden report 5'
		);
		await archive.close();
	} );
	test( 'Resolve a non-English category through a numeric template @firefox', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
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
				content: '<!-- wp:ai/topic-summary /-->',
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
	test( 'A delayed generation stays with its category after switching templates @firefox', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const otherCategory = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/categories',
			data: { name: 'Orchard topic', slug: `orchard-${ Date.now() }` },
		} );
		const otherTemplate = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: `category-${ otherCategory.slug }`,
				title: 'Orchard topic template',
				content: '<!-- wp:ai/topic-summary /-->',
			},
		} );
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
			await page.getByRole( 'combobox' ).fill( 'Orchard topic template' );
			await page
				.getByRole( 'option', { name: /Orchard topic template/ } )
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
} );
