/**
 * SEO plugin editor adapters for applying and reading the meta description.
 *
 * The active SEO plugin is detected server-side and passed to the client as
 * `window.aiMetaDescriptionData.seoPlugin`. Adapter selection is keyed by that slug.
 *
 * The default adapter writes to core/editor post meta, which works for the fallback meta
 * key and for any SEO plugin whose meta key is REST-registered for the current post type.
 * Plugin-specific adapters instead target the plugin's own editor store so the value
 * updates the plugin UI and persists on every post type.
 */

/**
 * WordPress dependencies
 */
import { dispatch, select as dataSelect, subscribe } from '@wordpress/data';
import type { SelectFunction } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { applyFilters } from '@wordpress/hooks';

/**
 * Context available when reading the current description.
 */
export interface ReadContext {
	metaKey: string;
}

/**
 * Context available when applying a description.
 */
export interface ApplyContext extends ReadContext {
	meta: Record< string, string > | undefined;
	editPost: ( edits: Record< string, unknown > ) => unknown;
}

/**
 * Encapsulates how to write and read a meta description for a given SEO plugin.
 */
export interface SeoEditorAdapter {
	/**
	 * Optional source for a description held outside the data stores, such as a meta box field.
	 *
	 * A snapshot of `undefined` means the source is unavailable, and the modal then
	 * disables Apply and offers copy only.
	 */
	externalDescription?: {
		subscribe: ( onChange: () => void ) => () => void;
		getSnapshot: () => string | undefined;
	};

	/**
	 * Writes the description so the SEO plugin UI updates and the value persists on save.
	 *
	 * @param text Description to apply.
	 * @param ctx  Apply context.
	 */
	apply: ( text: string, ctx: ApplyContext ) => void;

	/**
	 * Reads the currently stored description for display.
	 *
	 * @param select The `useSelect` select function.
	 * @param ctx    Read context.
	 * @return The current description, or an empty string.
	 */
	read: ( select: SelectFunction, ctx: ReadContext ) => string;
}

const YOAST_STORE = 'yoast-seo/editor';
const RANK_MATH_STORE = 'rank-math';

/**
 * Default adapter: stores the description in core/editor post meta.
 */
export const defaultAdapter: SeoEditorAdapter = {
	apply: ( text, { metaKey, meta, editPost } ) => {
		editPost( { meta: { ...meta, [ metaKey ]: text } } );
	},
	read: ( select, { metaKey } ) => {
		const meta = select( editorStore ).getEditedPostAttribute( 'meta' ) as
			Record< string, string > | undefined;
		return meta?.[ metaKey ] ?? '';
	},
};

/**
 * Yoast adapter: writes to the `yoast-seo/editor` store.
 *
 * Yoast exposes `_yoast_wpseo_metadesc` to REST only for the `post` post type, so core/editor
 * meta cannot round-trip on pages or CPTs. Writing to Yoast's own store updates the snippet
 * editor UI and persists via Yoast's metabox save on every post type. The extra `editPost`
 * marks the editor dirty so the Save button enables (and persists via REST on `post`).
 */
export const yoastAdapter: SeoEditorAdapter = {
	apply: ( text, { metaKey, meta, editPost } ) => {
		try {
			const yoast = dispatch( YOAST_STORE ) as unknown as
				| { updateData?: ( data: { description: string } ) => void }
				| undefined;
			yoast?.updateData?.( { description: text } );
		} catch {
			// Yoast store not registered; the editPost below still applies the value.
		}

		// Mark the editor dirty on every post type; also persists via REST on `post`.
		editPost( { meta: { ...meta, [ metaKey ]: text } } );
	},
	read: ( select, { metaKey } ) => {
		try {
			const yoast = select( YOAST_STORE ) as unknown as
				{ getSnippetEditorDescription?: () => string } | undefined;
			if ( typeof yoast?.getSnippetEditorDescription === 'function' ) {
				return yoast.getSnippetEditorDescription() ?? '';
			}
		} catch {
			// Fall through to the core/editor meta fallback below.
		}

		return defaultAdapter.read( select, { metaKey } );
	},
};

/**
 * Rank Math adapter: writes to the `rank-math` store.
 *
 * Rank Math does not expose `rank_math_description` to REST, so core/editor meta is dropped on
 * save. Its `updateDescription` action instead adds the key to the store's dirty metadata, which
 * Rank Math persists through its own `rankmath/v1/updateMeta` request when the post is saved.
 * `updateSerpDescription` refreshes the snippet preview, as Rank Math's own description field
 * does. The extra `editPost` marks the editor dirty so the Save button enables.
 */
export const rankMathAdapter: SeoEditorAdapter = {
	apply: ( text, { metaKey, meta, editPost } ) => {
		try {
			const rankMath = dispatch( RANK_MATH_STORE ) as unknown as
				| {
						updateDescription?: ( description: string ) => void;
						updateSerpDescription?: ( description: string ) => void;
				  }
				| undefined;
			rankMath?.updateDescription?.( text );
			rankMath?.updateSerpDescription?.( text );
		} catch {
			// Rank Math store not registered; the editPost below still applies the value.
		}

		// Mark the editor dirty so the post can be saved.
		editPost( { meta: { ...meta, [ metaKey ]: text } } );
	},
	read: ( select, { metaKey } ) => {
		try {
			const rankMath = select( RANK_MATH_STORE ) as unknown as
				{ getDescription?: () => string } | undefined;
			if ( typeof rankMath?.getDescription === 'function' ) {
				return rankMath.getDescription() ?? '';
			}
		} catch {
			// Fall through to the core/editor meta fallback below.
		}

		return defaultAdapter.read( select, { metaKey } );
	},
};

/**
 * Returns The SEO Framework's meta box description field.
 *
 * @return The description textarea, or null when the meta box is unavailable.
 */
function getTsfDescriptionField(): HTMLTextAreaElement | null {
	return document.querySelector( '#autodescription_description' );
}

/**
 * The SEO Framework adapter: writes to its meta box field.
 */
const theSeoFrameworkAdapter: SeoEditorAdapter = {
	externalDescription: {
		subscribe: ( onChange ) => {
			const onInput = ( event: Event ) => {
				if ( event.target === getTsfDescriptionField() ) {
					onChange();
				}
			};

			document.addEventListener( 'input', onInput, true );
			return () => document.removeEventListener( 'input', onInput, true );
		},
		getSnapshot: () => getTsfDescriptionField()?.value,
	},
	apply: ( text, context ) => {
		const field = getTsfDescriptionField();
		if ( ! field ) {
			return;
		}

		field.value = text;
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		// Mark the post dirty so WordPress saves the metabox with the post.
		defaultAdapter.apply( text, context );
	},
	read: defaultAdapter.read,
};

/**
 * The globals All in One SEO adds to the editor.
 */
interface AioseoWindow extends Window {
	aioseo?: {
		user?: {
			canManage?: boolean;
			capabilities?: { aioseo_page_general_settings?: boolean };
		};
	};
	aioseoBus?: {
		$emit?: ( event: string, data?: { description: string } ) => void;
	};
}

/**
 * Returns the description from All in One SEO's REST field.
 *
 * All in One SEO rejects the whole post save when the field is sent by a user who cannot edit
 * its settings, so the description is reported as unavailable to them.
 *
 * @return The description, or undefined when the user or the post cannot store one.
 */
function getAioseoDescription(): string | undefined {
	const user = ( window as AioseoWindow ).aioseo?.user;
	if (
		! user?.canManage &&
		! user?.capabilities?.aioseo_page_general_settings
	) {
		return undefined;
	}

	const data = dataSelect( editorStore ).getEditedPostAttribute(
		'aioseo_meta_data'
	) as { description?: string | null } | undefined;

	return data && ( data.description ?? '' );
}

/**
 * All in One SEO adapter: writes to its `aioseo_meta_data` REST field.
 *
 * All in One SEO keeps descriptions in its own table and ignores `_aioseo_description` post meta.
 * Its meta box is saved after the REST request, so it is updated as well. Otherwise it would
 * overwrite the new description with the one it loaded.
 */
const aioseoAdapter: SeoEditorAdapter = {
	externalDescription: {
		subscribe: ( onChange ) => subscribe( onChange, editorStore ),
		getSnapshot: getAioseoDescription,
	},
	apply: ( text, { editPost } ) => {
		editPost( { aioseo_meta_data: { description: text } } );

		const bus = ( window as AioseoWindow ).aioseoBus;
		bus?.$emit?.( 'standalone-update-post', { description: text } );
		// The description input only shows a new value once it is rendered again.
		bus?.$emit?.( 'updateDescriptionKey' );
	},
	read: () => getAioseoDescription() ?? '',
};

/**
 * Registry of SEO plugin adapters, keyed by the plugin slug from `SEO_Integration`.
 */
const ADAPTERS: Record< string, SeoEditorAdapter > = {
	'yoast-seo': yoastAdapter,
	'rank-math': rankMathAdapter,
	'the-seo-framework': theSeoFrameworkAdapter,
	'all-in-one-seo': aioseoAdapter,
};

/**
 * Returns the editor adapter for the active SEO plugin, or the default adapter.
 *
 * @param slug The active SEO plugin slug, or null when none is detected.
 * @return The matching adapter.
 */
export function getAdapter( slug: string | null ): SeoEditorAdapter {
	/**
	 * Filters the SEO plugin editor adapters.
	 *
	 * Lets third parties register a store-based adapter for an SEO plugin. Plugins registered
	 * only via the PHP `wpai_meta_description_seo_plugins` filter fall back to the default
	 * (core/editor meta) adapter.
	 *
	 * @param {Record<string, SeoEditorAdapter>} adapters Map of plugin slug to adapter.
	 */
	const adapters = applyFilters(
		'ai.metaDescription.seoAdapters',
		ADAPTERS
	) as Record< string, SeoEditorAdapter >;

	return ( slug && adapters[ slug ] ) || defaultAdapter;
}
