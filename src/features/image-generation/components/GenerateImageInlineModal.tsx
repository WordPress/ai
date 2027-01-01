/**
 * WordPress dependencies
 */
import { Button, Modal, Notice } from '@wordpress/components';
import { select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { image } from '@wordpress/icons';
import { useEffect, useRef, useState } from '@wordpress/element';
import { useFocusOnMount } from '@wordpress/compose';
import { focus } from '@wordpress/dom';

/**
 * Internal dependencies
 */
import { uploadImage } from '../functions/upload-image';
import { insertIntoBlock } from '../functions/insert-into-block';
import { openGalleryMediaLibraryWithImage } from '../functions/open-gallery-media-library';
import { useImageGeneration } from '../hooks/useImageGeneration';
import type { UploadedImage } from '../types';
import {
	GeneratingState,
	ImageHistoryNav,
	PromptForm,
	RefinePromptForm,
} from './shared';

const { aiImageGenerationData } = window as any;

interface Props {
	blockName: string;
	clientId: string;
	setAttributes: ( attrs: Record< string, unknown > ) => void;
	onClose: () => void;
}

/**
 * Modal component for inline AI image generation in the block editor.
 *
 * Supports a generate → preview → refine → insert flow. When refining,
 * the current preview image is sent as a reference to the generation
 * ability so that models supporting image editing can use it as context.
 *
 * @param {Props}                  props               The props for the component.
 * @param {string}                 props.blockName     The name of the block.
 * @param {string}                 props.clientId      The client ID of the block.
 * @param {Props['setAttributes']} props.setAttributes The function to set the attributes of the block.
 * @param {Props['onClose']}       props.onClose       The function to close the modal.
 */
export function GenerateImageInlineModal( {
	blockName,
	clientId,
	setAttributes,
	onClose,
}: Props ) {
	const {
		state,
		setState,
		prompt,
		setPrompt,
		refinePrompt,
		setRefinePrompt,
		progress,
		setProgress,
		error,
		setError,
		history,
		historyIndex,
		activeEntry,
		canGoBack,
		canGoForward,
		goBack,
		goForward,
		resetHistory,
		generate,
		previewSrc,
		showComparison,
		comparisonLeftLabel,
		comparisonRightLabel,
	} = useImageGeneration();

	const focusOnMountRef = useFocusOnMount( 'firstElement' );
	const containerRef = useRef( null );
	const [ errorAnnouncement, setErrorAnnouncement ] = useState( '' );

	useEffect( () => {
		setErrorAnnouncement( '' );
		if ( ! error ) {
			return;
		}

		// The modal hides the global live regions. Populate its own mounted alert
		// after rendering so repeated failures can be announced on each attempt.
		const animationFrame = requestAnimationFrame( () => {
			setErrorAnnouncement( error );
		} );

		return () => cancelAnimationFrame( animationFrame );
	}, [ error ] );

	useEffect( () => {
		// Entering the generating state can unmount the currently focused element;
		// keep focus inside the modal by moving it to the first available focusable element.
		if ( containerRef.current && state === 'generating' ) {
			const [ firstFocusable ] = focus.focusable.find(
				containerRef.current
			);
			firstFocusable?.focus();
		}
	}, [ state ] );

	async function handleUseImage(): Promise< void > {
		if ( ! activeEntry ) {
			return;
		}

		setError( null );
		setState( 'generating' );
		setProgress( __( 'Uploading image…', 'ai' ) );

		try {
			// Account for templates and template parts keeping their numeric ID in `wp_id`.
			const currentPost = select( editorStore ).getCurrentPost() as {
				id?: number | string;
				wp_id?: number;
			};
			const uploaded: UploadedImage = await uploadImage(
				activeEntry.generatedData,
				{
					onProgress: setProgress,
					altTextEnabled: aiImageGenerationData?.altTextEnabled,
					postId:
						typeof currentPost?.id === 'number'
							? currentPost.id
							: currentPost?.wp_id,
				}
			);

			if ( blockName === 'core/gallery' ) {
				const openedMediaLibrary = openGalleryMediaLibraryWithImage(
					clientId,
					uploaded
				);
				if ( ! openedMediaLibrary ) {
					insertIntoBlock(
						blockName,
						clientId,
						setAttributes,
						uploaded
					);
				}
			} else {
				insertIntoBlock( blockName, clientId, setAttributes, uploaded );
			}
			onClose();
		} catch ( err: any ) {
			setError( err?.message || __( 'Failed to upload image.', 'ai' ) );
			setState( 'preview' );
		}
	}

	return (
		<Modal
			title={ __( 'Generate Image', 'ai' ) }
			onRequestClose={ onClose }
			icon={ image }
			size="large"
			className="ai-generate-image-inline-modal"
			ref={ containerRef }
		>
			<div className="screen-reader-text" role="alert" aria-atomic="true">
				{ errorAnnouncement }
			</div>
			{ state === 'idle' && (
				<PromptForm
					prompt={ prompt }
					onPromptChange={ setPrompt }
					onGenerate={ () => generate( prompt.trim() ) }
					hasImageGenerationSupport={ Boolean(
						aiImageGenerationData?.hasImageGenerationSupport
					) }
				/>
			) }

			{ state === 'generating' && (
				<GeneratingState
					progress={ progress }
					previewSrc={ previewSrc }
					previewAlt={ activeEntry?.generatedData?.prompt ?? '' }
				/>
			) }

			{ state === 'preview' && previewSrc && (
				<div className="ai-generate-image-inline-modal__preview">
					<ImageHistoryNav
						previewSrc={ previewSrc }
						activeEntry={ activeEntry }
						canGoBack={ canGoBack }
						canGoForward={ canGoForward }
						onGoBack={ goBack }
						onGoForward={ goForward }
						historyLength={ history.length }
						historyIndex={ historyIndex }
						showComparison={ showComparison }
						comparisonLeftLabel={ comparisonLeftLabel }
						comparisonRightLabel={ comparisonRightLabel }
					/>
					<div
						className="ai-image-generation__actions"
						ref={ focusOnMountRef }
					>
						<Button
							variant="primary"
							onClick={ handleUseImage }
							__next40pxDefaultSize
						>
							{ __( 'Use Image', 'ai' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ () => {
								setRefinePrompt( '' );
								setState( 'refining' );
							} }
							__next40pxDefaultSize
						>
							{ __( 'Refine Image', 'ai' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ () =>
								generate(
									activeEntry?.generatedData.prompt ??
										prompt.trim(),
									activeEntry?.referenceSrc,
									activeEntry?.referenceHistoryIndex
								)
							}
							__next40pxDefaultSize
						>
							{ __( 'Generate Another Image', 'ai' ) }
						</Button>
						<Button
							variant="tertiary"
							onClick={ () => {
								resetHistory();
								setState( 'idle' );
								setError( null );
							} }
							__next40pxDefaultSize
						>
							{ __( 'Edit Prompt', 'ai' ) }
						</Button>
					</div>
				</div>
			) }

			{ state === 'refining' && previewSrc && (
				<RefinePromptForm
					previewSrc={ previewSrc }
					previewAlt={ activeEntry?.generatedData?.prompt ?? '' }
					refinePrompt={ refinePrompt }
					onRefinePromptChange={ setRefinePrompt }
					onRefine={ () =>
						generate(
							refinePrompt.trim(),
							previewSrc,
							historyIndex
						)
					}
					onCancel={ () => {
						setState( 'preview' );
						setError( null );
					} }
				/>
			) }
			{ error && (
				<Notice
					className="ai-generate-image-inline-modal__error"
					status="error"
					isDismissible={ false }
					spokenMessage=""
				>
					{ error }
				</Notice>
			) }
		</Modal>
	);
}
