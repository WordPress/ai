/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { ensureProvider } from '../../../utils/provider-status';
import {
	flattenBlocks,
	getPostContentBlockContext,
} from '../../../utils/blocks';
import { hasMinimumContent } from '../../../utils/character-count';
import { getErrorMessage } from '../../../utils/errors';
import {
	getSegmentUpdate,
	getSettings,
	getTranslatableSegments,
	isSegmentStale,
	setTranslationLoadingClass,
	translateContent,
	type TranslatableSegment,
} from '../utils';
import { TRANSLATION_BATCH_SIZE, TRANSLATION_NOTICE_ID } from '../constants';

type UseContentTranslationReturn = {
	isContentTooShort: boolean;
	isTitleTooShort: boolean;
	isLoading: boolean;
	progress: number;
	total: number;
	minContentLength: number;
	translate: (
		languageCode: string,
		options?: TranslateOptions
	) => Promise< void >;
};

type BlockTranslationTarget =
	| { kind: 'all' }
	| { kind: 'none' }
	| { kind: 'specific'; segmentKeys: readonly string[] };

type TranslateOptions = {
	translateTitle?: boolean;
	blockTarget?: BlockTranslationTarget;
};

type TranslateTitleResult = {
	notice?: string;
	shouldRetry: boolean;
};

type TranslateBlocksContentResult = {
	notices: string[];
	failedSegmentKeys: string[];
};

const ERRORS_NOTICE_ID = `${ TRANSLATION_NOTICE_ID }_errors`;
const WARNING_NOTICE_ID = `${ TRANSLATION_NOTICE_ID }_warnings`;

/**
 * Handles content translation, including loading state, progress, partial failures, and user-initiated retries.
 *
 * @return An object with the translation state and functions.
 */
export function useContentTranslation(): UseContentTranslationReturn {
	const [ isTranslating, setIsTranslating ] = useState( false );
	const [ progress, setProgress ] = useState( 0 );
	const [ total, setTotal ] = useState( 0 );

	const noticeDispatch = useDispatch( noticesStore );
	const blockEditorDispatch = useDispatch( blockEditorStore );
	const editorDispatch = useDispatch( editorStore );

	const { minContentLength } = getSettings();

	const { postId, content, currentTitle } = useSelect( ( sel ) => {
		return {
			postId: sel( editorStore ).getCurrentPostId() as number,
			content: sel( editorStore ).getEditedPostContent(),
			currentTitle: sel( editorStore ).getEditedPostAttribute( 'title' ),
		};
	}, [] );

	const isContentTooShort = ! hasMinimumContent(
		content || '',
		minContentLength
	);

	const isTitleTooShort = ! hasMinimumContent(
		currentTitle || '',
		minContentLength
	);

	/**
	 * Translates the requested title and block content of a post.
	 *
	 * @param languageCode           The code of the language to translate the post to.
	 * @param options                The options for the translation.
	 * @param options.translateTitle Whether to translate the post title. Defaults to false.
	 * @param options.blockTarget    The block translation scope. Defaults to all eligible blocks;
	 *                               use `none` to skip blocks or `specific` to target client IDs.
	 * @return A promise that resolves when the translation is complete.
	 */
	const translate = async (
		languageCode: string,
		options?: TranslateOptions
	) => {
		const { translateTitle = false, blockTarget = { kind: 'all' } } =
			options || {};

		// Remove any existing notices.
		noticeDispatch.removeNotice( ERRORS_NOTICE_ID );
		noticeDispatch.removeNotice( WARNING_NOTICE_ID );

		if ( ! ensureProvider( ERRORS_NOTICE_ID ) ) {
			return;
		}

		if ( isContentTooShort ) {
			return;
		}

		setIsTranslating( true );

		try {
			let titleResult: TranslateTitleResult = {
				shouldRetry: false,
			};

			let blocksResult: TranslateBlocksContentResult = {
				notices: [],
				failedSegmentKeys: [],
			};

			const errors: string[] = [];

			if ( translateTitle ) {
				setTranslationLoadingClass( 'TITLE', true );

				try {
					titleResult = await translatePostTitle( languageCode );
				} catch ( error ) {
					errors.push( getErrorMessage( error ) );
				} finally {
					setTranslationLoadingClass( 'TITLE', false );
				}
			}

			if ( blockTarget.kind !== 'none' ) {
				setTranslationLoadingClass( 'BLOCKS', true );

				try {
					blocksResult = await translateBlocksContent(
						languageCode,
						blockTarget
					);
				} catch ( error ) {
					errors.push( getErrorMessage( error ) );
				} finally {
					setTranslationLoadingClass( 'BLOCKS', false );
				}
			}

			if ( errors.length > 0 ) {
				noticeDispatch.createErrorNotice( errors.join( ' ' ), {
					id: ERRORS_NOTICE_ID,
				} );
			}

			const warningNotices = [
				titleResult.notice,
				...blocksResult.notices,
			].filter( ( notice ): notice is string => notice !== undefined );

			// Total retryable failures include both block content failures and title failures.
			const retryableFailuresCount =
				blocksResult.failedSegmentKeys.length +
				( titleResult.shouldRetry ? 1 : 0 );

			const retryBlockTarget: BlockTranslationTarget =
				blocksResult.failedSegmentKeys.length === 0
					? { kind: 'none' }
					: {
							kind: 'specific',
							segmentKeys: blocksResult.failedSegmentKeys,
						};

			if ( warningNotices.length > 0 ) {
				noticeDispatch.createWarningNotice(
					warningNotices.join( ' ' ),
					{
						id: WARNING_NOTICE_ID,
						...( retryableFailuresCount > 0
							? {
									actions: [
										{
											label:
												1 === retryableFailuresCount
													? __(
															'Retry failed translation',
															'ai'
														)
													: __(
															'Retry failed translations',
															'ai'
														),
											onClick: () => {
												translate( languageCode, {
													translateTitle:
														titleResult.shouldRetry,
													blockTarget:
														retryBlockTarget,
												} );
											},
										},
									],
								}
							: undefined ),
					}
				);
			}
		} catch ( error ) {
			noticeDispatch.createErrorNotice( getErrorMessage( error ), {
				id: ERRORS_NOTICE_ID,
			} );
		} finally {
			setIsTranslating( false );
			setProgress( 0 );
			setTotal( 0 );
		}
	};

	/**
	 * Translates and updates the title of a post.
	 *
	 * @param languageCode The code of the language to translate the post to.
	 * @return A promise that resolves with the translation result and rejects if
	 *         the title is empty or is too short.
	 */
	const translatePostTitle = async (
		languageCode: string
	): Promise< TranslateTitleResult > => {
		const title = select( editorStore ).getEditedPostAttribute( 'title' );

		if ( typeof title !== 'string' || title.trim().length === 0 ) {
			throw new Error(
				__( 'Cannot translate an empty post title.', 'ai' )
			);
		}

		// The ability enforces the same minimum, so check it here to warn with a
		// clear reason instead of surfacing a generic request failure.
		if ( ! hasMinimumContent( title, minContentLength ) ) {
			throw new Error(
				sprintf(
					/* translators: %d: minimum number of characters required for translation. */
					__(
						'The post title is too short to translate. A minimum of %d characters is required.',
						'ai'
					),
					minContentLength
				)
			);
		}

		try {
			const translatedTitle = await translateContent(
				title,
				languageCode,
				postId
			);

			if (
				! translatedTitle ||
				typeof translatedTitle !== 'string' ||
				! translatedTitle.trim().length
			) {
				return {
					notice: __( 'Failed to translate the post title.', 'ai' ),
					shouldRetry: true,
				};
			}

			editorDispatch.editPost( {
				title: translatedTitle,
			} );

			return { shouldRetry: false };
		} catch ( error ) {
			return {
				notice: getErrorMessage( error ),
				shouldRetry: true,
			};
		}
	};

	/**
	 * Translates and updates the content of the blocks in the post.
	 *
	 * Each rich text value in a block (e.g. a pullquote's quote and citation,
	 * or each table cell) is translated as its own segment.
	 *
	 * @param languageCode The code of the language to translate the post to.
	 * @param target       The block translation scope: all eligible blocks, no blocks,
	 *                     or only specific segments.
	 * @return A promise that resolves with notices and failed segment keys. A `none`
	 *         target resolves without translating; other targets reject when no blocks are eligible.
	 */
	const translateBlocksContent = async (
		languageCode: string,
		target: BlockTranslationTarget
	): Promise< TranslateBlocksContentResult > => {
		const notices: string[] = [];
		const failedSegments: TranslatableSegment[] = [];

		// A `none` target explicitly requests that block translation be skipped.
		if ( target.kind === 'none' ) {
			return {
				notices,
				failedSegmentKeys: [],
			};
		}

		setProgress( 0 );
		setTotal( 0 );

		// In `Show Template` mode, only consider the blocks belonging to the post content.
		// These live inside the `core/post-content` block rather than the root canvas.
		const { allBlocks, isMissingPostContent } =
			getPostContentBlockContext();

		if ( isMissingPostContent ) {
			throw new Error(
				__(
					'The content could not be translated because the template has no Content block.',
					'ai'
				)
			);
		}

		const segments = flattenBlocks( allBlocks ).flatMap( ( block ) =>
			getTranslatableSegments( block )
		);

		// A `specific` target restricts translation to matching segments;
		// an `all` target considers every eligible segment.
		const targetedSegments =
			target.kind === 'specific'
				? segments.filter( ( segment ) =>
						target.segmentKeys.includes( segment.key )
					)
				: segments;

		// The ability rejects content below the minimum length, so filter those
		// segments out up front rather than spending a request to be told no. The
		// post-level gate measures the whole post, which can pass while short
		// individual segments (a "FAQ" heading, say) would not.
		const translatableSegments = targetedSegments.filter( ( segment ) =>
			hasMinimumContent( segment.content, minContentLength )
		);

		// Notices count blocks rather than segments, as blocks are what users see.
		const countBlocks = ( list: TranslatableSegment[] ) =>
			new Set( list.map( ( segment ) => segment.clientId ) ).size;

		const skippedBlocksCount = countBlocks(
			targetedSegments.filter(
				( segment ) => ! translatableSegments.includes( segment )
			)
		);

		if ( translatableSegments.length === 0 ) {
			throw new Error(
				skippedBlocksCount > 0
					? sprintf(
							/* translators: %d: minimum number of characters required for translation. */
							__(
								'No blocks were long enough to translate. Each block needs at least %d characters.',
								'ai'
							),
							minContentLength
						)
					: __( 'No translatable content found in the post.', 'ai' )
			);
		}

		setTotal( translatableSegments.length );

		// Count the segments that were translated and applied.
		let translatedSegmentsCount = 0;

		// Track segments whose block was removed, replaced, or edited mid-run.
		const staleSegments: TranslatableSegment[] = [];

		// Process segments in batches.
		for (
			let batchStart = 0;
			batchStart < translatableSegments.length;
			batchStart += TRANSLATION_BATCH_SIZE
		) {
			const batch = translatableSegments
				.slice( batchStart, batchStart + TRANSLATION_BATCH_SIZE )
				.filter( ( segment ) => {
					if ( ! isSegmentStale( segment ) ) {
						return true;
					}

					// Count the segment as stale and decrement the total to translate.
					staleSegments.push( segment );
					setTotal( ( currentTotal ) => currentTotal - 1 );
					return false;
				} );

			if ( batch.length === 0 ) {
				continue;
			}

			// Use allSettled so failed translations do not prevent successful
			// translations from being applied, avoiding wasted tokens from discarding
			// the whole batch.
			const results = await Promise.allSettled(
				batch.map( ( segment ) =>
					translateContent( segment.content, languageCode, postId )
				)
			);

			results.forEach( ( result, index ) => {
				// Promise.allSettled() preserves input order, but TypeScript cannot infer
				// that each result has a corresponding segment.
				const segment = batch[ index ];
				if ( ! segment ) {
					return;
				}

				// The block may have been removed or edited while its request was in flight.
				// Count the segment as stale and decrement the total to translate.
				if ( isSegmentStale( segment ) ) {
					staleSegments.push( segment );
					setTotal( ( currentTotal ) => currentTotal - 1 );
					return;
				}

				if ( result.status === 'rejected' ) {
					failedSegments.push( segment );
					return;
				}

				// Treat missing, non-string, or blank translations as failures and skip
				// updating the block.
				if (
					! result.value ||
					typeof result.value !== 'string' ||
					! result.value.trim().length
				) {
					failedSegments.push( segment );
					return;
				}

				blockEditorDispatch.updateBlockAttributes(
					segment.clientId,
					getSegmentUpdate( segment, result.value )
				);

				translatedSegmentsCount++;
			} );

			// Report segments actually translated, not attempted, so the
			// progress label never claims work that failed.
			setProgress( translatedSegmentsCount );
		}

		const failedBlocksCount = countBlocks( failedSegments );
		const staleBlocksCount = countBlocks( staleSegments );

		if ( failedBlocksCount > 0 ) {
			notices.push(
				sprintf(
					/* translators: %d: number of blocks that failed to be translated. */
					_n(
						'Failed to translate %d block.',
						'Failed to translate %d blocks.',
						failedBlocksCount,
						'ai'
					),
					failedBlocksCount
				)
			);
		}

		if ( skippedBlocksCount > 0 ) {
			notices.push(
				sprintf(
					/* translators: %1$d: number of blocks skipped, %2$d: minimum number of characters required for translation. */
					_n(
						'Skipped %1$d block shorter than the %2$d character minimum.',
						'Skipped %1$d blocks shorter than the %2$d character minimum.',
						skippedBlocksCount,
						'ai'
					),
					skippedBlocksCount,
					minContentLength
				)
			);
		}

		if ( staleBlocksCount > 0 ) {
			notices.push(
				sprintf(
					/* translators: %d: number of blocks removed, replaced, edited, or reloaded in the editor while translating. */
					_n(
						'%d block was not translated because the editor changed while translating.',
						'%d blocks were not translated because the editor changed while translating.',
						staleBlocksCount,
						'ai'
					),
					staleBlocksCount
				)
			);
		}

		return {
			notices,
			failedSegmentKeys: failedSegments.map( ( segment ) => segment.key ),
		};
	};

	return {
		isLoading: isTranslating,
		isContentTooShort,
		isTitleTooShort,
		progress,
		total,
		minContentLength,
		translate,
	};
}
