/**
 * Stubs for types used by `@wordpress/data` that WP7.0 supports but are missing from its type declarations.
 *
 * @todo Reevaluate (and drop) when the package is updated with the minimum WordPress version that includes these type declarations.
 */

/**
 * WordPress dependencies
 */
import type { CurriedSelectorsOf, StoreDescriptor } from '@wordpress/data';

/**
 * Actions that `@wordpress/data` adds to every store.
 */
export interface MetadataActions {
	invalidateResolution: (
		selectorName: string,
		args: unknown[]
	) => Promise< void >;
	invalidateResolutionForStoreSelector: (
		selectorName: string
	) => Promise< void >;
}

/**
 * Selectors that `@wordpress/data` adds to every store.
 */
export interface MetadataSelectors {
	hasFinishedResolution: (
		selectorName: string,
		args?: unknown[] | null
	) => boolean;
}

declare module '@wordpress/data' {
	interface DataRegistry {
		select: < S extends StoreDescriptor< any > >(
			store: S
		) => CurriedSelectorsOf< S >;
	}
}
