/**
 * Stubs for types used by `@wordpress/blocks` that WP7.0 supports but are missing from its type declarations.
 *
 * @todo Reevaluate (and drop) when the package is updated with the minimum WordPress version that includes these type declarations.
 */

/**
 * WordPress dependencies
 */
import type {} from '@wordpress/blocks';

declare module '@wordpress/blocks' {
	interface BlockSupports {
		readonly renaming?: boolean | undefined;
	}
}
