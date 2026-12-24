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

	function btn( scope, name ) {
		return scope.getByRole( 'button', { name, exact: true } );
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
		await page
			.getByRole( 'button', { name: /^Category Archives\b/ } )
			.click();
		await page
			.getByRole( 'button', { name: /Category For a specific item/i } )
			.click();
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

	async function createCategoryTemplateRest( requestUtils, term ) {
		return requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/templates',
			data: {
				slug: `category-${ term.slug }`,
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
		// Keep generation pending while switching blocks to check the shared request lock.
		let release;
		const pending = new Promise( ( resolve ) => ( release = resolve ) );
		await page.route(
			/topic-pages(?:\/|%2F)\d+/i,
			async ( route ) => {
				await pending;
				await route.continue();
			},
			{ times: 1 }
		);
		try {
			const generate = btn( page, 'Generate summary' );
			await expect( generate ).toHaveText( 'Generate summary' );
			await generate.click();
			await expect(
				canvas.locator( '.wpai-topic-summary .components-spinner' )
			).toBeVisible();
			await selectBlock( page, 'overview' );
			await expect( btn( page, 'Generate overview' ) ).toBeDisabled();
			await expect(
				canvas.locator( '.wpai-topic-block .components-spinner' )
			).toHaveCount( 1 );
		} finally {
			release();
		}
		await selectBlock( page, 'summary' );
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
		await btn( page, 'Generate overview' ).click();
		await expect( btn( page, 'Publish section' ) ).toBeEnabled();
		await btn( page, 'Publish section' ).click();
		await expect( btn( page, 'Publish section' ) ).toHaveCount( 0 );
		await archive.reload();
		await expect( archive.locator( '.wpai-topic-overview' ) ).toContainText(
			'Based on selected article excerpts.'
		);
		await expect( archive.locator( '.wpai-topic-events a' ) ).toHaveCount(
			5
		);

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
		await btn( page, 'Regenerate summary' ).click();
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
		await expect(
			page.getByRole( 'button', {
				name: /Generate summary|Publish section/,
			} )
		).toHaveCount( 0 );

		await page
			.getByRole( 'link', { name: 'Open Templates in the Site Editor' } )
			.click();
		await expect( btn( page, 'Add Template' ) ).toBeVisible();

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
		await expect( btn( page, 'Generate summary' ) ).toHaveCount( 0 );

		template = await createCategoryTemplateRest( requestUtils, category );
		await admin.visitAdminPage(
			'term.php',
			`taxonomy=category&tag_ID=${ category.id }`
		);
		await page
			.getByRole( 'link', {
				name: 'Edit category template in the Site Editor',
			} )
			.click();
		await selectBlock( page, 'summary' );
		await expect( page.locator( '.ai-topic-review' ) ).toContainText(
			category.name
		);
		await expect( btn( page, 'Generate summary' ) ).toBeEnabled();

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ posts[ 0 ].id }`,
			data: { status: 'draft' },
		} );
		await openTemplate( admin, page, requestUtils );
		await selectBlock( page, 'summary' );
		await expect( btn( page, 'Generate summary' ) ).toBeDisabled();
		await expect(
			page.locator( '.ai-topic-review .components-notice.is-warning' )
		).toHaveCount( 1 );
	} );

	test( 'Separate categories stay isolated and keep archive pagination working', async ( {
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
} );
