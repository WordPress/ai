/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	REMOVED,
	REMOVED_LABEL,
	RESTORED,
	USED_LABEL,
	enableExplorer,
	openExplorer,
	payloadRow,
	pickFilter,
	readList,
	restRoute,
	row,
	search,
	setFixtures,
	setSettings,
	snackbar,
} = require( '../../utils/abilities-explorer' );

const REMOVE = 'Remove from AI Workspace';
const RESTORE = 'Restore to AI Workspace';

test.describe( 'Abilities Explorer', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await enableExplorer( requestUtils );
		// The Explorer shows AI Workspace state only while the Workspace is on.
		await setSettings( requestUtils, {
			'wpai_feature_ai-workspace_enabled': true,
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await setFixtures( requestUtils, false );
		await setSettings( requestUtils, {
			'wpai_feature_ai-workspace_enabled': false,
		} );
	} );

	test.describe( 'AI Workspace', () => {
		test( 'removes and restores abilities, handling pending and failed changes', async ( {
			admin,
			page,
			requestUtils,
		} ) => {
			await test.step( 'removes an ability and restores it, with a notice for each', async () => {
				await openExplorer( admin, page );
				await search( page, 'Reader Fixture' );

				const reader = row( page, 'Assistant Reader Fixture' );
				await expect( reader ).toContainText( USED_LABEL );

				await reader.hover();
				await reader.getByRole( 'button', { name: REMOVE } ).click();

				await expect( snackbar( page, REMOVED ) ).toBeVisible();
				await expect( reader ).toContainText( REMOVED_LABEL );
				await expect( reader ).not.toContainText( USED_LABEL );
				// The same control, relabelled, keeps focus.
				await expect(
					reader.getByRole( 'button', { name: RESTORE } )
				).toBeFocused();
				expect(
					payloadRow(
						await readList( requestUtils ),
						'ai-e2e/assistant-reader'
					).owner_excluded
				).toBe( true );

				await reader.hover();
				await reader.getByRole( 'button', { name: RESTORE } ).click();

				await expect( snackbar( page, RESTORED ) ).toBeVisible();
				await expect(
					reader.getByRole( 'button', { name: REMOVE } )
				).toBeVisible();
				await expect( reader ).toContainText( USED_LABEL );
				await expect( reader ).not.toContainText( REMOVED_LABEL );
				expect(
					payloadRow(
						await readList( requestUtils ),
						'ai-e2e/assistant-reader'
					).owner_excluded
				).toBe( false );
			} );

			await test.step( 'restoring an ability the AI Workspace does not use leaves the row with nothing to show', async () => {
				await page.unrouteAll( { behavior: 'ignoreErrors' } );
				await enableExplorer( requestUtils );
				await setSettings( requestUtils, {
					'wpai_feature_ai-workspace_enabled': true,
				} );

				await requestUtils.rest( {
					path: '/ai/v1/abilities/surface',
					method: 'POST',
					data: { change: 'remove', name: 'ai-e2e/withheld-reader' },
				} );

				await openExplorer( admin, page );
				await search( page, 'Reader Fixture' );

				const withheld = row( page, 'Withheld Reader Fixture' );
				await expect( withheld ).toContainText( REMOVED_LABEL );
				await withheld.hover();
				await withheld.getByRole( 'button', { name: RESTORE } ).click();

				await expect( snackbar( page, RESTORED ) ).toBeVisible();
				await expect( withheld ).not.toContainText( 'AI Workspace' );
				// Only View and Test are left under the name: no Workspace control.
				await expect( withheld.getByRole( 'button' ) ).toHaveCount( 0 );
				await expect(
					withheld.getByRole( 'link', { name: /^(View|Test)$/ } )
				).toHaveText( [ 'View', 'Test' ] );
				expect(
					payloadRow(
						await readList( requestUtils ),
						'ai-e2e/withheld-reader'
					).owner_excluded
				).toBe( false );
			} );

			await test.step( 'moves focus to the list when a change filters its row out', async () => {
				await page.unrouteAll( { behavior: 'ignoreErrors' } );
				await enableExplorer( requestUtils );
				await setSettings( requestUtils, {
					'wpai_feature_ai-workspace_enabled': true,
				} );

				await openExplorer( admin, page );
				await pickFilter( page, 'Exposed in', USED_LABEL );
				await search( page, 'Reader Fixture' );

				const reader = row( page, 'Assistant Reader Fixture' );
				await reader.hover();
				await reader.getByRole( 'button', { name: REMOVE } ).click();

				await expect( snackbar( page, REMOVED ) ).toBeVisible();
				await expect( reader ).toHaveCount( 0 );
				// With no rows DataViews renders no table, so focus goes to the list region.
				await expect(
					page.getByRole( 'region', { name: 'Abilities list' } )
				).toBeFocused();
			} );

			await test.step( 'disables a pending change, so a second click sends nothing', async () => {
				await page.unrouteAll( { behavior: 'ignoreErrors' } );
				await enableExplorer( requestUtils );
				await setSettings( requestUtils, {
					'wpai_feature_ai-workspace_enabled': true,
				} );

				let requests = 0;
				let release;
				const released = new Promise( ( resolve ) => {
					release = resolve;
				} );

				await page.route(
					restRoute( '/ai/v1/abilities/surface' ),
					async ( route ) => {
						requests++;
						await released;
						await route.continue();
					}
				);

				await openExplorer( admin, page );
				await search( page, 'Reader Fixture' );

				const reader = row( page, 'Assistant Reader Fixture' );
				const control = reader.getByRole( 'button', { name: REMOVE } );

				await reader.hover();
				await control.click();
				await expect( control ).toBeDisabled();
				await control.click( { force: true } );

				release();

				await expect( snackbar( page, REMOVED ) ).toBeVisible();
				await expect(
					reader.getByRole( 'button', { name: RESTORE } )
				).toBeVisible();
				expect( requests ).toBe( 1 );
			} );

			await test.step( 'shows a failed change under the row and leaves the row as it was', async () => {
				await page.unrouteAll( { behavior: 'ignoreErrors' } );
				await enableExplorer( requestUtils );
				await setSettings( requestUtils, {
					'wpai_feature_ai-workspace_enabled': true,
				} );

				await page.route(
					restRoute( '/ai/v1/abilities/surface' ),
					( route ) =>
						route.fulfill( {
							status: 500,
							contentType: 'application/json',
							body: JSON.stringify( {
								code: 'e2e_failure',
								message:
									'The server could not save the change.',
								data: { status: 500 },
							} ),
						} )
				);

				await openExplorer( admin, page );
				await search( page, 'Reader Fixture' );

				const reader = row( page, 'Assistant Reader Fixture' );
				const control = reader.getByRole( 'button', { name: REMOVE } );

				await reader.hover();
				await control.click();

				await expect( reader ).toContainText(
					'Could not remove this ability from AI Workspace. The server could not save the change.'
				);
				await expect( reader ).toContainText( USED_LABEL );
				await expect( control ).toBeEnabled();
				await expect( snackbar( page, REMOVED ) ).toHaveCount( 0 );
				expect(
					payloadRow(
						await readList( requestUtils ),
						'ai-e2e/assistant-reader'
					).owner_excluded
				).toBe( false );
			} );
		} );
	} );
} );
