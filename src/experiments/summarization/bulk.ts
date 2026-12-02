/**
 * Bulk summary generation for the posts list table (edit.php).
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { runAbility } from '../../utils/run-ability';
import { isProviderAvailable } from '../../utils/provider-status';
import { hasMinimumContent } from '../../utils/character-count';
import {
	createSummaryBlock,
	createSummaryInnerBlocks,
	findSummaryBlock,
	registerSummaryBlockAttribute,
} from './utils';
import { registerCoreBlocks } from '@wordpress/block-library';
import { type BlockInstance, parse, serialize } from '@wordpress/blocks';

type BulkData = {
	postIds: number[];
	restRoute: string;
	minContentLength: number;
	truncatedCount?: number | string;
};

type PostResponse = {
	content: {
		raw: string;
	};
};

declare global {
	interface Window {
		aiSummarizationBulkData?: BulkData;
	}
}

/**
 * Creates and injects a dismissible admin notice into the page.
 *
 * @param message The initial message to display in the notice.
 * @param type    The admin notice type.
 * @return The paragraph element used to update the notice message.
 */
function createNotice(
	message: string,
	type: 'info' | 'warning' | 'error' = 'info'
): HTMLParagraphElement {
	const notice = document.createElement( 'div' );
	notice.className = `notice notice-${ type } is-dismissible`;

	const paragraph = document.createElement( 'p' );
	paragraph.textContent = message;
	notice.appendChild( paragraph );

	const dismissButton = document.createElement( 'button' );
	dismissButton.type = 'button';
	dismissButton.className = 'notice-dismiss';
	dismissButton.innerHTML = `<span class="screen-reader-text">${ __(
		'Dismiss this notice.',
		'ai'
	) }</span>`;
	dismissButton.addEventListener( 'click', () => notice.remove() );
	notice.appendChild( dismissButton );

	const container =
		document.querySelector< HTMLDivElement >( '#wpbody-content' );
	if ( container ) {
		container.prepend( notice );
	}

	return paragraph;
}

/**
 * Processes bulk summary generation for all selected posts.
 */
async function processBulkSummary(): Promise< void > {
	const data = window.aiSummarizationBulkData;

	if ( ! data || ! data.postIds || data.postIds.length === 0 ) {
		return;
	}

	if ( ! isProviderAvailable() ) {
		createNotice(
			__(
				'This feature requires a valid AI Connector to function properly. Please set up a provider to use this feature in Settings → Connectors.',
				'ai'
			),
			'error'
		);
		return;
	}

	// Must run before registerCoreBlocks() so core/group picks up the
	// aiGeneratedSummary attribute when it registers.
	registerSummaryBlockAttribute();
	registerCoreBlocks();

	const { postIds, restRoute, minContentLength } = data;
	const total = postIds.length;

	// wp_localize_script() stringifies scalar values, so coerce before comparing.
	const truncatedCount = Number( data.truncatedCount ?? 0 );

	if ( truncatedCount > 0 ) {
		createNotice(
			sprintf(
				// translators: %d: number of posts not processed because the batch limit was reached.
				_n(
					'%d post was not processed because the bulk limit was reached. Select fewer posts and run the action again.',
					'%d posts were not processed because the bulk limit was reached. Select fewer posts and run the action again.',
					truncatedCount,
					'ai'
				),
				truncatedCount
			),
			'warning'
		);
	}

	let processed = 0;
	const failedIds: number[] = [];
	const skippedIds: number[] = [];

	const statusParagraph = createNotice(
		sprintf(
			// translators: 1: number processed so far, 2: total number of posts
			__( 'Generating summaries: %1$d / %2$d\u2026', 'ai' ),
			0,
			total
		)
	);

	for ( const id of postIds ) {
		try {
			// Fetch the current raw post content so we can update the summary block within it.
			const post = await apiFetch< PostResponse >( {
				path: `${ restRoute }/${ id }?context=edit`,
				method: 'GET',
			} );

			const existingContent = post?.content?.raw ?? '';

			// Match individual generation, which disables the summarize button
			// until the post content meets the minimum length requirement.
			if ( ! hasMinimumContent( existingContent, minContentLength ) ) {
				skippedIds.push( id );
				continue;
			}

			// The summarization ability fetches the post content from the DB
			// using the post ID, so we only need to pass the context.
			const summary = await runAbility< string >( 'ai/summarization', {
				context: String( id ),
			} );

			if ( ! summary || typeof summary !== 'string' ) {
				throw new Error( __( 'Invalid response from API.', 'ai' ) );
			}

			const blocks = parse( existingContent );
			const existingSummaryBlock = findSummaryBlock( blocks );

			if ( existingSummaryBlock ) {
				// Replace inner blocks of the existing group to preserve its attributes.
				// @todo Drop the type cast once `@wordpress/blocks` ships its own types (`@types/wordpress__blocks` marks `innerBlocks` as readonly).
				(
					existingSummaryBlock as { innerBlocks: BlockInstance[] }
				 ).innerBlocks = createSummaryInnerBlocks( summary );
			} else {
				// Prepend a new summary group block at the top.
				const summaryBlock = createSummaryBlock( summary );
				blocks.unshift( summaryBlock );
			}

			const newContent = serialize( blocks );

			// Persist: save to both post content and post meta in a single request.
			await apiFetch( {
				path: `${ restRoute }/${ id }`,
				method: 'POST',
				data: {
					content: newContent,
					meta: { wpai_generated_summary: summary },
				},
			} );
		} catch {
			failedIds.push( id );
		} finally {
			processed++;

			statusParagraph.textContent = sprintf(
				// translators: 1: number processed so far, 2: total number of posts
				__( 'Generating summaries: %1$d / %2$d\u2026', 'ai' ),
				processed,
				total
			);
		}
	}

	const successCount = processed - failedIds.length - skippedIds.length;

	if ( failedIds.length === 0 && skippedIds.length === 0 ) {
		statusParagraph.textContent = sprintf(
			// translators: %d: number of posts
			_n(
				'Summary generated for %d post.',
				'Summary generated for %d posts.',
				successCount,
				'ai'
			),
			successCount
		);
		return;
	}

	let message: string = sprintf(
		// translators: 1: number successfully processed, 2: total number of posts
		__( 'Summary generated for %1$d of %2$d posts.', 'ai' ),
		successCount,
		total
	);

	if ( skippedIds.length > 0 ) {
		message +=
			' ' +
			sprintf(
				// translators: %d: number of posts skipped
				_n(
					'%d post was skipped because its content is too short to summarize.',
					'%d posts were skipped because their content is too short to summarize.',
					skippedIds.length,
					'ai'
				),
				skippedIds.length
			);
	}

	if ( failedIds.length > 0 ) {
		message +=
			' ' +
			sprintf(
				// translators: %s: comma-separated list of failed post IDs
				__( 'Failed post IDs: %s.', 'ai' ),
				failedIds.join( ', ' )
			);
	}

	statusParagraph.textContent = message;
}

document.addEventListener( 'DOMContentLoaded', () => {
	void processBulkSummary().then( () => {
		// Clean up the bulk query args from the URL so a page refresh
		// does not re-trigger processing.
		const url = new URL( window.location.href );
		url.searchParams.delete( 'wpai_bulk_summary' );
		url.searchParams.delete( 'wpai_post_ids' );
		url.searchParams.delete( '_wpai_bulk_nonce' );
		window.history.replaceState( {}, '', url.toString() );
	} );
} );
