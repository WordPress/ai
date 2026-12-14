/**
 * Keeps Wapuu's toolbar message on the Connectors screen in step with the
 * providers that are connected, so it changes as soon as a key is saved.
 */

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { store as coreStore } from '@wordpress/core-data';
import { select, subscribe } from '@wordpress/data';

interface Provider {
	/** The site setting the Connectors screen saves the API key to. */
	settingName: string;
	name: string;
	isConnected: boolean;
	/** Whether the key comes from an environment variable or constant. */
	isFixed: boolean;
}

interface ConnectorsData {
	nodeId: string;
	providers: Provider[];
	pending: { label: string; sprite: string };
	connected: { label: string; labelWithName: string; sprite: string };
}

declare global {
	interface Window {
		aiOnboardingConnectorsData?: ConnectorsData;
	}
}

/**
 * Returns the names of the providers that are connected.
 *
 * @param providers The providers that connect with an API key.
 * @param settings  The site settings, once they have loaded.
 * @return The provider names.
 */
function getConnectedNames(
	providers: Provider[],
	settings: Record< string, unknown > | undefined
): string[] {
	return providers
		.filter( ( provider ) => {
			if ( provider.isFixed || ! settings ) {
				return provider.isConnected;
			}

			return Boolean( settings[ provider.settingName ] );
		} )
		.map( ( provider ) => provider.name );
}

/**
 * Starts watching the site settings and updates the toolbar item on change.
 *
 * @param data The data passed from PHP.
 */
function init( data: ConnectorsData ): void {
	const item = document.getElementById( `wp-admin-bar-${ data.nodeId }` );
	const label = item?.querySelector( '.ab-label' );
	if ( ! item || ! label ) {
		return;
	}

	const sprite = item.querySelector( 'img' );

	// The page arrives showing the right message. It only changes when the
	// connected providers do, so a provider that is connected some other way
	// than an API key keeps the message PHP chose.
	let previous = getConnectedNames( data.providers, undefined ).join( '|' );

	subscribe( () => {
		const settings = select( coreStore ).getEntityRecord(
			'root',
			'site'
		) as Record< string, unknown > | undefined;
		if ( ! settings ) {
			return;
		}

		const names = getConnectedNames( data.providers, settings );
		const current = names.join( '|' );
		if ( current === previous ) {
			return;
		}
		previous = current;

		let text = data.pending.label;
		let spriteUrl = data.pending.sprite;
		if ( names.length > 0 ) {
			text =
				names.length === 1 && names[ 0 ]
					? data.connected.labelWithName.replace( '%s', names[ 0 ] )
					: data.connected.label;
			spriteUrl = data.connected.sprite;
		}

		label.textContent = text;
		if ( sprite && spriteUrl ) {
			sprite.setAttribute( 'src', spriteUrl );
		}
		speak( text );
	}, coreStore );
}

if ( window.aiOnboardingConnectorsData ) {
	init( window.aiOnboardingConnectorsData );
}
