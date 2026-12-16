/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	clearCredentials,
	disableAllFeatures,
	seedCredentials,
	visitConnectorsPage,
	visitSettingsPage,
} = require( '../../utils/helpers' );

/**
 * The tools the "Write and publish" use case turns on.
 *
 * Content Gap Suggestions is only part of it where an analytics source is
 * connected, which the test site always has.
 */
const WRITE_AND_PUBLISH_TOOLS = [
	'title-generation',
	'excerpt-generation',
	'meta-description',
	'slug-generation',
	'summarization',
	'block-container-label-generation',
	'content-gap-suggestions',
];

/**
 * How many tools "Write and publish" turns on, for the counts the guide shows.
 */
const WRITE_AND_PUBLISH_COUNT = WRITE_AND_PUBLISH_TOOLS.length;

/**
 * Puts the Get started guide back to its state on a new install.
 *
 * @param {Object} requestUtils The requestUtils fixture from the test context.
 */
async function resetGuide( requestUtils ) {
	await disableAllFeatures( requestUtils );
	await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/settings',
		data: {
			wpai_onboarding_use_cases: [],
			wpai_onboarding_enabled_features: [],
			wpai_onboarding_completed: false,
		},
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/users/me',
		data: { meta: { wpai_onboarding_guide_hidden: false } },
	} );
}

/**
 * Reads the site settings over REST.
 *
 * @param {Object} requestUtils The requestUtils fixture from the test context.
 * @return {Promise<Object>} The site settings.
 */
async function getSettings( requestUtils ) {
	return requestUtils.rest( { method: 'GET', path: '/wp/v2/settings' } );
}

/**
 * Holds back the request that saves the site settings, the way a slow site would.
 *
 * @param {Object} page The page fixture from the test context.
 * @return {Promise<() => void>} A function that lets the save go through.
 */
async function holdSettingsSave( page ) {
	let release = () => {};
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );

	await page.route(
		( url ) => /wp\/v2\/settings/.test( decodeURIComponent( url.href ) ),
		async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await held;
			}
			await route.fallback();
		}
	);

	return release;
}

test.describe( 'Get started guide', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await seedCredentials( requestUtils );
		await resetGuide( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await seedCredentials( requestUtils );
		await resetGuide( requestUtils );
	} );

	test( 'Asks for an AI provider and notices one being connected', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Starts by asking for an AI provider', async () => {
			await clearCredentials( requestUtils );
			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await expect(
				guide.getByRole( 'heading', {
					name: "I'm Wapuu, your guide. First stop: an AI provider.",
				} )
			).toBeVisible();
			await expect(
				guide.getByRole( 'link', { name: 'Choose a provider' } )
			).toHaveAttribute( 'href', /options-connectors\.php/ );

			// Some tools, such as the ones for developers, work without a
			// provider, so Wapuu does not claim that every tool needs one.
			await expect(
				guide.getByText(
					'Most tools here send their requests to a provider such as Anthropic, Google, or OpenAI.'
				)
			).toBeVisible();
			await expect( guide.getByText( 'Every tool here' ) ).toBeHidden();

			// The step tracker shows where you are without looking clickable.
			await expect(
				guide.locator(
					'.ai-get-started__step.is-current .ai-get-started__step-number'
				)
			).toHaveCSS( 'background-color', 'rgba(0, 0, 0, 0)' );

			// Quiet actions use the page's underlined link style.
			await expect(
				guide.getByRole( 'button', { name: 'Hide guide' } )
			).toHaveCSS( 'text-decoration-line', 'underline' );

			// The guide replaces the provider notice instead of doubling it.
			await expect(
				page.getByText(
					'The AI plugin requires a valid AI Connector to function properly'
				)
			).toBeHidden();
		} );

		await test.step( 'Wapuu stays on the Connectors screen and notices a new provider', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await clearCredentials( requestUtils );
			await visitConnectorsPage( admin );

			const toolbarItem = page.locator( '#wp-admin-bar-wpai-guide' );

			await expect( toolbarItem ).toContainText(
				"Step 1 of 3: connect a provider below. I'll wait here."
			);

			// Wapuu takes the place of the decoration in core's AI plugin banner.
			const guideStyles = await page
				.locator( '#wpai-onboarding-guide-inline-css' )
				.textContent();
			expect( guideStyles ).toContain( '.ai-plugin-callout__decoration' );

			// A provider is connected, and the screen's site settings pick it up
			// the way they do when a key is saved from this screen.
			await seedCredentials( requestUtils );
			await page.evaluate( () =>
				window.wp.data
					.dispatch( 'core' )
					.invalidateResolution( 'getEntityRecord', [
						'root',
						'site',
					] )
			);

			// The message changes without a reload and points to step two.
			await expect( toolbarItem ).toContainText(
				'Next: tell me what to help with'
			);
			await expect( toolbarItem.getByRole( 'menuitem' ) ).toHaveAttribute(
				'href',
				/options-general\.php\?page=ai-wp-admin/
			);
		} );

		await test.step( 'Wapuu notices a provider whose plugin was not active when the screen opened', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			const providerPlugin =
				'/wp/v2/plugins/ai-provider-for-google/plugin';

			// A new site has no provider plugin. The Connectors screen installs
			// and activates one, and saves its key, all without a reload.
			await clearCredentials( requestUtils );
			await requestUtils.rest( {
				method: 'PUT',
				path: providerPlugin,
				data: { status: 'inactive' },
			} );

			try {
				await visitConnectorsPage( admin );

				const toolbarItem = page.locator( '#wp-admin-bar-wpai-guide' );

				await expect( toolbarItem ).toContainText(
					"Step 1 of 3: connect a provider below. I'll wait here."
				);

				await requestUtils.rest( {
					method: 'PUT',
					path: providerPlugin,
					data: { status: 'active' },
				} );
				await seedCredentials( requestUtils, [ 'google' ] );
				await page.evaluate( () =>
					window.wp.data
						.dispatch( 'core' )
						.invalidateResolution( 'getEntityRecord', [
							'root',
							'site',
						] )
				);

				await expect( toolbarItem ).toContainText(
					'Connected to Google. Next: tell me what to help with'
				);
			} finally {
				await requestUtils.rest( {
					method: 'PUT',
					path: providerPlugin,
					data: { status: 'active' },
				} );
				await clearCredentials( requestUtils );
			}
		} );
	} );

	test( 'Turns on chosen use cases and only changes the tools it turned on', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Turns on the chosen use cases and leaves automatic add-ons off', async () => {
			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await expect(
				guide.getByRole( 'heading', {
					name: /What should I help with\?$/,
				} )
			).toBeVisible();

			// The guide is wider than the list of settings, with the use cases
			// side by side.
			const guideBox = await guide.boundingBox();
			const listBox = await page
				.locator( '.ai-settings-page__all-settings' )
				.boundingBox();
			expect( guideBox.width ).toBeGreaterThan( listBox.width + 100 );

			// Five use cases sit as a row of three and a row of two, and both
			// rows fill the width, so no card is left alone on a row.
			const cardBoxes = await guide
				.locator( '.ai-get-started__card' )
				.evaluateAll( ( cards ) =>
					cards.map( ( card ) => {
						const box = card.getBoundingClientRect();
						return {
							top: Math.round( box.top ),
							left: Math.round( box.left ),
							right: Math.round( box.right ),
						};
					} )
				);
			expect( cardBoxes ).toHaveLength( 5 );

			const cardTops = cardBoxes.map( ( box ) => box.top );
			expect( new Set( cardTops.slice( 0, 3 ) ).size ).toBe( 1 );
			expect( new Set( cardTops.slice( 3 ) ).size ).toBe( 1 );
			expect( cardTops[ 3 ] ).toBeGreaterThan( cardTops[ 0 ] );
			expect(
				Math.abs( cardBoxes[ 3 ].left - cardBoxes[ 0 ].left )
			).toBeLessThanOrEqual( 1 );
			expect(
				Math.abs( cardBoxes[ 4 ].right - cardBoxes[ 2 ].right )
			).toBeLessThanOrEqual( 1 );

			// Wapuu suggests one place to start, without choosing it.
			await expect( guide.getByText( 'Wapuu suggests' ) ).toHaveCount(
				1
			);
			await expect(
				guide.getByText(
					"Add more if you like. I won't turn anything on until you say so."
				)
			).toBeVisible();
			await expect(
				guide.getByRole( 'checkbox', { checked: true } )
			).toHaveCount( 0 );

			// Nothing is chosen for the owner.
			const writeAndPublish = guide.getByRole( 'checkbox', {
				name: 'Write and publish',
			} );
			const typeAhead = guide.getByRole( 'checkbox', {
				name: 'Suggest text as I type',
			} );
			await expect( writeAndPublish ).not.toBeChecked();
			await expect( typeAhead ).toBeDisabled();

			// A card's Wapuu only moves once the card is chosen.
			const firstCardWapuu = guide
				.locator( '.ai-get-started__card' )
				.first()
				.locator( 'img' );
			await expect( firstCardWapuu ).toHaveAttribute(
				'src',
				/^data:image\/svg\+xml/
			);

			await writeAndPublish.check();
			await expect( firstCardWapuu ).toHaveAttribute(
				'src',
				/wapuu-writing\.svg$/
			);
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.check();

			// The add-on can be chosen now, but stays off until it is ticked.
			await expect( typeAhead ).toBeEnabled();
			await expect( typeAhead ).not.toBeChecked();

			await guide
				.getByRole( 'button', { name: 'Turn on 2 use cases' } )
				.click();

			await expect(
				guide.getByRole( 'heading', {
					name: `${
						WRITE_AND_PUBLISH_COUNT + 1
					} tools are on. Let me show you the first one.`,
				} )
			).toBeVisible();

			// One tool is the next step, with the only solid button.
			const startHere = guide.locator( '.ai-get-started__start' );
			await expect( startHere.getByText( 'Start here' ) ).toBeVisible();
			await expect(
				startHere.getByText( 'Get title ideas' )
			).toBeVisible();
			await expect(
				startHere.getByRole( 'link', { name: 'Go to Posts' } )
			).toBeVisible();

			// The other tools are one line each.
			await expect(
				guide.getByRole( 'link', { name: 'Go to Comments' } )
			).toBeVisible();
			await expect(
				guide.getByText( 'Running on their own' )
			).toBeHidden();
			await expect(
				guide.getByRole( 'button', { name: 'All settings' } )
			).toBeVisible();

			// The snackbar confirms the save has finished.
			await expect(
				page.locator( '.components-snackbar__content', {
					hasText: `${ WRITE_AND_PUBLISH_COUNT + 1 } tools are on.`,
				} )
			).toBeVisible();

			const settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_use_cases ).toEqual( [
				'write-publish',
				'comments',
			] );
			expect( settings[ 'wpai_feature_title-generation_enabled' ] ).toBe(
				true
			);
			expect( settings[ 'wpai_feature_suggest-reply_enabled' ] ).toBe(
				true
			);
			expect( settings[ 'wpai_feature_type-ahead_enabled' ] ).toBeFalsy();
			expect(
				settings[ 'wpai_feature_comment-moderation_enabled' ]
			).toBeFalsy();

			// The full list of settings below reflects the same choices.
			await expect(
				page.getByRole( 'checkbox', { name: 'Title Generation' } )
			).toBeChecked();
		} );

		await test.step( 'Offers the Workspace as a use case and links to it', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const chatCard = guide
				.locator( '.ai-get-started__card' )
				.filter( { hasText: 'Chat about your site' } );
			const chat = guide.getByRole( 'checkbox', {
				name: 'Chat about your site',
			} );

			// It is offered like the other use cases: unticked, and without
			// taking Wapuu's suggestion.
			await expect( chatCard ).toContainText(
				'Ask questions in the Workspace, with changes for you to approve'
			);
			await expect( chat ).toBeEnabled();
			await expect( chat ).not.toBeChecked();
			await expect( chatCard.getByText( 'Wapuu suggests' ) ).toHaveCount(
				0
			);

			await chat.check();
			await guide
				.getByRole( 'button', { name: 'Turn on 1 use case' } )
				.click();

			await expect(
				guide.getByRole( 'heading', {
					name: '1 tool is on. Let me show you the first one.',
				} )
			).toBeVisible();

			const settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_use_cases ).toEqual( [ 'chat' ] );
			expect( settings[ 'wpai_feature_ai-workspace_enabled' ] ).toBe(
				true
			);
			expect( settings.wpai_onboarding_enabled_features ).toEqual( [
				'ai-workspace',
			] );

			// The next step is the Workspace itself.
			const startHere = guide.locator( '.ai-get-started__start' );
			await expect(
				startHere.getByText( 'Ask about your site' )
			).toBeVisible();
			await startHere
				.getByRole( 'link', { name: 'Open the Workspace' } )
				.click();
			await page.waitForURL( /admin\.php\?page=ai-workspace/ );
			await expect(
				page.locator( '.ai-workspace__empty' )
			).toBeVisible();
		} );

		await test.step( 'Changing use cases turns off only what the guide turned on', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					// Turned on by the guide when Comments was chosen.
					wpai_onboarding_enabled_features: [ 'suggest-reply' ],
					'wpai_feature_suggest-reply_enabled': true,
					// Turned on by hand, outside the guide.
					'wpai_feature_content-resizing_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.uncheck();
			await guide
				.getByRole( 'checkbox', { name: 'Write and publish' } )
				.check();
			await guide
				.getByRole( 'checkbox', { name: 'Suggest text as I type' } )
				.check();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();

			await expect(
				guide.getByRole( 'heading', {
					name: `${
						WRITE_AND_PUBLISH_COUNT + 1
					} tools are on. Let me show you the first one.`,
				} )
			).toBeVisible();

			// Automatic tools are a status, not something to click next.
			await expect(
				guide.getByText(
					'Running on their own: suggestions as you type.'
				)
			).toBeVisible();
			await expect( guide.getByRole( 'link' ) ).toHaveCount( 1 );

			// The snackbar confirms the save has finished.
			await expect(
				page.locator( '.components-snackbar__content', {
					hasText: `${ WRITE_AND_PUBLISH_COUNT + 1 } tools are on.`,
				} )
			).toBeVisible();

			const settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_use_cases ).toEqual( [
				'write-publish',
				'type-ahead',
			] );
			expect(
				settings[ 'wpai_feature_suggest-reply_enabled' ]
			).toBeFalsy();
			expect( settings[ 'wpai_feature_type-ahead_enabled' ] ).toBe(
				true
			);
			expect( settings[ 'wpai_feature_content-resizing_enabled' ] ).toBe(
				true
			);

			// The guide keeps a note of the tools it turned on itself.
			expect(
				[ ...settings.wpai_onboarding_enabled_features ].sort()
			).toEqual( [ ...WRITE_AND_PUBLISH_TOOLS, 'type-ahead' ].sort() );
		} );

		await test.step( 'Unticking a use case leaves on the tools that were on before it was chosen', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			// Two of the "Write and publish" tools, turned on by hand before the
			// guide was ever used.
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					'wpai_feature_title-generation_enabled': true,
					'wpai_feature_excerpt-generation_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const saved = ( text ) =>
				page.locator( '.components-snackbar__content', {
					hasText: text,
				} );

			await guide.getByRole( 'button', { name: 'Use cases' } ).click();
			await guide
				.getByRole( 'checkbox', { name: 'Write and publish' } )
				.check();
			await guide
				.getByRole( 'button', { name: 'Turn on 1 use case' } )
				.click();
			await expect(
				saved( `${ WRITE_AND_PUBLISH_COUNT } tools are on.` )
			).toBeVisible();

			// The guide turned on the ones that were off, and notes only those.
			let settings = await getSettings( requestUtils );
			expect( settings.wpai_feature_summarization_enabled ).toBe( true );
			expect(
				[ ...settings.wpai_onboarding_enabled_features ].sort()
			).toEqual(
				WRITE_AND_PUBLISH_TOOLS.filter(
					( id ) =>
						! [ 'title-generation', 'excerpt-generation' ].includes(
							id
						)
				).sort()
			);

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Write and publish' } )
				.uncheck();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();
			await expect( saved( 'Use cases saved.' ) ).toBeVisible();

			// Only the guide's own go off. The two turned on by hand stay on.
			settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_use_cases ).toEqual( [] );
			expect( settings.wpai_onboarding_enabled_features ).toEqual( [] );
			expect(
				settings[ 'wpai_feature_meta-description_enabled' ]
			).toBeFalsy();
			expect(
				settings[ 'wpai_feature_slug-generation_enabled' ]
			).toBeFalsy();
			expect( settings.wpai_feature_summarization_enabled ).toBeFalsy();
			expect( settings[ 'wpai_feature_title-generation_enabled' ] ).toBe(
				true
			);
			expect(
				settings[ 'wpai_feature_excerpt-generation_enabled' ]
			).toBe( true );

			// The card says so, now that it is no longer a guide choice.
			await expect(
				guide.getByText(
					`2 of ${ WRITE_AND_PUBLISH_COUNT } already on`,
					{
						exact: true,
					}
				)
			).toBeVisible();
		} );

		await test.step( 'Adding a use case leaves alone a tool that was switched off by hand', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			// "Write and publish" was chosen in the guide, which turned on its
			// tools.
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'write-publish' ],
					wpai_onboarding_completed: true,
					wpai_onboarding_enabled_features: WRITE_AND_PUBLISH_TOOLS,
					...Object.fromEntries(
						WRITE_AND_PUBLISH_TOOLS.map( ( id ) => [
							`wpai_feature_${ id }_enabled`,
							true,
						] )
					),
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const saved = ( text ) =>
				page.locator( '.components-snackbar__content', {
					hasText: text,
				} );

			// The owner switches one of them off in the settings list.
			await page
				.getByRole( 'checkbox', { name: 'Content Summarization' } )
				.uncheck();
			await expect(
				saved( 'Content Summarization disabled.' )
			).toBeVisible();

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.check();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();

			// All but one of "Write and publish", plus the one "Comments" adds.
			await expect(
				saved( `${ WRITE_AND_PUBLISH_COUNT } tools are on.` )
			).toBeVisible();
			await expect(
				guide.getByRole( 'heading', {
					name: `${ WRITE_AND_PUBLISH_COUNT } tools are on. Let me show you the first one.`,
				} )
			).toBeVisible();

			const settings = await getSettings( requestUtils );
			expect( settings.wpai_feature_summarization_enabled ).toBeFalsy();
			expect( settings[ 'wpai_feature_suggest-reply_enabled' ] ).toBe(
				true
			);
			expect( settings[ 'wpai_feature_title-generation_enabled' ] ).toBe(
				true
			);
		} );

		await test.step( 'A tool switched by hand stays as it is when its use case is unticked', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'write-publish' ],
					wpai_onboarding_completed: true,
					wpai_onboarding_enabled_features: WRITE_AND_PUBLISH_TOOLS,
					...Object.fromEntries(
						WRITE_AND_PUBLISH_TOOLS.map( ( id ) => [
							`wpai_feature_${ id }_enabled`,
							true,
						] )
					),
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const saved = ( text ) =>
				page.locator( '.components-snackbar__content', {
					hasText: text,
				} );
			const summarization = page.getByRole( 'checkbox', {
				name: 'Content Summarization',
			} );

			// Off and back on by hand: the tool is the owner's choice from now on.
			await summarization.uncheck();
			await expect(
				saved( 'Content Summarization disabled.' )
			).toBeVisible();
			await summarization.check();
			await expect(
				saved( 'Content Summarization enabled.' )
			).toBeVisible();

			let settings = await getSettings( requestUtils );
			expect(
				[ ...settings.wpai_onboarding_enabled_features ].sort()
			).toEqual(
				WRITE_AND_PUBLISH_TOOLS.filter(
					( id ) => id !== 'summarization'
				).sort()
			);

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Write and publish' } )
				.uncheck();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();
			await expect( saved( 'Use cases saved.' ) ).toBeVisible();

			// The guide's four go off, and the owner's one stays on.
			settings = await getSettings( requestUtils );
			expect( settings.wpai_feature_summarization_enabled ).toBe( true );
			expect(
				settings[ 'wpai_feature_title-generation_enabled' ]
			).toBeFalsy();
			expect(
				settings[ 'wpai_feature_slug-generation_enabled' ]
			).toBeFalsy();
			expect( settings.wpai_onboarding_enabled_features ).toEqual( [] );
		} );

		await test.step( 'Stops listing a tool that was switched off somewhere else', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			// The guide turned on all of them, and one was then switched off
			// without this page, such as with WP-CLI.
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'write-publish' ],
					wpai_onboarding_completed: true,
					wpai_onboarding_enabled_features: WRITE_AND_PUBLISH_TOOLS,
					...Object.fromEntries(
						WRITE_AND_PUBLISH_TOOLS.map( ( id ) => [
							`wpai_feature_${ id }_enabled`,
							id !== 'summarization',
						] )
					),
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.check();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();
			await expect(
				page.locator( '.components-snackbar__content', {
					hasText: `${ WRITE_AND_PUBLISH_COUNT } tools are on.`,
				} )
			).toBeVisible();

			// It stays off, and the guide no longer counts it as its own.
			const settings = await getSettings( requestUtils );
			expect( settings.wpai_feature_summarization_enabled ).toBeFalsy();
			expect(
				[ ...settings.wpai_onboarding_enabled_features ].sort()
			).toEqual(
				[
					...WRITE_AND_PUBLISH_TOOLS.filter(
						( id ) => id !== 'summarization'
					),
					'suggest-reply',
				].sort()
			);
		} );
	} );

	test( 'Tracks the tour after later changes and while leaving the page', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Shows Try it again when a later change adds a use case', async () => {
			// The tour was finished a while ago with one use case.
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'images-audio' ],
					wpai_onboarding_completed: true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await expect(
				guide.getByRole( 'heading', {
					name: "That's the tour. You're all set.",
				} )
			).toBeVisible();

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.check();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();

			// The added use case has a tool the owner has not been shown yet.
			await expect(
				guide.getByRole( 'heading', {
					name: /Let me show you the first one\.$/,
				} )
			).toBeVisible();

			// The next step is the tool that was added, not one from last time.
			const startHere = guide.locator( '.ai-get-started__start' );
			await expect(
				startHere.getByText( 'Draft a reply' )
			).toBeVisible();
			await expect(
				startHere.getByRole( 'link', { name: 'Go to Comments' } )
			).toBeVisible();
			await expect(
				guide
					.locator( '.ai-get-started__tries' )
					.getByRole( 'link', { name: 'Generate an image' } )
			).toBeVisible();

			// Saving something else on the page does not end the last step early.
			await page
				.getByRole( 'checkbox', { name: 'Title Generation' } )
				.check();
			await expect(
				page.locator( '.components-snackbar__content', {
					hasText: 'Title Generation enabled.',
				} )
			).toBeVisible();
			await expect(
				startHere.getByText( 'Draft a reply' )
			).toBeVisible();

			// The last step is still there on the next visit.
			const settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_completed ).toBeFalsy();
			await page.reload();
			await expect(
				guide.getByRole( 'heading', {
					name: /Let me show you the first one\.$/,
				} )
			).toBeVisible();
		} );

		await test.step( 'Stays finished when a later change only removes use cases', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			// Both use cases were chosen in the guide, which turned on their tools.
			const tools = [
				'image-generation',
				'alt-text-generation',
				'text-to-speech',
				'suggest-reply',
			];
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'images-audio', 'comments' ],
					wpai_onboarding_completed: true,
					wpai_onboarding_enabled_features: tools,
					...Object.fromEntries(
						tools.map( ( id ) => [
							`wpai_feature_${ id }_enabled`,
							true,
						] )
					),
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.uncheck();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();

			// The snackbar confirms the save has finished.
			await expect(
				page.locator( '.components-snackbar__content', {
					hasText: '3 tools are on.',
				} )
			).toBeVisible();

			// Nothing new to try, so the guide has nothing more to show.
			await expect(
				guide.getByRole( 'heading', {
					name: "That's the tour. You're all set.",
				} )
			).toBeVisible();

			const settings = await getSettings( requestUtils );
			expect( settings.wpai_onboarding_use_cases ).toEqual( [
				'images-audio',
			] );
			expect( settings.wpai_onboarding_completed ).toBe( true );
		} );

		await test.step( 'Holds still while a Try it link leaves the page', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await expect(
				guide.getByRole( 'heading', {
					name: '1 tool is on. Let me show you the first one.',
				} )
			).toBeVisible();

			// Note every heading the guide shows from here until the page has
			// gone. The notes are kept where the next screen can read them.
			await page.evaluate( () => {
				const note = () => {
					const heading =
						document.querySelector( '.ai-get-started h2' )
							?.textContent ?? '';
					const seen = JSON.parse(
						window.sessionStorage.getItem( 'wpaiGuideHeadings' ) ||
							'[]'
					);
					if ( ! seen.includes( heading ) ) {
						seen.push( heading );
						window.sessionStorage.setItem(
							'wpaiGuideHeadings',
							JSON.stringify( seen )
						);
					}
				};
				note();
				new window.MutationObserver( note ).observe( document.body, {
					childList: true,
					subtree: true,
					characterData: true,
				} );
			} );

			await guide.getByRole( 'link', { name: 'Go to Comments' } ).click();
			await page.waitForURL( /edit-comments\.php/ );

			// The guide did not redraw as finished on the way out.
			const headings = await page.evaluate( () =>
				JSON.parse(
					window.sessionStorage.getItem( 'wpaiGuideHeadings' )
				)
			);
			expect( headings ).toEqual( [
				'1 tool is on. Let me show you the first one.',
			] );

			// The tour was still marked finished, so the next visit says so.
			await visitSettingsPage( admin );
			await expect(
				guide.getByRole( 'heading', {
					name: "That's the tour. You're all set.",
				} )
			).toBeVisible();
		} );

		await test.step( 'Shows the tour as finished when the Back button brings the page back', async () => {
			await page.unrouteAll( { behavior: 'ignoreErrors' } );
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			// The save is held back so the page is caught on its way out.
			const releaseSave = await holdSettingsSave( page );

			try {
				await guide
					.getByRole( 'link', { name: 'Go to Comments' } )
					.click();
				await expect(
					guide.getByRole( 'heading', {
						name: '1 tool is on. Let me show you the first one.',
					} )
				).toBeVisible();

				// A browser can keep the page as it was left and show it again
				// on Back. The test browser has that cache switched off, so the
				// event it would send is sent by hand.
				await page.evaluate( () =>
					window.dispatchEvent(
						new window.PageTransitionEvent( 'pageshow', {
							persisted: true,
						} )
					)
				);

				await expect(
					guide.getByRole( 'heading', {
						name: "That's the tour. You're all set.",
					} )
				).toBeVisible();
			} finally {
				releaseSave();
			}

			await page.waitForURL( /edit-comments\.php/ );
		} );
	} );

	test( 'Can be skipped, closed and reopened, moving focus as it goes', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Can be skipped, closed and reopened', async () => {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await guide.getByRole( 'button', { name: 'Skip' } ).click();
			await expect(
				guide.getByRole( 'heading', {
					name: "That's the tour. You're all set.",
				} )
			).toBeVisible();

			await guide.getByRole( 'button', { name: 'Close guide' } ).click();
			await expect(
				guide.getByText( "1 tool is on. I'm having a rest." )
			).toBeVisible();

			// Closing the guide is remembered for this user.
			await page.reload();
			await expect(
				guide.getByText( "1 tool is on. I'm having a rest." )
			).toBeVisible();

			await guide.getByRole( 'button', { name: 'Use cases' } ).click();
			await expect(
				guide.getByRole( 'checkbox', { name: 'Comments', exact: true } )
			).toBeChecked();
		} );

		await test.step( 'Moves focus to the closed line when the guide closes', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					wpai_onboarding_completed: true,
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const openButton = guide.getByRole( 'button', {
				name: 'Use cases',
			} );

			// The button that was clicked goes away with the guide, so focus
			// moves to the one control the closed line has.
			await guide.getByRole( 'button', { name: 'Close guide' } ).click();
			await expect( openButton ).toBeFocused();

			await openButton.click();
			await guide.getByRole( 'button', { name: 'Hide guide' } ).click();
			await expect( openButton ).toBeFocused();

			await openButton.click();
			await guide.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( openButton ).toBeFocused();
		} );

		await test.step( 'Moves focus to the heading after saving with no use cases', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					wpai_onboarding_completed: true,
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide
				.getByRole( 'checkbox', { name: 'Comments', exact: true } )
				.uncheck();
			await guide
				.getByRole( 'button', { name: 'Save use cases' } )
				.click();

			// The guide stays on this step with nothing to save, so focus must
			// not be left on the button that was clicked.
			await expect(
				guide.getByRole( 'button', { name: 'Turn on use cases' } )
			).toBeDisabled();
			await expect(
				guide.getByRole( 'heading', { level: 2 } )
			).toBeFocused();
		} );
	} );

	test( 'Reopening the guide reflects tools already on, and Cancel restores it', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Says which use cases already have their tools on', async () => {
			// Tools turned on by hand, without the guide: every tool in "Write
			// and publish", and one of the tools in "Edit and translate".
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					...Object.fromEntries(
						WRITE_AND_PUBLISH_TOOLS.map( ( id ) => [
							`wpai_feature_${ id }_enabled`,
							true,
						] )
					),
					'wpai_feature_content-resizing_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const card = ( name ) =>
				guide.locator( '.ai-get-started__card', {
					has: page.getByRole( 'checkbox', { name, exact: true } ),
				} );
			const writeAndPublish = guide.getByRole( 'checkbox', {
				name: 'Write and publish',
			} );

			await guide.getByRole( 'button', { name: 'Use cases' } ).click();

			// The card says its tools are on, without being ticked for the owner.
			await expect(
				card( 'Write and publish' ).getByText( 'Already on', {
					exact: true,
				} )
			).toBeVisible();
			await expect( writeAndPublish ).not.toBeChecked();
			await expect( writeAndPublish ).toHaveAccessibleDescription(
				/Already on/
			);

			// A use case with only some of its tools on says how many.
			await expect(
				card( 'Edit and translate' ).getByText(
					/^1 of \d+ already on$/
				)
			).toBeVisible();

			// The others say nothing.
			await expect(
				card( 'Images and audio' ).getByText( /already on/i )
			).toBeHidden();
			await expect(
				card( 'Comments' ).getByText( /already on/i )
			).toBeHidden();

			// The note follows the list of settings below the guide.
			await page
				.getByRole( 'checkbox', { name: 'Suggest Reply' } )
				.check();
			await expect(
				card( 'Comments' ).getByText( 'Already on', { exact: true } )
			).toBeVisible();

			// Once a use case is chosen in the guide, its tick says it all.
			await writeAndPublish.check();
			await guide
				.getByRole( 'button', { name: 'Turn on 1 use case' } )
				.click();
			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await expect( writeAndPublish ).toBeChecked();
			await expect(
				card( 'Write and publish' ).getByText( /already on/i )
			).toBeHidden();
		} );

		await test.step( 'Cancel goes back to where the guide was', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_use_cases: [ 'comments' ],
					wpai_onboarding_completed: true,
					'wpai_feature_suggest-reply_enabled': true,
				},
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const doneHeading = guide.getByRole( 'heading', {
				name: "That's the tour. You're all set.",
			} );
			const resting = guide.getByText(
				"1 tool is on. I'm having a rest."
			);

			// From an open guide, Cancel returns to the step it came from.
			await guide
				.getByRole( 'button', { name: 'Change use cases' } )
				.click();
			await guide.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( doneHeading ).toBeVisible();

			// From a closed guide, Cancel closes it again.
			await guide.getByRole( 'button', { name: 'Close guide' } ).click();
			await expect( resting ).toBeVisible();
			await guide.getByRole( 'button', { name: 'Use cases' } ).click();
			await expect(
				guide.getByRole( 'checkbox', { name: 'Comments', exact: true } )
			).toBeChecked();
			await guide.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( resting ).toBeVisible();
			await expect( doneHeading ).toBeHidden();
		} );

		await test.step( 'Cancel closes a guide opened with no saved use cases', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			// The tour was finished, the use cases were later cleared, and a
			// tool was turned on by hand. The guide is closed.
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					wpai_onboarding_completed: true,
					'wpai_feature_title-generation_enabled': true,
				},
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/users/me',
				data: { meta: { wpai_onboarding_guide_hidden: true } },
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const chooseHeading = guide.getByRole( 'heading', {
				name: /What should I help with\?$/,
			} );
			const resting = guide.getByText(
				"1 tool is on. I'm having a rest."
			);

			await guide.getByRole( 'button', { name: 'Use cases' } ).click();
			await expect( chooseHeading ).toBeVisible();

			await guide.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( resting ).toBeVisible();
			await expect( chooseHeading ).toBeHidden();

			// The guide stays closed on the next visit.
			await page.reload();
			await expect( resting ).toBeVisible();
		} );

		await test.step( 'Offers Cancel when the guide is opened on a site set up by hand', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { 'wpai_feature_title-generation_enabled': true },
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );
			const resting = guide.getByText(
				"1 tool is on. I'm having a rest."
			);

			await guide.getByRole( 'button', { name: 'Use cases' } ).click();
			await expect(
				guide.getByRole( 'heading', {
					name: /What should I help with\?$/,
				} )
			).toBeVisible();

			await guide.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( resting ).toBeVisible();
		} );

		await test.step( 'Stays collapsed on a site that already has tools on', async () => {
			await seedCredentials( requestUtils );
			await resetGuide( requestUtils );

			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { 'wpai_feature_title-generation_enabled': true },
			} );

			await visitSettingsPage( admin );

			const guide = page.locator( '.ai-get-started' );

			await expect(
				guide.getByText( "1 tool is on. I'm having a rest." )
			).toBeVisible();
			await expect(
				guide.getByRole( 'heading', {
					name: /What should I help with\?$/,
				} )
			).toBeHidden();
		} );
	} );
} );
