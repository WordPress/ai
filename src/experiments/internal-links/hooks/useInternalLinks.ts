/**
 * WordPress dependencies
 */
import { dispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useState } from '@wordpress/element';
import { store as noticesStore } from '@wordpress/notices';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { runAbility } from '../../../utils/run-ability';
import { ensureProvider } from '../../../utils/provider-status';
import { hasMinimumContent } from '../../../utils/character-count';
import {
	flattenBlocks,
	getBlockHTML,
	getEditableTextAttribute,
	getPostContentBlockContext,
	type BlockWithClientId,
} from '../../../utils/blocks';
import { getLinkInsertion, type LinkSuggestion } from '../utils/link-insertion';
import '../types.d.ts';

export type { LinkSuggestion } from '../utils/link-insertion';

const NOTICE_ID = 'ai_internal_links_error';
const MINIMUM_CONTENT_COUNT_DEFAULT = 75;

interface SuggestionResponse {
	suggestions: LinkSuggestion[];
}

/**
 * Returns the set of anchor texts already hyperlinked in the post HTML.
 *
 * Parses every <a> element from the raw post content so that suggestions
 * whose anchor_text is already linked can be excluded from the results.
 *
 * @param html Raw HTML post content.
 * @return Set of already-linked text strings (lowercased for comparison).
 */
function getLinkedAnchorTexts( html: string ): Set< string > {
	const div = document.createElement( 'div' );
	div.innerHTML = html;
	const linked = new Set< string >();
	div.querySelectorAll( 'a' ).forEach( ( anchor ) => {
		const text = anchor.textContent?.trim();
		if ( text ) {
			linked.add( text.toLowerCase() );
		}
	} );
	return linked;
}

/**
 * Applies a link only when its anchor and context identify one editable range.
 *
 * @param suggestion The accepted link suggestion.
 * @param blocks     All blocks in the editor.
 * @return Whether the link was inserted.
 */
function applyLinkToBlock(
	suggestion: LinkSuggestion,
	blocks: BlockWithClientId[]
): boolean {
	const editableBlocks = flattenBlocks( blocks ).filter(
		( block ) => !! getEditableTextAttribute( block )
	);
	const insertion = getLinkInsertion(
		editableBlocks.map( ( block ) => getBlockHTML( block ) ),
		suggestion
	);
	if ( ! insertion ) {
		return false;
	}

	const block = editableBlocks[ insertion.index ]!;
	const attributeKey = getEditableTextAttribute( block )!;
	dispatch( blockEditorStore ).updateBlockAttributes( block.clientId, {
		[ attributeKey ]: insertion.html,
	} );
	return true;
}

/**
 * Hook for Internal Link Suggestions functionality.
 *
 * @return State and handlers for the internal links feature.
 */
export function useInternalLinks(): {
	isLoading: boolean;
	suggestions: LinkSuggestion[];
	isContentTooShort: boolean;
	minContentLength: number;
	fetchSuggestions: () => Promise< void >;
	acceptSuggestion: ( suggestion: LinkSuggestion ) => void;
	dismissSuggestion: ( suggestion: LinkSuggestion ) => void;
} {
	const [ isLoading, setIsLoading ] = useState< boolean >( false );
	const [ suggestions, setSuggestions ] = useState< LinkSuggestion[] >( [] );

	const minContentLength: number = parseInt(
		window.aiInternalLinksData?.minContentLength ??
			String( MINIMUM_CONTENT_COUNT_DEFAULT ),
		10
	);

	const maxSuggestions: number = parseInt(
		window.aiInternalLinksData?.maxSuggestions ?? '5',
		10
	);

	const { content, postId } = useSelect( ( selectStore ) => {
		const editor = selectStore( editorStore );
		return {
			content: editor.getEditedPostContent() as string,
			postId: editor.getCurrentPostId() as number,
		};
	}, [] );

	const isContentTooShort = ! hasMinimumContent( content, minContentLength );

	const fetchSuggestions = async () => {
		if ( ! ensureProvider( NOTICE_ID ) ) {
			return;
		}

		if (
			isContentTooShort ||
			! window.aiInternalLinksData?.embeddingsReady
		) {
			return;
		}

		setIsLoading( true );
		setSuggestions( [] );

		dispatch( noticesStore ).removeNotice( NOTICE_ID );

		const alreadyLinked = getLinkedAnchorTexts( content );
		const excludedAnchors = [ ...alreadyLinked ];

		try {
			const result = await runAbility< SuggestionResponse >(
				'ai/internal-links',
				{
					post_content: content,
					post_id: postId,
					max_suggestions: maxSuggestions,
					excluded_anchors: excludedAnchors,
				}
			);

			const fetchedSuggestions = result?.suggestions ?? [];
			setSuggestions( fetchedSuggestions );

			if ( fetchedSuggestions.length === 0 ) {
				dispatch( noticesStore ).createNotice(
					'info',
					__(
						'No internal link suggestions found for this content.',
						'ai'
					),
					{ type: 'snackbar' }
				);
			}
		} catch ( error: any ) {
			dispatch( noticesStore ).createErrorNotice(
				error?.message ?? String( error ),
				{
					id: NOTICE_ID,
					isDismissible: true,
				}
			);
		} finally {
			setIsLoading( false );
		}
	};

	const acceptSuggestion = ( suggestion: LinkSuggestion ) => {
		const { allBlocks, isMissingPostContent } =
			getPostContentBlockContext();
		const applied =
			! isMissingPostContent &&
			applyLinkToBlock( suggestion, allBlocks as BlockWithClientId[] );

		if ( applied ) {
			// Remove from the list only on confirmed insertion.
			setSuggestions( ( prev ) =>
				prev.filter( ( s ) => s.anchor_text !== suggestion.anchor_text )
			);

			dispatch( noticesStore ).createSuccessNotice(
				__(
					'Internal link applied. Save the post to keep the change.',
					'ai'
				),
				{ type: 'snackbar' }
			);
		} else {
			// Anchor text could not be located in the block content — leave the
			// suggestion visible so the editor can dismiss it manually.
			dispatch( noticesStore ).createErrorNotice(
				__(
					'Could not insert the link automatically. The anchor text may no longer exist in the post content.',
					'ai'
				),
				{
					id: NOTICE_ID,
					isDismissible: true,
				}
			);
		}
	};

	const dismissSuggestion = ( suggestion: LinkSuggestion ) => {
		setSuggestions( ( prev ) =>
			prev.filter( ( s ) => s.anchor_text !== suggestion.anchor_text )
		);
	};

	return {
		isLoading,
		suggestions,
		isContentTooShort,
		minContentLength,
		fetchSuggestions,
		acceptSuggestion,
		dismissSuggestion,
	};
}
