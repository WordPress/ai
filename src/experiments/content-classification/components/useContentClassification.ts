/**
 * Shared hook for content classification logic.
 */

/**
 * WordPress dependencies
 */
import { dispatch, select, useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import { useState, useCallback, useEffect } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs } from '@wordpress/url';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { runAbility } from '../../../utils/run-ability';
import { ensureProvider } from '../../../utils/provider-status';
import { hasMinimumContent } from '../../../utils/character-count';
import type {
	ContentClassificationAbilityInput,
	ContentClassificationResponse,
	TagSuggestion,
	ContentClassificationData,
} from '../types';

const MINIMUM_CONTENT_COUNT_DEFAULT = 250;
const NOTICE_ID = 'ai_content_classification_error';
const DEFAULT_MAX_SUGGESTIONS = 5;
const MIN_SUGGESTIONS = 1;
const MAX_SUGGESTIONS = 10;

const suggestionsCache: Record< string, TagSuggestion[] > = {};

/**
 * Tracks the current suggestions generation cycle count for each taxonomy.
 *
 * Incremented on suggestion regeneration or dismissal.
 * Prevents race conditions from stale request failures trying to restore pills.
 */
const generationCounts: Record< string, number > = {};

const normalizeMaxSuggestions = ( value: unknown ): number => {
	const parsedValue = Number.parseInt(
		String( value ?? DEFAULT_MAX_SUGGESTIONS ),
		10
	);

	if ( Number.isNaN( parsedValue ) ) {
		return DEFAULT_MAX_SUGGESTIONS;
	}

	return Math.min(
		MAX_SUGGESTIONS,
		Math.max( MIN_SUGGESTIONS, parsedValue )
	);
};

const getSettings = (): ContentClassificationData => {
	const settings = ( window as any ).aiContentClassificationData ?? {};

	return {
		enabled: settings.enabled ?? false,
		strategy: settings.strategy ?? 'existing_only',
		maxSuggestions: normalizeMaxSuggestions( settings.maxSuggestions ),
		minContentLength:
			settings.minContentLength ?? MINIMUM_CONTENT_COUNT_DEFAULT,
		method: settings.method === 'embeddings' ? 'embeddings' : 'llm',
		embeddingsReady: Boolean( settings.embeddingsReady ?? true ),
		embeddingsNotice: settings.embeddingsNotice ?? '',
		settingsUrl: settings.settingsUrl ?? '',
	};
};

/**
 * Generates taxonomy suggestions for the given post.
 *
 * @param postId         The post ID.
 * @param content        The post content.
 * @param taxonomy       The taxonomy to suggest terms for.
 * @param strategy       The suggestion strategy.
 * @param maxSuggestions The maximum number of suggestions.
 * @param method         The suggestion method.
 * @return A promise that resolves to the generated suggestions.
 */
async function generateSuggestions(
	postId: number,
	content: string,
	taxonomy: string,
	strategy: string,
	maxSuggestions: number,
	method: ContentClassificationData[ 'method' ]
): Promise< TagSuggestion[] > {
	const params: ContentClassificationAbilityInput = {
		content,
		post_id: postId,
		taxonomy,
		strategy,
		max_suggestions: maxSuggestions,
		method,
	};

	const response = await runAbility< ContentClassificationResponse >(
		'ai/content-classification',
		params
	);

	if ( response?.suggestions && Array.isArray( response.suggestions ) ) {
		return response.suggestions;
	}

	return [];
}

/**
 * Gets the lowercase names of terms currently assigned to the post for a taxonomy.
 *
 * @param taxonomy The taxonomy slug.
 * @return A promise that resolves to an array of lowercase term names.
 */
async function getAssignedTermNames( taxonomy: string ): Promise< string[] > {
	const taxonomyObject = select( coreStore ).getTaxonomy( taxonomy );
	const restBase = taxonomyObject?.rest_base ?? taxonomy;
	const { getEditedPostAttribute } = select( editorStore );
	const termIds: number[] = getEditedPostAttribute( restBase ) ?? [];

	if ( ! termIds.length ) {
		return [];
	}

	try {
		const terms: any[] = await apiFetch( {
			path: addQueryArgs( `/wp/v2/${ restBase }`, {
				include: termIds.join( ',' ),
				per_page: termIds.length,
			} ),
		} );

		return terms.map( ( t: any ) =>
			decodeEntities( t.name ).toLowerCase()
		);
	} catch {
		return [];
	}
}

/**
 * Hook for content classification functionality.
 *
 * @param taxonomy The taxonomy to generate suggestions for.
 * @return Object with generation state, suggestions, and handlers.
 */
export function useContentClassification( taxonomy: string ): {
	isGenerating: boolean;
	suggestions: TagSuggestion[];
	hasEnoughContent: boolean;
	handleGenerate: () => Promise< void >;
	handleAccept: ( suggestion: TagSuggestion ) => void;
	handleDismiss: ( suggestion: TagSuggestion ) => void;
	handleDismissAll: () => void;
	minContentLength: number;
	isWaitingForEmbeddings: boolean;
	embeddingsNotice: string;
	settingsUrl: string;
} {
	const { postId, content } = useSelect( ( selectFn ) => {
		const editor = selectFn( editorStore );

		return {
			postId: editor.getCurrentPostId() as number,
			content: editor.getEditedPostContent(),
		};
	}, [] );
	const [ isGenerating, setIsGenerating ] = useState< boolean >( false );
	const [ suggestions, setSuggestions ] = useState< TagSuggestion[] >(
		() => suggestionsCache[ taxonomy ] ?? []
	);

	// Sync suggestions to the cache whenever they change.
	useEffect( () => {
		suggestionsCache[ taxonomy ] = suggestions;
	}, [ taxonomy, suggestions ] );

	const { removeNotice, createErrorNotice } = dispatch( noticesStore );

	const {
		minContentLength,
		method,
		embeddingsReady,
		embeddingsNotice,
		settingsUrl,
	} = getSettings();

	// In embedding mode, suggestions wait until the term embeddings are ready.
	const isWaitingForEmbeddings = method === 'embeddings' && ! embeddingsReady;

	// Check if content has enough characters.
	const hasEnoughContent = hasMinimumContent(
		content || '',
		minContentLength
	);

	const handleGenerate = useCallback( async () => {
		const settings = getSettings();
		const latestContent = select( editorStore ).getEditedPostContent();

		if (
			isGenerating ||
			! hasMinimumContent(
				latestContent || '',
				settings.minContentLength
			) ||
			( settings.method === 'embeddings' && ! settings.embeddingsReady )
		) {
			return;
		}

		if ( ! ensureProvider( NOTICE_ID ) ) {
			return;
		}

		generationCounts[ taxonomy ] =
			( generationCounts[ taxonomy ] || 0 ) + 1;

		setIsGenerating( true );
		setSuggestions( [] );

		// Remove any existing error notices.
		removeNotice( NOTICE_ID );

		try {
			// Generate suggestions.
			const result = await generateSuggestions(
				postId,
				latestContent,
				taxonomy,
				settings.strategy,
				settings.maxSuggestions,
				settings.method
			);

			// Filter out terms already assigned to the post.
			const assignedNames = await getAssignedTermNames( taxonomy );
			const filtered = result.filter(
				( s ) => ! assignedNames.includes( s.term.toLowerCase() )
			);

			// Update the suggestions state.
			setSuggestions( filtered );
		} catch ( error: any ) {
			// Create an error notice.
			createErrorNotice( error?.message || error, {
				id: NOTICE_ID,
				isDismissible: true,
			} );
		} finally {
			setIsGenerating( false );
		}
	}, [ postId, taxonomy, isGenerating, removeNotice, createErrorNotice ] );

	// Remove a suggestion from the list.
	const removeSuggestionFromList = ( suggestion: TagSuggestion ) => {
		setSuggestions( ( prev ) =>
			prev.filter( ( s ) => s.term !== suggestion.term )
		);
	};

	// Handle accepting a suggestion.
	const handleAccept = useCallback(
		( suggestion: TagSuggestion ) => {
			// Obtain original position of the suggestion before removal.
			let originalIndex = -1;
			setSuggestions( ( prev ) => {
				originalIndex = prev.findIndex(
					( s ) => s.term === suggestion.term
				);
				return prev.filter( ( s ) => s.term !== suggestion.term );
			} );

			const clickGenerationCount = generationCounts[ taxonomy ] || 0;

			addTermToPost( taxonomy, suggestion ).then( ( success ) => {
				if ( success ) {
					return;
				}

				// Ensure to not add suggestion back if a new generation/clear has been triggered.
				if (
					( generationCounts[ taxonomy ] || 0 ) ===
					clickGenerationCount
				) {
					setSuggestions( ( prev ) =>
						insertSuggestionAt( prev, suggestion, originalIndex )
					);
				}
			} );
		},
		[ taxonomy ]
	);

	// Handle dismissing a suggestion.
	const handleDismiss = useCallback( ( suggestion: TagSuggestion ) => {
		removeSuggestionFromList( suggestion );
	}, [] );

	// Handle dismissing all suggestions.
	const handleDismissAll = useCallback( () => {
		generationCounts[ taxonomy ] =
			( generationCounts[ taxonomy ] || 0 ) + 1;
		setSuggestions( [] );
	}, [ taxonomy ] );

	return {
		isGenerating,
		suggestions,
		hasEnoughContent,
		handleGenerate,
		handleAccept,
		handleDismiss,
		handleDismissAll,
		minContentLength,
		isWaitingForEmbeddings,
		embeddingsNotice,
		settingsUrl,
	};
}

/**
 * Inserts a suggestion back into a list at the specified index, preventing duplicates.
 *
 * @param list       The current list of suggestions.
 * @param suggestion The suggestion to insert.
 * @param index      The index to insert the suggestion at.
 * @return The updated list of suggestions.
 */
function insertSuggestionAt(
	list: TagSuggestion[],
	suggestion: TagSuggestion,
	index: number
): TagSuggestion[] {
	// Skip if already present.
	if ( list.some( ( s ) => s.term === suggestion.term ) ) {
		return list;
	}

	// If original index is invalid, push to the end.
	if ( index < 0 || index > list.length ) {
		return [ ...list, suggestion ];
	}

	// Otherwise, insert at the correct position.
	const newList = [ ...list ];
	newList.splice( index, 0, suggestion );
	return newList;
}

/**
 * Adds a term to the current post.
 *
 * @param taxonomy   The taxonomy slug.
 * @param suggestion The suggestion to add.
 * @return Promise resolving to true if successful, false otherwise.
 */
async function addTermToPost(
	taxonomy: string,
	suggestion: TagSuggestion
): Promise< boolean > {
	const taxonomyObject = select( coreStore ).getTaxonomy( taxonomy );
	const restBase = taxonomyObject?.rest_base ?? taxonomy;

	// Resolve parent term ID for hierarchical taxonomies only.
	let parentId: number | undefined;
	if ( suggestion.parent && taxonomyObject?.hierarchical ) {
		const resolvedParent = await findOrCreateTerm(
			taxonomy,
			restBase,
			suggestion.parent
		);
		if ( resolvedParent ) {
			parentId = resolvedParent;
		} else {
			return false;
		}
	}

	const { editPost } = dispatch( editorStore );
	const { getEditedPostAttribute } = select( editorStore );

	const termId = await findOrCreateTerm(
		taxonomy,
		restBase,
		suggestion.term,
		parentId
	);

	if ( termId ) {
		// Read after the await so concurrent accepts don't overwrite each other.
		const currentTerms: number[] = getEditedPostAttribute( restBase ) ?? [];
		if ( ! currentTerms.includes( termId ) ) {
			editPost( {
				[ restBase ]: [ ...currentTerms, termId ],
			} );
		}
		return true;
	}

	return false;
}

/**
 * Finds an existing term by name or creates a new one.
 *
 * @param taxonomy The taxonomy slug (e.g., 'category').
 * @param restBase The REST base for the taxonomy (e.g., 'categories').
 * @param termName The term name.
 * @param parentId Optional parent term ID to prefer for hierarchical taxonomies.
 * @return The term ID, or null if not found and could not be created.
 */
async function findOrCreateTerm(
	taxonomy: string,
	restBase: string,
	termName: string,
	parentId?: number
): Promise< number | null > {
	try {
		// Search for existing term via REST.
		const searchResults: any[] = await apiFetch( {
			path: addQueryArgs( `/wp/v2/${ restBase }`, {
				search: termName,
				per_page: 100,
			} ),
		} );

		// If we have a direct match, return its ID.
		// Prefer the suggested parent. If there is no match there, reuse a term
		// with the same name unless new terms are allowed.
		if ( Array.isArray( searchResults ) ) {
			const { strategy, method } = getSettings();
			const allowNew = strategy === 'allow_new' && method === 'llm';
			const matches = searchResults.filter(
				( t: any ) =>
					decodeEntities( t.name ).toLowerCase() ===
					termName.toLowerCase()
			);
			const match =
				matches.find(
					( t: any ) =>
						parentId === undefined || t.parent === parentId
				) ?? ( allowNew ? undefined : matches[ 0 ] );
			if ( match ) {
				return match.id;
			}
		}

		// Create new term
		const data: Record< string, unknown > = { name: termName };
		if ( parentId !== undefined ) {
			data[ 'parent' ] = parentId; // eslint-disable-line dot-notation
		}

		const newTerm = await dispatch( coreStore ).saveEntityRecord(
			'taxonomy',
			taxonomy,
			data,
			{ throwOnError: true }
		);

		return newTerm?.id ?? null;
	} catch ( error: any ) {
		// Reuse the existing term when the name is already taken.
		if ( error?.code === 'term_exists' && error?.data?.term_id ) {
			return error.data.term_id;
		}

		const { createErrorNotice } = dispatch( noticesStore );
		createErrorNotice(
			error?.message ||
				sprintf(
					/* translators: %s: term name. */
					__( 'Could not add term "%s". Please try again.', 'ai' ),
					termName
				),
			{
				id: `${ NOTICE_ID }_term_${ termName }`,
				isDismissible: true,
			}
		);
		return null;
	}
}
