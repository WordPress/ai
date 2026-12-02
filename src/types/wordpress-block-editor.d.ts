/**
 * Stubs for types used by `@wordpress/block-editor` that WP7.0 supports but are missing from its type declarations.
 *
 * @todo Reevaluate (and drop) when the package is updated with the minimum WordPress version that includes these type declarations.
 */

/**
 * External dependencies
 */
import type { ReactNode } from 'react';

declare module '@wordpress/block-editor' {
	interface BlockSettingsMenuControlsFillProps {
		selectedBlocks: string[];
		selectedClientIds: string[];
		onClose: () => void;
	}

	export const BlockSettingsMenuControls: ( props: {
		children: (
			fillProps: BlockSettingsMenuControlsFillProps
		) => ReactNode;
	} ) => ReactNode;
}
