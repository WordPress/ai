/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * Internal dependencies
 */
const {
	clearConnectors,
	seedCredentials,
	disableExperiment,
	enableExperiment,
	visitConnectorsPage,
	visitSettingsPage,
	enableAllExperimentsInGroup,
	disableAllExperimentsInGroup,
	getExperimentTogglesInGroup,
	getEnableAllButton,
	getDisableAllButton,
	enableAdvancedSettings,
	disableAdvancedSettings,
	enableModelSelection,
	disableModelSelection,
	enableAccessControls,
	disableAccessControls,
	resetFeatureAccessSettings,
} = require( '../../utils/helpers' );

const EXPERIMENT_GROUPS = {
	editor: 'Editor Experiments',
	admin: 'Admin Experiments',
};

// Feature containers have no named group or region. Keep a narrow class scope
// and identify the intended feature by its accessible checkbox name.
const getFeatureSection = ( page, name ) =>
	page.locator( '.dataforms-layouts-regular__field' ).filter( {
		has: page.getByRole( 'checkbox', { name, exact: true } ),
	} );

const getSnackbar = ( page, text ) =>
	page
		.getByRole( 'button', { name: 'Dismiss this notice', exact: true } )
		.filter( { hasText: text } );

test.describe( 'Plugin settings', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( 'e2e-testing' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'e2e-testing' );
		await seedCredentials( requestUtils );
	} );

	test( 'Settings page shows the connector notice and experiment sections, and a connector can be added', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Can visit the settings page and see error message', async () => {
			// Activate the request mocking plugin.
			await requestUtils.activatePlugin( 'e2e-testing' );

			// Clear out any existing Connectors.
			await clearConnectors( admin, page );

			// Visit the settings page.
			await visitSettingsPage( admin );

			// Ensure the page title is correct.
			await expect(
				page.getByText(
					'Turn on stable Features and early-stage Experiments. Experiments may change or be removed in any release, and some run automatically once enabled, so try them on a staging site first.'
				)
			).toBeVisible();

			// Ensure the missing AI Connector message is displayed. While the Get
			// started guide is open its first step carries the message; once the
			// guide is collapsed or hidden the notice does.
			await expect(
				page
					.getByRole( 'region', { name: 'AI', exact: true } )
					.getByText(
						/The AI plugin requires a valid AI Connector to function properly|First stop: an AI provider\./
					)
			).toBeVisible();
		} );

		await test.step( 'Can visit the Connectors page and add a valid OpenAI Connector', async () => {
			// Activate the request mocking plugin.
			await requestUtils.activatePlugin( 'e2e-testing' );

			await visitConnectorsPage( admin );

			const openAIConnector = page.getByRole( 'listitem' ).filter( {
				has: page.getByRole( 'heading', {
					name: 'OpenAI',
					exact: true,
				} ),
			} );

			// Add dummy credentials for OpenAI.
			await openAIConnector
				.getByRole( 'button', { name: /Set up|Edit/i } )
				.click();
			await openAIConnector
				.getByRole( 'textbox', { name: 'API Key', exact: true } )
				.fill( 'valid-api-key' );

			// Save the credentials.
			await openAIConnector
				.getByRole( 'button', { name: /Save|Update/i } )
				.click();
		} );

		await test.step( 'Settings page displays experiment sections', async () => {
			await visitSettingsPage( admin );

			// Ensure we see the editor experiments section.
			await expect(
				page.getByRole( 'button', {
					name: 'Editor Experiments',
					exact: true,
				} )
			).toBeVisible();

			// Ensure we see the admin experiments section.
			await expect(
				page.getByRole( 'button', {
					name: 'Admin Experiments',
					exact: true,
				} )
			).toBeVisible();
		} );
	} );

	test( 'Snackbar notifications do not cover the settings content', async ( {
		admin,
		page,
	} ) => {
		// Use a fixed desktop viewport so the admin menu is at full width and
		// snackbar placement is deterministic. The feature-toggle message is
		// long enough that at 1280px the snackbar edges into the content by a
		// fraction of a pixel, so use a wider viewport.
		await page.setViewportSize( { width: 1440, height: 800 } );
		await visitSettingsPage( admin );

		// Toggle a feature setting to trigger a snackbar.
		const featureToggle = page.getByRole( 'checkbox', {
			name: 'Title Generation',
		} );
		await expect( featureToggle ).toBeVisible( { timeout: 10000 } );
		const wasEnabled = await featureToggle.isChecked();
		await featureToggle.click();

		const snackbar = getSnackbar(
			page,
			`Title Generation ${ wasEnabled ? 'disabled' : 'enabled' }.`
		);
		await expect( snackbar ).toBeVisible();

		// The snackbar must sit to the inline-start of the centered settings
		// content, not on top of it (regression guard for #800).
		const snackBox = await snackbar.boundingBox();
		// Keep the exact content box selector for the overlap measurement;
		// the surrounding AI region also includes the full-width header.
		const contentBox = await page
			.locator( '.ai-settings-page' )
			.boundingBox();
		expect( snackBox ).not.toBeNull();
		expect( contentBox ).not.toBeNull();
		expect( snackBox.x + snackBox.width ).toBeLessThanOrEqual(
			contentBox.x
		);

		// Restore toggle state.
		await featureToggle.click();
	} );

	test( 'Inline settings retain pending edits when another toggle auto-saves', async ( {
		admin,
		page,
	} ) => {
		// Ensure the other experiment is disabled to start.
		await disableExperiment( admin, page, 'Title Generation' );

		// Setup: Enable Content Classification.
		await enableExperiment( admin, page, 'Content Classification' );

		// Visit settings page fresh to ensure no stale snackbars.
		await visitSettingsPage( admin );

		// Enable Advanced Settings.
		await enableAdvancedSettings( page );

		// Wait for Content Classification inline settings to render.
		const strategySelect = page.getByLabel( 'Taxonomy strategy' );
		await expect( strategySelect ).toBeVisible( { timeout: 10000 } );

		// Change the strategy to create a pending local edit.
		const originalValue = await strategySelect.inputValue();
		const newValue =
			originalValue === 'existing_only' ? 'allow_new' : 'existing_only';
		await strategySelect.selectOption( newValue );

		// Verify the Save button appears (confirms pending edits exist).
		const saveButton = getFeatureSection(
			page,
			'Content Classification'
		).getByRole( 'button', { name: 'Save' } );
		await expect( saveButton ).toBeVisible();

		// Toggle another experiment to trigger auto-save (changes siteSettings).
		const otherToggle = page.getByRole( 'checkbox', {
			name: 'Title Generation',
		} );
		await otherToggle.click();

		// Wait for the auto-save snackbar to confirm siteSettings changed.
		await expect(
			getSnackbar( page, 'Title Generation enabled.' )
		).toBeVisible();

		// Assert: inline settings must still show the pending edit (not reset).
		await expect( strategySelect ).toHaveValue( newValue );
		await expect( saveButton ).toBeVisible();

		// Cleanup: disable Advanced Settings.
		await disableAdvancedSettings( page );
	} );

	test( 'Experiment groups have their own Enable all and Disable all buttons', async ( {
		admin,
		page,
	} ) => {
		await test.step( 'Can turn on all experiments in a group', async () => {
			// Ensure all experiments are disabled to start.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Find the "Enable all" button.
			const enableAllButton = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			await expect( enableAllButton ).toBeVisible( { timeout: 10000 } );

			// Ensure button is enabled.
			await expect( enableAllButton ).toBeEnabled();

			// Click the button to enable all experiments.
			await enableAllButton.click();

			// Verify the success message appears with the count.
			const experimentToggles = await getExperimentTogglesInGroup(
				page,
				EXPERIMENT_GROUPS.editor
			);
			const count = experimentToggles.length;

			await expect(
				getSnackbar( page, `${ count } experiments enabled` )
			).toBeVisible();

			// Verify all experiments in the group are now enabled.
			for ( const toggle of experimentToggles ) {
				await expect( toggle ).toBeChecked();
			}
		} );

		await test.step( 'Can turn off all experiments in a group', async () => {
			// First enable all experiments.
			await enableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Find the "Disable all" button.
			const disableAllButton = getDisableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			await expect( disableAllButton ).toBeVisible();

			// Ensure button is enabled.
			await expect( disableAllButton ).toBeEnabled();

			// Click the button to disable all experiments.
			await disableAllButton.click();

			// Verify the success message appears with the count.
			const experimentToggles = await getExperimentTogglesInGroup(
				page,
				EXPERIMENT_GROUPS.editor
			);
			const count = experimentToggles.length;

			await expect(
				getSnackbar( page, `${ count } experiments disabled` )
			).toBeVisible();

			// Verify all experiments in the group are now disabled.
			for ( const toggle of experimentToggles ) {
				await expect( toggle ).not.toBeChecked();
			}
		} );

		await test.step( 'Each experiment group has its own bulk action buttons', async () => {
			// Disable all experiments in both groups to start from a clean state.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.admin
			);

			// Verify all groups have enable/disable all buttons.
			const editorEnableAll = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			const adminEnableAll = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.admin
			);

			await expect( editorEnableAll ).toBeVisible();
			await expect( adminEnableAll ).toBeVisible();

			const editorToggles = await getExperimentTogglesInGroup(
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Enable all Editor Experiments.
			await editorEnableAll.click();

			const count = editorToggles.length;
			await expect(
				getSnackbar( page, `${ count } experiments enabled` )
			).toBeVisible();

			// Verify Editor Experiments are enabled.
			for ( const toggle of editorToggles ) {
				await expect( toggle ).toBeChecked();
			}

			// Admin Experiments should remain unchanged (disabled).
			const adminToggles = await getExperimentTogglesInGroup(
				page,
				EXPERIMENT_GROUPS.admin
			);
			for ( const toggle of adminToggles ) {
				await expect( toggle ).not.toBeChecked();
			}
		} );

		await test.step( 'Enable all button is disabled when all experiments are already enabled', async () => {
			// Enable all experiments in the group.
			await enableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Find the "Enable all" button.
			const enableAllButton = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Verify the "Enable all" button is disabled since all are already enabled.
			await expect( enableAllButton ).toBeDisabled();

			// Verify the "Disable all" button is enabled.
			const disableAllButton = getDisableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			await expect( disableAllButton ).toBeEnabled();
		} );

		await test.step( 'Disable all button is disabled when all experiments are already disabled', async () => {
			// Disable all experiments in the group.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Find the "Disable all" button.
			const disableAllButton = getDisableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Verify the "Disable all" button is disabled since all are already disabled.
			await expect( disableAllButton ).toBeDisabled();

			// Verify the "Enable all" button is enabled.
			const enableAllButton = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			await expect( enableAllButton ).toBeEnabled();
		} );

		await test.step( 'Both buttons are enabled when experiments are in mixed state', async () => {
			// Disable all experiments first.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Get all experiment toggles in the group.
			const experimentToggles = await getExperimentTogglesInGroup(
				page,
				EXPERIMENT_GROUPS.editor
			);

			// Enable just the first experiment to create a mixed state.
			if ( experimentToggles.length > 0 ) {
				await experimentToggles[ 0 ].check();
			}

			// Both buttons should be enabled in mixed state.
			const enableAllButton = getEnableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			const disableAllButton = getDisableAllButton(
				page,
				EXPERIMENT_GROUPS.editor
			);

			await expect( enableAllButton ).toBeEnabled();
			await expect( disableAllButton ).toBeEnabled();
		} );
	} );

	test( 'Developer mode and advanced settings show and hide their fields', async ( {
		admin,
		page,
	} ) => {
		await test.step( 'Can use developer mode', async () => {
			// Enable the Excerpt Generation Experiment.
			await enableExperiment( admin, page, 'Excerpt Generation' );

			// Enable developer mode (Model selection).
			await enableModelSelection( page );

			// Verify the Excerpt Generation Experiment has developer settings.
			await expect(
				getFeatureSection( page, 'Excerpt Generation' ).getByRole(
					'combobox',
					{ name: 'Provider', exact: true }
				)
			).toBeVisible();

			// Toggle off model selection.
			await disableModelSelection( page );

			// Verify the developer settings are no longer visible.
			await expect(
				page.getByRole( 'combobox', { name: /^(Provider|Model)$/ } )
			).not.toBeVisible();

			// Disable the Excerpt Generation Experiment.
			await disableExperiment( admin, page, 'Excerpt Generation' );
		} );

		await test.step( 'Can use advanced settings', async () => {
			// Enable Content Classification.
			await enableExperiment( admin, page, 'Content Classification' );

			// Enable Advanced Settings and verify fields become visible.
			await enableAdvancedSettings( page );
			await expect(
				page.getByLabel( 'Taxonomy strategy' )
			).toBeVisible();
			await expect(
				page.getByLabel( 'Maximum suggestions' )
			).toBeVisible();

			// Disable Advanced Settings and verify fields are hidden again.
			await disableAdvancedSettings( page );
			await expect(
				page.getByLabel( 'Taxonomy strategy' )
			).not.toBeVisible();
			await expect(
				page.getByLabel( 'Maximum suggestions' )
			).not.toBeVisible();

			// Cleanup.
			await disableExperiment( admin, page, 'Content Classification' );
		} );

		await test.step( 'Developer mode settings are hidden for disabled visual feature cards', async () => {
			// Enable the visual Image Generation feature card.
			await enableExperiment(
				admin,
				page,
				'Image Generation and Editing'
			);

			// Turn on model selection.
			await enableModelSelection( page );

			// Disable the visual feature card.
			await disableExperiment(
				admin,
				page,
				'Image Generation and Editing'
			);

			const imageGenerationCard = getFeatureSection(
				page,
				'Image Generation and Editing'
			);

			await expect( imageGenerationCard ).toBeVisible();

			// The disabled visual feature card should not expose active provider/model controls.
			await expect(
				imageGenerationCard.getByRole( 'combobox', {
					name: /^(Provider|Model)$/,
				} )
			).not.toBeVisible();

			// Restore state.
			await disableModelSelection( page );
		} );
	} );

	test( 'Developer settings persist only once saved', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await test.step( 'Developer settings save button appears, values persist after save, and reset does not requires explicit save', async () => {
			// Activate the request mocking plugin and seed a valid connector.
			await requestUtils.activatePlugin( 'e2e-testing' );
			await seedCredentials( requestUtils );

			// Setup: disable all other experiments, then enable only Content Classification.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.admin
			);
			await disableExperiment(
				admin,
				page,
				'Image Generation and Editing'
			);
			await enableExperiment( admin, page, 'Content Classification' );

			// Enable developer mode (Model selection).
			await enableModelSelection( page );

			// Scope controls to Content Classification by its named feature checkbox.
			const developerFields = getFeatureSection(
				page,
				'Content Classification'
			);

			await expect(
				developerFields.getByRole( 'combobox', {
					name: 'Provider',
					exact: true,
				} )
			).toBeVisible( { timeout: 10000 } );

			const providerSelect = developerFields.getByLabel( 'Provider' );
			const saveButton = developerFields.getByRole( 'button', {
				name: 'Save',
			} );

			// Select provider and model, verify Save button appears.
			await providerSelect.selectOption( 'openai' );
			const modelSelect = developerFields.getByLabel( 'Model' );
			await expect( modelSelect ).toBeVisible( { timeout: 5000 } );
			await modelSelect.selectOption( 'gpt-5.2' );

			await expect( saveButton ).toBeVisible();

			// Click Save, reload, verify values persist.
			await saveButton.click();
			await expect( saveButton ).not.toBeVisible( { timeout: 10000 } );

			await visitSettingsPage( admin );

			const developerFieldsAfterReload = getFeatureSection(
				page,
				'Content Classification'
			);

			await expect(
				developerFieldsAfterReload.getByLabel( 'Provider' )
			).toHaveValue( 'openai' );
			await expect(
				developerFieldsAfterReload.getByLabel( 'Model' )
			).toHaveValue( 'gpt-5.2' );

			// Click Reset to default
			const resetButton = developerFieldsAfterReload.getByRole(
				'button',
				{
					name: 'Reset to default',
				}
			);
			await expect( resetButton ).toBeVisible();
			await resetButton.click();

			await expect(
				developerFieldsAfterReload.getByLabel( 'Provider' )
			).toHaveValue( '' );

			await expect( resetButton ).not.toBeVisible( {
				timeout: 10000,
			} );

			// Cleanup: Toggle off model selection.
			await disableModelSelection( page );
			await expect(
				page.getByRole( 'combobox', { name: /^(Provider|Model)$/ } )
			).not.toBeVisible();

			// Cleanup: Disable the Content Classification experiment.
			await disableExperiment( admin, page, 'Content Classification' );
		} );

		await test.step( 'Unsaved developer settings do not persist on page reload', async () => {
			// Activate the request mocking plugin and seed a valid connector.
			await requestUtils.activatePlugin( 'e2e-testing' );
			await seedCredentials( requestUtils );

			// Setup: disable all other experiments, then enable only Content Classification.
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.editor
			);
			await disableAllExperimentsInGroup(
				admin,
				page,
				EXPERIMENT_GROUPS.admin
			);
			await disableExperiment(
				admin,
				page,
				'Image Generation and Editing'
			);
			await enableExperiment( admin, page, 'Content Classification' );

			// Ensure the developer settings are cleared from a prior test.
			await visitSettingsPage( admin );

			// Enable developer mode (Model selection).
			await enableModelSelection( page );

			// Scope controls to Content Classification by its named feature checkbox.
			const developerFields = getFeatureSection(
				page,
				'Content Classification'
			);

			await expect(
				developerFields.getByRole( 'combobox', {
					name: 'Provider',
					exact: true,
				} )
			).toBeVisible( { timeout: 10000 } );

			// Select provider and model but do NOT click Save.
			const providerSelect = developerFields.getByLabel( 'Provider' );
			await providerSelect.selectOption( 'openai' );
			const modelSelect = developerFields.getByLabel( 'Model' );
			await expect( modelSelect ).toBeVisible( { timeout: 5000 } );
			await modelSelect.selectOption( 'gpt-5.2' );

			// Confirm Save button is visible (unsaved changes exist).
			await expect(
				developerFields.getByRole( 'button', { name: 'Save' } )
			).toBeVisible();

			// Reload the page WITHOUT saving.
			await visitSettingsPage( admin );

			const developerFieldsAfterReload = getFeatureSection(
				page,
				'Content Classification'
			);

			// Verify the provider has reverted to the default.
			await expect(
				developerFieldsAfterReload.getByLabel( 'Provider' )
			).toHaveValue( '' );

			// Cleanup: Toggle off model selection.
			await disableModelSelection( page );
			await expect(
				page.getByRole( 'combobox', { name: /^(Provider|Model)$/ } )
			).not.toBeVisible();

			// Cleanup: Disable the Content Classification experiment.
			await disableExperiment( admin, page, 'Content Classification' );
		} );
	} );

	test( 'Access controls: saved roles persist and stay visible when the view is off', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		try {
			await enableExperiment( admin, page, 'Title Generation' );
			await visitSettingsPage( admin );
			await enableAccessControls( page );

			const section = getFeatureSection( page, 'Title Generation' );

			const toggle = section.getByRole( 'checkbox', {
				name: 'Enable access control',
			} );

			// Turning the toggle on and off again on a fresh feature leaves nothing to save.
			await toggle.check();
			await toggle.uncheck();
			await expect(
				section.getByRole( 'button', { name: 'Save' } )
			).toBeHidden();

			await toggle.check();

			// Before saving, nothing is persisted: roles are still unset (today's access).
			const settingsBeforeSave = await requestUtils.rest( {
				path: '/wp/v2/settings',
			} );
			expect(
				settingsBeforeSave[ 'wpai_feature_title-generation_roles' ]
			).toBeNull();

			// Administrator and Editor are pre-checked, and saving them untouched persists them.
			await expect(
				section.getByRole( 'checkbox', { name: 'Administrator' } )
			).toBeChecked();
			await expect(
				section.getByRole( 'checkbox', { name: 'Editor' } )
			).toBeChecked();
			await expect(
				section.getByRole( 'checkbox', { name: 'Author' } )
			).not.toBeChecked();
			await section.getByRole( 'button', { name: 'Save' } ).click();
			await expect(
				getSnackbar( page, 'Access control settings saved.' )
			).toBeVisible();
			const settingsAfterSave = await requestUtils.rest( {
				path: '/wp/v2/settings',
			} );
			expect(
				[
					...settingsAfterSave[
						'wpai_feature_title-generation_roles'
					],
				].sort()
			).toEqual( [ 'administrator', 'editor' ] );

			await section.getByRole( 'checkbox', { name: 'Editor' } ).uncheck();
			await section.getByRole( 'checkbox', { name: 'Author' } ).check();
			await section.getByRole( 'button', { name: 'Save' } ).click();
			await expect(
				getSnackbar( page, 'Access control settings saved.' )
			).toBeVisible();

			await page.reload();
			await expect(
				section.getByRole( 'checkbox', {
					name: 'Enable access control',
				} )
			).toBeChecked();
			await expect(
				section.getByRole( 'checkbox', { name: 'Author' } )
			).toBeChecked();
			await expect(
				section.getByRole( 'checkbox', { name: 'Editor' } )
			).not.toBeChecked();

			await disableAccessControls( page );
			await expect(
				section.getByText(
					'Access restricted to selected roles and users.'
				)
			).toBeVisible();
		} finally {
			await resetFeatureAccessSettings(
				requestUtils,
				'title-generation'
			);
			await disableExperiment( admin, page, 'Title Generation' );
		}
	} );
} );
