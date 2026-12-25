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
	purgeRequestLogs,
	seedRequestLog,
	visitAdminPage,
	visitRequestLogsPage,
	visitUsageLimitsPage,
} = require( '../../utils/helpers' );

const EXPERIMENT_LABEL = 'AI Request Logging and Usage Limits';
const PAGE_HEADING = 'AI Request Logs';

/**
 * Opens a new post with enough content and asks for a title. The mocked response uses 500 tokens.
 *
 * @param {Object} admin  Admin utils.
 * @param {Object} editor Editor utils.
 */
const generateTitle = async ( admin, editor ) => {
	await admin.createNewPost( {
		postType: 'post',
		title: '',
		content:
			'Artificial intelligence is rapidly changing how content is created, edited, and published across the web today. Writers increasingly rely on automated tools to draft outlines, summarize research, and suggest improvements to their work. These systems analyze large amounts of text and surface patterns that would take a human many hours to find on their own. As the technology matures, editors are learning to combine their own judgment with machine generated suggestions to produce stronger results. This paragraph exists only to provide enough words for the title generation experiment to run, because the feature now requires a reasonable amount of content before it will offer to generate a brand new title for the post.',
	} );
	await editor.saveDraft();
	await editor.canvas.getByRole( 'textbox', { name: 'Add Title' } ).click();
	await editor.canvas
		.getByRole( 'toolbar', { name: 'Generate title toolbar' } )
		.getByRole( 'button', { name: 'Generate', exact: true } )
		.click();
};

test.describe( 'AI Request Logging Experiment', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'e2e-testing' );
	} );

	test( 'Can enable the experiment and reach the AI Request Logs page', async ( {
		admin,
		page,
	} ) => {
		await enableExperiment( admin, page, EXPERIMENT_LABEL );

		await visitRequestLogsPage( admin );

		await expect(
			page.getByRole( 'heading', { name: PAGE_HEADING } )
		).toBeVisible();

		// Confirm the sidebar delete controls are visible, defaulting to the least destructive option
		await expect( page.getByLabel( 'Logs to delete' ) ).toHaveValue(
			'365'
		);
		await expect(
			page.getByRole( 'button', { name: 'Delete', exact: true } )
		).toBeVisible();

		// Period selector defaults to "Last 24 Hours"
		await expect( page.getByLabel( 'Time period' ) ).toHaveValue( 'day' );
	} );

	test( 'WordPress admin notices appear below the Request Logs header', async ( {
		admin,
		page,
	} ) => {
		await enableExperiment( admin, page, EXPERIMENT_LABEL );

		const noticeText = 'Test WordPress admin notice';
		await page.route(
			'**/tools.php?page=ai-request-logs',
			async ( route ) => {
				const response = await route.fetch();
				const body = ( await response.text() ).replace(
					'<div class="wrap ai-request-logs">',
					`<div class="notice notice-warning"><p>${ noticeText }</p></div>$&`
				);
				await route.fulfill( { response, body } );
			}
		);
		await visitRequestLogsPage( admin );

		const layout = page.getByRole( 'region', { name: PAGE_HEADING } );
		const heading = layout.getByRole( 'heading', { name: PAGE_HEADING } );
		const notice = layout.getByText( noticeText, { exact: true } );
		await expect( notice ).toBeVisible();
		expect(
			await heading.evaluate(
				( title ) => title.scrollWidth <= title.clientWidth
			)
		).toBe( true );

		const headerBox = await layout
			.locator( ':scope > :first-child' )
			.boundingBox();
		const noticeBox = await notice.boundingBox();
		expect( noticeBox.y ).toBeGreaterThanOrEqual(
			headerBox.y + headerBox.height
		);
	} );

	test( 'Tools menu does not list AI Request Logs when the experiment is disabled', async ( {
		admin,
		page,
	} ) => {
		await disableExperiment( admin, page, EXPERIMENT_LABEL );

		await visitAdminPage( admin, 'index.php' );

		// No menu link
		await expect(
			page
				.getByRole( 'navigation', { name: 'Main menu', exact: true } )
				.getByRole( 'link', { name: PAGE_HEADING, exact: true } )
		).toHaveCount( 0 );

		// Direct navigation does nothing
		await admin.visitAdminPage( 'tools.php', 'page=ai-request-logs' );
		await expect(
			page.getByRole( 'heading', { name: PAGE_HEADING } )
		).toHaveCount( 0 );
	} );

	test( 'Triggering an AI request creates a visible log row', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await enableExperiment( admin, page, EXPERIMENT_LABEL );
		await enableExperiment( admin, page, 'Title Generation' );

		// Start from a known-empty table
		await purgeRequestLogs( requestUtils );

		// Trigger an AI request through the Title Generation flow
		await admin.createNewPost( {
			postType: 'post',
			title: '',
			content:
				'Artificial intelligence is rapidly changing how content is created, edited, and published across the web today. Writers increasingly rely on automated tools to draft outlines, summarize research, and suggest improvements to their work. These systems analyze large amounts of text and surface patterns that would take a human many hours to find on their own. As the technology matures, editors are learning to combine their own judgment with machine generated suggestions to produce stronger results. This paragraph exists only to provide enough words for the title generation experiment to run, because the feature now requires a reasonable amount of content before it will offer to generate a brand new title for the post.',
		} );
		await editor.saveDraft();
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add Title' } )
			.click();
		await editor.canvas
			.getByRole( 'toolbar', { name: 'Generate title toolbar' } )
			.getByRole( 'button', { name: 'Generate', exact: true } )
			.click();
		const modal = page.getByRole( 'dialog', {
			name: 'Title suggestion',
		} );
		await modal.getByRole( 'button', { name: 'Insert' } ).click();
		await expect( modal ).not.toBeVisible();

		await visitRequestLogsPage( admin );

		// Confirm the log row is visible
		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
				.first()
		).toBeVisible( { timeout: 10000 } );

		const sourceToggle = page.getByText( 'Usage by source', {
			exact: true,
		} );
		const sourceTable = page.getByRole( 'table', {
			name: 'Usage by source',
		} );
		await expect( sourceToggle ).toBeVisible();
		await expect( sourceTable ).toBeHidden();
		await sourceToggle.click();

		const sourceRow = sourceTable.getByRole( 'row' ).filter( {
			has: page.getByRole( 'rowheader', { name: 'AI', exact: true } ),
		} );
		await expect(
			sourceRow.getByRole( 'cell', { name: 'Plugin', exact: true } )
		).toBeVisible();

		const logs = page.getByRole( 'region', { name: 'Request logs' } );
		const isSourceRequest = ( response, status ) => {
			const url = new URL( response.url() );
			const params = url.searchParams;
			return (
				response.ok() &&
				params.get( 'source' ) === 'plugin:ai' &&
				params.get( 'status' ) === status &&
				params.get( 'page' ) === '1'
			);
		};

		await sourceRow
			.getByRole( 'button', { name: 'AI', exact: true } )
			.click();
		await expect(
			logs.getByText( 'Source: AI', { exact: true } )
		).toBeVisible();

		const failedResponse = page.waitForResponse( ( response ) =>
			isSourceRequest( response, 'failed' )
		);
		await sourceRow
			.getByRole( 'button', { name: /failed requests? from AI/ } )
			.click();
		await failedResponse;
		await expect(
			logs.getByText( 'Failed requests from AI', { exact: true } )
		).toBeVisible();
		// Like the source, the failed filter from the source panel is not kept after a reload.
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						JSON.parse(
							window.localStorage.getItem(
								'ai.requestLogs.query'
							)
						)?.status
				)
			)
			.toBe( '' );

		const requestsResponse = page.waitForResponse( ( response ) =>
			isSourceRequest( response, null )
		);
		await sourceRow
			.getByRole( 'button', { name: /^\d+ requests? from AI$/ } )
			.click();
		expect( await ( await requestsResponse ).json() ).not.toHaveLength( 0 );

		await logs
			.getByRole( 'button', { name: 'Clear source filter' } )
			.click();
		await expect(
			logs.getByText( 'Source: AI', { exact: true } )
		).toBeHidden();
	} );

	test( 'A plugin over its monthly token limit is blocked', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const setAiLimit = ( limit ) =>
			requestUtils.rest( {
				method: 'POST',
				path: '/ai/v1/logs/source-limits',
				data: { source: 'plugin:ai', limit },
			} );

		await enableExperiment( admin, page, EXPERIMENT_LABEL );
		await enableExperiment( admin, page, 'Title Generation' );
		await purgeRequestLogs( requestUtils );
		await setAiLimit( 0 );

		try {
			// The mocked response uses 500 tokens.
			await generateTitle( admin, editor );
			const modal = page.getByRole( 'dialog', {
				name: 'Title suggestion',
			} );
			await modal.getByRole( 'button', { name: 'Insert' } ).click();
			await expect( modal ).not.toBeVisible();

			await visitUsageLimitsPage( admin );

			const sourceRow = page.getByRole( 'row' ).filter( {
				has: page.getByRole( 'rowheader', {
					name: 'AI',
					exact: true,
				} ),
			} );
			await sourceRow
				.getByRole( 'button', {
					name: 'Set a monthly token limit for AI',
				} )
				.click();
			const limitInput = sourceRow.getByRole( 'spinbutton', {
				name: 'Monthly token limit for AI',
			} );
			// Opening and closing the form keeps keyboard focus in the row.
			await expect( limitInput ).toBeFocused();
			await limitInput.fill( '500' );
			await sourceRow
				.getByRole( 'button', { name: 'Save', exact: true } )
				.click();

			await expect(
				sourceRow.getByText( 'Limit exceeded' )
			).toBeVisible();
			await expect(
				sourceRow.getByRole( 'button', {
					name: 'Edit the monthly token limit for AI',
				} )
			).toBeFocused();
			await expect(
				page
					.getByTestId( 'snackbar' )
					.getByText( 'Monthly token limit saved.' )
			).toBeVisible();

			// The next request from the plugin is blocked.
			const blockedResponse = page.waitForResponse( ( response ) =>
				decodeURIComponent( response.url() ).includes(
					'abilities/ai/title-generation/run'
				)
			);
			await generateTitle( admin, editor );
			expect( ( await blockedResponse ).ok() ).toBe( false );
			await expect(
				page.getByRole( 'dialog', { name: 'Title suggestion' } )
			).not.toBeVisible();

			// The editor explains the limit instead of asking for a provider.
			await expect(
				page.getByText( /AI has exceeded its monthly AI limit/ ).first()
			).toBeVisible();
			await expect(
				page.getByText( /connected provider that supports/ )
			).toHaveCount( 0 );

			await visitRequestLogsPage( admin );
			await expect(
				page.getByText( /AI requests from AI are blocked until/ )
			).toBeVisible();
			await expect(
				page
					.getByRole( 'table' )
					.getByText( /^blocked:/ )
					.first()
			).toBeVisible( { timeout: 10000 } );
		} finally {
			await setAiLimit( 0 );
		}
	} );

	test( 'The site-wide monthly token limit is set on the AI Usage Limits page', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const resetSiteLimit = () =>
			requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: {
					'wpai_feature_ai-request-logging_field_monthly_token_limit': 0,
					'wpai_feature_ai-request-logging_field_alert_threshold': 80,
				},
			} );

		await enableExperiment( admin, page, EXPERIMENT_LABEL );
		await resetSiteLimit();

		try {
			await visitUsageLimitsPage( admin );
			await expect(
				page.getByRole( 'heading', { name: 'AI Usage Limits' } )
			).toBeVisible();
			await expect(
				page.getByText( 'No site-wide limit is set.', { exact: false } )
			).toBeVisible();

			await page
				.getByRole( 'spinbutton', {
					name: 'Monthly token limit',
					exact: true,
				} )
				.fill( '100000' );
			await page
				.getByRole( 'spinbutton', {
					name: 'Alert threshold (% of the token limit)',
				} )
				.fill( '90' );
			await page
				.getByRole( 'button', { name: 'Save', exact: true } )
				.click();

			await expect(
				page
					.getByTestId( 'snackbar' )
					.getByText( 'Site-wide token limit saved.' )
			).toBeVisible();
			await expect(
				page.getByRole( 'meter', { name: 'Tokens used this month' } )
			).toBeVisible();

			// The logs page shows the limit and links back to this page.
			await visitRequestLogsPage( admin );
			await expect(
				page.getByText( /of 100,000 tokens used/ )
			).toBeVisible();
			await page
				.getByRole( 'link', { name: 'Change token limit' } )
				.click();
			await expect(
				page.getByRole( 'heading', { name: 'AI Usage Limits' } )
			).toBeVisible();

			// Removing the limit also removes the button, so focus moves to the field.
			await page
				.getByRole( 'button', { name: 'Remove limit', exact: true } )
				.click();
			await expect(
				page.getByRole( 'spinbutton', {
					name: 'Monthly token limit',
					exact: true,
				} )
			).toBeFocused();
		} finally {
			await resetSiteLimit();
		}
	} );

	test( 'A user over the monthly token limit for their role is blocked', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const setAdministratorLimit = ( limit ) =>
			requestUtils.rest( {
				method: 'POST',
				path: '/ai/v1/logs/role-limits',
				data: { role: 'administrator', limit },
			} );

		await enableExperiment( admin, page, EXPERIMENT_LABEL );
		await enableExperiment( admin, page, 'Title Generation' );
		await purgeRequestLogs( requestUtils );
		await setAdministratorLimit( 0 );

		try {
			await generateTitle( admin, editor );
			const modal = page.getByRole( 'dialog', {
				name: 'Title suggestion',
			} );
			await modal.getByRole( 'button', { name: 'Insert' } ).click();
			await expect( modal ).not.toBeVisible();

			await visitUsageLimitsPage( admin );

			const roleCard = page.locator( '.ai-request-logs__role-limits' );
			const roleRow = roleCard.getByRole( 'row' ).filter( {
				has: page.getByRole( 'rowheader', {
					name: 'Administrator',
					exact: true,
				} ),
			} );
			await roleRow
				.getByRole( 'button', {
					name: 'Set a monthly token limit for Administrator',
				} )
				.click();
			await roleRow
				.getByRole( 'spinbutton', {
					name: 'Monthly token limit for Administrator',
				} )
				.fill( '500' );
			await roleRow
				.getByRole( 'button', { name: 'Save', exact: true } )
				.click();

			await expect( roleRow.getByText( '500 tokens' ) ).toBeVisible();
			await expect(
				roleCard
					.getByRole( 'row' )
					.filter( { hasText: 'Administrator' } )
					.getByText( 'Limit exceeded' )
			).toBeVisible();

			// The next request from this user is blocked, whichever plugin makes it.
			const blockedResponse = page.waitForResponse( ( response ) =>
				decodeURIComponent( response.url() ).includes(
					'abilities/ai/title-generation/run'
				)
			);
			await generateTitle( admin, editor );
			expect( ( await blockedResponse ).ok() ).toBe( false );
			await expect(
				page
					.getByText(
						/You have exceeded the monthly AI limit of .* tokens for your role/
					)
					.first()
			).toBeVisible();

			await visitRequestLogsPage( admin );
			await expect(
				page.getByText(
					/are blocked until .* because they exceeded the monthly token limit for their role/
				)
			).toBeVisible();
		} finally {
			await setAdministratorLimit( 0 );
		}
	} );

	test( 'Period selector switches the table data window', async ( {
		admin,
		page,
	} ) => {
		await visitRequestLogsPage( admin );

		const periodSelect = page.getByLabel( 'Time period' );

		// Make sure the request is for the logs list, not the filters or summary.
		const isLogsListRequest = ( req ) => {
			const url = decodeURIComponent( req.url() );
			return (
				url.includes( 'ai/v1/logs' ) &&
				! url.includes( '/logs/summary' ) &&
				! url.includes( '/logs/filters' )
			);
		};

		// Check if the request includes the date_from parameter
		const isDateFromRequest = ( req ) => {
			const url = decodeURIComponent( req.url() );
			return url.includes( 'date_from=' );
		};

		// Switching to "Last Minute" should fire a new logs request scoped by date_from
		const minuteRequestPromise = page.waitForRequest(
			( req ) => isLogsListRequest( req ) && isDateFromRequest( req )
		);
		await periodSelect.selectOption( 'minute' );
		const minuteRequest = await minuteRequestPromise;
		expect( decodeURIComponent( minuteRequest.url() ) ).toContain(
			'date_from='
		);

		// Switching to "All Time" should fire a request without date_from
		const allTimeRequestPromise = page.waitForRequest(
			( req ) => isLogsListRequest( req ) && ! isDateFromRequest( req )
		);
		await periodSelect.selectOption( 'all' );
		const allTimeRequest = await allTimeRequestPromise;
		expect( decodeURIComponent( allTimeRequest.url() ) ).not.toContain(
			'date_from='
		);
	} );

	test( 'Search box filters table rows', async ( { admin, page } ) => {
		await visitRequestLogsPage( admin );

		// Make sure there is at least one row in the table (from previous test)
		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
				.first()
		).toBeVisible();

		const searchBox = page.getByRole( 'searchbox' );

		// Search for an operation that doesn't exist
		await searchBox.fill( 'this-operation-does-not-exist' );

		await expect( page.getByText( 'No results' ) ).toBeVisible();
		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
		).toHaveCount( 0 );

		// Clearing the search restores the row
		await searchBox.clear();

		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
				.first()
		).toBeVisible();
	} );

	test( 'Deleting all logs clears the table', async ( { admin, page } ) => {
		await visitRequestLogsPage( admin );

		// Make sure there is at least one row in the table (from previous test)
		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
				.first()
		).toBeVisible();

		await page.getByLabel( 'Logs to delete' ).selectOption( 'All logs' );

		const deleteButton = page.getByRole( 'button', {
			name: 'Delete',
			exact: true,
		} );
		await deleteButton.click();

		// The confirmation names the chosen scope and focuses Cancel
		await expect( page.getByText( 'Delete all logs?' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Cancel' } )
		).toBeFocused();

		const deleteResponsePromise = page.waitForResponse( ( response ) =>
			decodeURIComponent( response.url() ).includes( 'before_days=' )
		);
		await page.getByRole( 'button', { name: 'Yes, Delete' } ).click();

		// "All logs" sends before_days=0, which deletes everything
		const deleteResponse = await deleteResponsePromise;
		expect( decodeURIComponent( deleteResponse.url() ) ).toContain(
			'before_days=0'
		);
		expect( deleteResponse.ok() ).toBe( true );
		await expect(
			page
				.getByRole( 'button', {
					name: 'Dismiss this notice',
					exact: true,
				} )
				.getByText( 'All logs have been deleted.', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Delete', exact: true } )
		).toBeFocused();

		// Make sure the table is empty
		await expect( page.getByText( 'No results' ) ).toBeVisible();
		await expect(
			page
				.getByRole( 'table' )
				.getByText( 'openai:responses', { exact: true } )
		).toHaveCount( 0 );
	} );

	test( 'Deleting logs older than a chosen age keeps newer logs', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await enableExperiment( admin, page, EXPERIMENT_LABEL );

		await purgeRequestLogs( requestUtils );
		await seedRequestLog( requestUtils, 400, 'e2e:year-old' );
		await seedRequestLog( requestUtils, 100, 'e2e:months-old' );

		await visitRequestLogsPage( admin );

		const deleteButton = page.getByRole( 'button', {
			name: 'Delete',
			exact: true,
		} );

		// Old logs can be deleted even when the default "Last 24 Hours" view is empty
		await expect( page.getByText( 'No results' ) ).toBeVisible();
		await expect( deleteButton ).toBeEnabled();

		await seedRequestLog( requestUtils, 0, 'e2e:recent' );
		await page.reload();

		// Show every log so old entries are visible in the table
		await page.getByLabel( 'Time period' ).selectOption( 'all' );

		const table = page.getByRole( 'table' );
		for ( const operation of [
			'e2e:year-old',
			'e2e:months-old',
			'e2e:recent',
		] ) {
			await expect(
				table.getByText( operation, { exact: true } )
			).toBeVisible();
		}

		await page
			.getByLabel( 'Logs to delete' )
			.selectOption( 'Older than 90 days' );

		// Cancelling keeps every log and returns focus to the Delete button
		await deleteButton.click();
		await expect(
			page.getByText( 'Delete logs older than 90 days?' )
		).toBeVisible();
		await page.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( deleteButton ).toBeFocused();
		await expect(
			table.getByText( 'e2e:year-old', { exact: true } )
		).toBeVisible();

		// Confirming deletes only the logs older than 90 days
		await deleteButton.click();
		const deleteResponsePromise = page.waitForResponse( ( response ) =>
			decodeURIComponent( response.url() ).includes( 'before_days=' )
		);
		await page.getByRole( 'button', { name: 'Yes, Delete' } ).click();

		const deleteResponse = await deleteResponsePromise;
		expect( decodeURIComponent( deleteResponse.url() ) ).toContain(
			'before_days=90'
		);
		expect( ( await deleteResponse.json() ).deleted ).toBe( 2 );
		await expect(
			page
				.getByRole( 'button', {
					name: 'Dismiss this notice',
					exact: true,
				} )
				.getByText( '2 log entries have been deleted.', {
					exact: true,
				} )
		).toBeVisible();
		await expect( deleteButton ).toBeFocused();

		await expect(
			table.getByText( 'e2e:year-old', { exact: true } )
		).toHaveCount( 0 );
		await expect(
			table.getByText( 'e2e:months-old', { exact: true } )
		).toHaveCount( 0 );
		await expect(
			table.getByText( 'e2e:recent', { exact: true } )
		).toBeVisible();

		await purgeRequestLogs( requestUtils );
	} );
} );
