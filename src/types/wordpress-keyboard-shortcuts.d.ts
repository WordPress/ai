/**
 * Stubs for types used by `@wordpress/keyboard-shortcuts` that WP7.0 supports but are missing from its type declarations.
 *
 * @todo Reevaluate (and drop) when the package is updated with the minimum WordPress version that includes these type declarations.
 */

declare module '@wordpress/keyboard-shortcuts' {
	import type { ReduxStoreConfig, StoreDescriptor } from '@wordpress/data';
	import type { WPKeycodeModifier } from '@wordpress/keycodes';

	export interface ShortcutKeyCombination {
		character: string;
		modifier: WPKeycodeModifier | undefined;
	}

	export interface ShortcutConfig {
		name: string;
		category: string;
		description: string;
		keyCombination: ShortcutKeyCombination;
		aliases?: ShortcutKeyCombination[];
	}

	export const store: StoreDescriptor<
		ReduxStoreConfig<
			unknown,
			{
				registerShortcut: ( config: ShortcutConfig ) => {
					type: 'REGISTER_SHORTCUT';
				};
				unregisterShortcut: ( name: string ) => {
					type: 'UNREGISTER_SHORTCUT';
				};
			},
			{
				getShortcutKeyCombination: (
					state: unknown,
					name: string
				) => ShortcutKeyCombination | null;
				getShortcutRepresentation: (
					state: unknown,
					name: string,
					representation?: 'display' | 'raw' | 'ariaLabel'
				) => string | null;
				getShortcutDescription: (
					state: unknown,
					name: string
				) => string | null;
				getShortcutAliases: (
					state: unknown,
					name: string
				) => ShortcutKeyCombination[];
				getAllShortcutKeyCombinations: (
					state: unknown,
					name: string
				) => ShortcutKeyCombination[];
				getAllShortcutRawKeyCombinations: (
					state: unknown,
					name: string
				) => Array< string | null >;
				getCategoryShortcuts: (
					state: unknown,
					categoryName: string
				) => string[];
			}
		>
	>;
}
