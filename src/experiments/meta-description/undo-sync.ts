/**
 * Keeps an SEO plugin's own description in step with the editor's Undo and Redo.
 *
 * Undo only reverts the post edit made when a description is applied, not the value written to
 * the SEO plugin's store. Without this, the next save stores the description the user undid.
 */

/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { select, subscribe } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import type { ApplyContext, SeoEditorAdapter } from './seo-adapters';

interface AppliedDescription {
	postId: unknown;
	metaBefore: string | undefined;
	before: string;
	after: string;
}

/**
 * Returns the edited value of the description's meta key.
 *
 * @param metaKey The meta key.
 * @return The value, or undefined when the key is not in the post's meta.
 */
function getEditedMeta( metaKey: string ): string | undefined {
	const meta = select( editorStore ).getEditedPostAttribute( 'meta' ) as
		Record< string, string > | undefined;
	return meta?.[ metaKey ];
}

const applied: AppliedDescription[] = [];
let lastMeta: string | undefined;
let unsubscribe: ( () => void ) | undefined;

/**
 * Applies a description, and mirrors a later Undo or Redo of it to the SEO plugin's store.
 *
 * @param adapter The active SEO plugin's adapter.
 * @param text    Description to apply.
 * @param ctx     Apply context.
 */
export function applyWithUndoSync(
	adapter: SeoEditorAdapter,
	text: string,
	ctx: ApplyContext
): void {
	const { write } = adapter;
	if ( ! write ) {
		adapter.apply( text, ctx );
		return;
	}

	const { metaKey } = ctx;
	const entry: AppliedDescription = {
		postId: select( editorStore ).getCurrentPostId(),
		metaBefore: getEditedMeta( metaKey ),
		before: adapter.read( select, { metaKey } ),
		after: text,
	};

	// Stop listening while applying, so the edit itself is not taken for a Redo.
	unsubscribe?.();
	adapter.apply( text, ctx );
	applied.push( entry );
	lastMeta = getEditedMeta( metaKey );

	unsubscribe = subscribe( () => {
		const previousMeta = lastMeta;
		lastMeta = getEditedMeta( metaKey );

		// Saving also drops edits to meta that is not in REST. That is not an Undo.
		if (
			lastMeta === previousMeta ||
			select( editorStore ).isSavingPost()
		) {
			return;
		}

		const postId = select( editorStore ).getCurrentPostId();
		const current = adapter.read( select, { metaKey } );

		// Requiring the applied text to still be there keeps a later edit made in the SEO plugin.
		for ( const item of [ ...applied ].reverse() ) {
			if ( item.postId !== postId ) {
				continue;
			}

			if (
				previousMeta === item.after &&
				lastMeta === item.metaBefore &&
				current === item.after
			) {
				write( item.before );
				return;
			}

			if (
				previousMeta === item.metaBefore &&
				lastMeta === item.after &&
				current === item.before
			) {
				write( item.after );
				return;
			}
		}
	}, coreStore );
}
