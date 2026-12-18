/**
 * WordPress dependencies
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const tools = [
	[ 'abilities-explorer', 'Abilities Explorer', 'ai-abilities-explorer' ],
	[ 'ai-request-logging', 'AI Request Logs', 'ai-request-logs' ],
	[ 'ai-request-logging', 'AI Usage Limits', 'ai-usage-limits' ],
	[ 'mcp-adapter', 'MCP Access', 'ai-mcp-access' ],
	[ 'connector-approval', 'Connector Approvals', 'ai-connector-approval' ],
];

test.beforeAll( async ( { requestUtils } ) => {
	await requestUtils.activatePlugin( 'ai' );
} );

test( 'Available Tools lists only enabled AI tools', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const settingsPath = '/wp/v2/settings';
	const settings = await requestUtils.rest( { path: settingsPath } );
	const features = [ ...new Set( tools.map( ( [ id ] ) => id ) ) ];
	const keys = features.map( ( id ) => `wpai_feature_${ id }_enabled` );
	const updateSettings = ( data ) =>
		requestUtils.rest( { path: settingsPath, method: 'POST', data } );
	const main = page.getByRole( 'main' );
	const heading = main.getByRole( 'heading', {
		name: 'AI Tools',
		exact: true,
	} );
	const toolList = main.getByRole( 'list' ).filter( {
		has: page.getByRole( 'link', {
			name: /^(Abilities Explorer|AI Request Logs|AI Usage Limits|MCP Access|Connector Approvals)$/,
		} ),
	} );
	const menu = page.getByRole( 'navigation', {
		name: 'Main menu',
		exact: true,
	} );

	try {
		for ( const enabled of [ [ 0, 1, 2, 3 ], [ 1 ], [] ] ) {
			await updateSettings(
				Object.fromEntries(
					keys.map( ( key, index ) => [
						key,
						enabled.includes( index ),
					] )
				)
			);
			await admin.visitAdminPage(
				'tools.php',
				'ai-e2e-skip-mcp-install=1'
			);
			const enabledFeatures = enabled.map(
				( index ) => features[ index ]
			);
			const enabledTools = tools.filter( ( [ id ] ) =>
				enabledFeatures.includes( id )
			);

			await expect( heading ).toHaveCount( enabled.length ? 1 : 0 );
			await expect( toolList.getByRole( 'link' ) ).toHaveCount(
				enabledTools.length
			);

			for ( const tool of tools ) {
				const [ , name, slug ] = tool;
				const link = toolList.getByRole( 'link', {
					name,
					exact: true,
				} );
				const menuLink = menu.getByRole( 'link', {
					name,
					exact: true,
				} );
				if ( enabledTools.includes( tool ) ) {
					const url = `tools.php?page=${ slug }`;
					await expect( menuLink ).toHaveAttribute( 'href', url );
					await expect( link ).toHaveAttribute(
						'href',
						new URL( url, page.url() ).href
					);
				} else {
					await expect( menuLink ).toHaveCount( 0 );
					await expect( link ).toHaveCount( 0 );
				}
			}

			if ( enabledTools.length === tools.length ) {
				for ( const [ , name, slug ] of tools ) {
					await admin.visitAdminPage(
						'tools.php',
						`page=${ slug }&ai-e2e-skip-mcp-install=1`
					);
					await expect(
						page.getByRole( 'heading', { name, exact: true } )
					).toBeVisible();
				}
			}
		}
	} finally {
		await updateSettings(
			Object.fromEntries(
				keys.map( ( key ) => [ key, Boolean( settings[ key ] ) ] )
			)
		);
	}
} );
