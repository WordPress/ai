/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const { enableExperiment } = require( '../../utils/helpers' );

/**
 * Runs the `core/settings-get` ability through the client-side Abilities API, exactly
 * as a consumer would in the browser.
 *
 * Mirrors the plugin's own sequence in `src/utils/run-ability.ts`: importing
 * `@wordpress/core-abilities` initializes the client store (WordPress core's build
 * runs `initialize()` on load and exports the resulting `ready` promise), so we
 * await `ready` before calling `executeAbility` from `@wordpress/abilities`.
 *
 * The client modules are only present in the page's import map once an AI experiment
 * is enabled in the block editor (it declares them as `module_dependencies`), which is
 * set up in `openAbilitiesEditor()` at the start of each step.
 *
 * @param {import('@playwright/test').Page} page  The Playwright page.
 * @param {Object}                          input The ability input.
 * @return {Promise<Object>} `{ ok: true, result }` or `{ ok: false, code }`.
 */
async function runCoreSettingsGet( page, input ) {
	return page.evaluate( async ( abilityInput ) => {
		const { ready } = await import( '@wordpress/core-abilities' );
		if ( ready ) {
			await ready;
		}

		const { executeAbility } = await import( '@wordpress/abilities' );

		try {
			const result = await executeAbility(
				'core/settings-get',
				abilityInput
			);
			return { ok: true, result };
		} catch ( e ) {
			return { ok: false, code: e && e.code ? e.code : null };
		}
	}, input );
}

test.describe( 'core/settings-get ability (client-side Abilities API)', () => {
	/**
	 * Does what the describe's `beforeEach` did before each of the original tests:
	 * enables the experiments that load the abilities client modules and opens a
	 * fresh block-editor page. Called at the start of every step so no step reuses
	 * the page an earlier step ran in.
	 *
	 * @param {import('@wordpress/e2e-test-utils-playwright').Admin} admin The admin fixture.
	 * @param {import('@playwright/test').Page}                      page  The Playwright page.
	 */
	async function openAbilitiesEditor( admin, page ) {
		// Enabling an experiment loads its block-editor script, which declares the
		// `@wordpress/abilities` + `@wordpress/core-abilities` modules as dependencies
		// and so adds them to the editor's import map.
		await enableExperiment( admin, page, 'Excerpt Generation' );

		// The core/settings-get ability is gated behind the Custom Abilities
		// experiment, so enable it to register the ability server-side.
		await enableExperiment( admin, page, 'Custom Abilities' );

		// Run from the block editor, where the abilities client modules are available.
		await admin.createNewPost( {
			postType: 'post',
			title: 'core/settings-get ability test',
		} );
	}

	test( 'returns settings, filtered by group and fields', async ( {
		admin,
		page,
	} ) => {
		await test.step( 'returns a flat, correctly typed map of settings', async () => {
			await openAbilitiesEditor( admin, page );

			const outcome = await runCoreSettingsGet( page, {} );

			expect( outcome.ok ).toBe( true );
			// Flat map keyed by setting name (not grouped/nested), using the REST API names.
			expect( typeof outcome.result.title ).toBe( 'string' );
			expect( typeof outcome.result.posts_per_page ).toBe( 'number' );
			expect( typeof outcome.result.use_smilies ).toBe( 'boolean' );
		} );

		await test.step( 'filters by group', async () => {
			await openAbilitiesEditor( admin, page );

			const outcome = await runCoreSettingsGet( page, {
				group: 'reading',
			} );

			expect( outcome.ok ).toBe( true );
			expect( outcome.result ).toHaveProperty( 'posts_per_page' );
			// Settings from other groups must not leak in.
			expect( outcome.result ).not.toHaveProperty( 'title' );
			expect( outcome.result ).not.toHaveProperty( 'use_smilies' );
		} );

		await test.step( 'filters by fields', async () => {
			await openAbilitiesEditor( admin, page );

			const outcome = await runCoreSettingsGet( page, {
				fields: [ 'title', 'posts_per_page' ],
			} );

			expect( outcome.ok ).toBe( true );
			expect( Object.keys( outcome.result ).sort() ).toEqual( [
				'posts_per_page',
				'title',
			] );
		} );

		await test.step( 'combines group and fields filters (intersection)', async () => {
			await openAbilitiesEditor( admin, page );

			// `title` is in the `general` group and `posts_per_page` in `reading`; only the
			// latter satisfies both filters.
			const outcome = await runCoreSettingsGet( page, {
				group: 'reading',
				fields: [ 'title', 'posts_per_page' ],
			} );

			expect( outcome.ok ).toBe( true );
			expect( Object.keys( outcome.result ) ).toEqual( [
				'posts_per_page',
			] );
		} );

		await test.step( 'exposes a setting registered by another active plugin', async () => {
			await openAbilitiesEditor( admin, page );

			// Registered by the `e2e-testing` plugin (mapped in .wp-env.test.json)
			// with `show_in_abilities` and a default of `sample-default`.
			const outcome = await runCoreSettingsGet( page, {
				fields: [ 'ai_e2e_sample_setting' ],
			} );

			expect( outcome.ok ).toBe( true );
			expect( outcome.result ).toEqual( {
				ai_e2e_sample_setting: 'sample-default',
			} );
		} );
	} );
} );
