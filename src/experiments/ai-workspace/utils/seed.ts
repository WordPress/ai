/**
 * The block editor and command palette handoffs' seed, as the workspace consumes it.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ContextPost, WorkspaceSeed } from '../types';

/**
 * Query argument carrying the command palette's prompt (`Admin_Page::PROMPT_QUERY_ARG`).
 */
export const PROMPT_QUERY_ARG = 'wpai-prompt';

/**
 * Builds the prompt the workspace opens with after a handoff.
 *
 * The post itself is added as a chip, so the prompt does not name it.
 *
 * @param seed The seeded post, or null when there was no handoff.
 * @return The prompt to prefill, or an empty string.
 */
export function getSeedPrompt( seed: WorkspaceSeed | null ): string {
	if ( seed?.status === 'prompt' ) {
		return seed.prompt;
	}

	if ( ! seed || seed.status !== 'ready' ) {
		return '';
	}

	return __( 'Help me improve this.', 'ai' );
}

/**
 * Returns the handed-off post as a context chip.
 *
 * @param seed The seeded post, or null when there was no handoff.
 * @return The chip, or null when the seed is not a readable post.
 */
export function seedContextPost(
	seed: WorkspaceSeed | null
): ContextPost | null {
	if ( ! seed || seed.status !== 'ready' ) {
		return null;
	}

	return {
		id: seed.postId,
		title: seed.title,
		type: seed.postType,
		status: '',
	};
}

/**
 * Builds the explanation shown when a handoff could not put its post in scope.
 *
 * @param seed The seeded post, or null when there was no handoff.
 * @return The explanation, or null when there is nothing to explain.
 */
export function getSeedNotice( seed: WorkspaceSeed | null ): string | null {
	if ( ! seed ) {
		return null;
	}

	switch ( seed.status ) {
		case 'denied':
			return __(
				'You do not have permission to read the post this workspace was opened for, so it was not put in scope.',
				'ai'
			);
		case 'not-found':
			return __(
				'The post this workspace was opened for no longer exists, so it was not put in scope.',
				'ai'
			);
		case 'unavailable':
			return __(
				"The assistant can't read this post, so it wasn't added.",
				'ai'
			);
		default:
			return null;
	}
}

/**
 * Removes the command palette's prompt from a workspace URL so a reload does not refill the composer.
 *
 * @param href The current URL.
 * @return The URL without the prompt.
 */
export function urlWithoutPrompt( href: string ): string {
	const url = new URL( href );

	url.searchParams.delete( PROMPT_QUERY_ARG );

	return url.toString();
}
