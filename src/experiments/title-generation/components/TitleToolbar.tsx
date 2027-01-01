/**
 * Title toolbar component for generating post titles.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Flex,
	FlexItem,
	Modal,
	Notice,
	TextareaControl,
	ToolbarGroup,
	ToolbarButton,
} from '@wordpress/components';
import { dispatch, useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore, PostTypeSupportCheck } from '@wordpress/editor';
import { useEffect, useRef, useState } from '@wordpress/element';
import { update } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import { ensureProvider } from '../../../utils/provider-status';
import { hasMinimumContent } from '../../../utils/character-count';
import { generateTitle, getSettings, NOTICE_ID } from '../utils';

/**
 * TitleToolbar component.
 *
 * Provides Generate/Regenerate button and a modal for reviewing and
 * inserting the AI-generated title suggestion.
 *
 * @return {React.JSX.Element} The toolbar component.
 */
interface TitleToolbarProps {
	isStandalone?: boolean;
}

export default function TitleToolbar( {
	isStandalone = false,
}: TitleToolbarProps ): React.JSX.Element | null {
	const { postId, title, content } = useSelect( ( select ) => {
		const editor = select( editorStore );

		return {
			postId: editor.getCurrentPostId(),
			title: editor.getEditedPostAttribute( 'title' ) as string,
			content: editor.getEditedPostContent() as string,
		};
	}, [] );

	const { editPost } = useDispatch( editorStore );

	const [ isGenerating, setIsGenerating ] = useState< boolean >( false );
	const [ isRegenerating, setIsRegenerating ] = useState< boolean >( false );
	const [ isOpen, setOpen ] = useState< boolean >( false );
	const [ generatedTitle, setGeneratedTitle ] = useState< string >( '' );
	const [ regenerationError, setRegenerationError ] =
		useState< string >( '' );
	const [ errorAnnouncement, setErrorAnnouncement ] =
		useState< string >( '' );

	const generateButtonRef = useRef< HTMLButtonElement | null >( null );
	const textAreaRef = useRef< HTMLTextAreaElement | null >( null );

	// Tracks the pending focus-restore timeout so it can be cancelled on unmount.
	const focusTimeoutRef = useRef< ReturnType< typeof setTimeout > | null >(
		null
	);

	useEffect( () => {
		return () => {
			if ( focusTimeoutRef.current ) {
				clearTimeout( focusTimeoutRef.current );
			}
		};
	}, [] );

	useEffect( () => {
		setErrorAnnouncement( '' );

		if ( ! isOpen || ! regenerationError ) {
			return;
		}

		// Populate the dialog's alert after its empty live region has mounted.
		// The editor's global announcement regions are hidden by the modal.
		const animationFrame = requestAnimationFrame( () => {
			setErrorAnnouncement( regenerationError );
		} );

		return () => cancelAnimationFrame( animationFrame );
	}, [ isOpen, regenerationError ] );

	const openModal = () => setOpen( true );

	/**
	 * Returns focus to the title input after the modal closes.
	 */
	const restoreFocus = () => {
		focusTimeoutRef.current = setTimeout( () => {
			focusTimeoutRef.current = null;

			const titleInput =
				generateButtonRef.current?.ownerDocument.querySelector(
					'.editor-post-title__input'
				) as HTMLElement | null;

			titleInput?.focus();
		}, 0 );
	};

	const closeModal = () => {
		setOpen( false );
		setGeneratedTitle( '' );
		setRegenerationError( '' );
		restoreFocus();
	};

	const hasTitle = title.trim().length > 0;

	const { minContentLength } = getSettings();
	const isContentTooShort = ! hasMinimumContent( content, minContentLength );

	let buttonLabel: string = __( 'Generate', 'ai' );

	if ( isGenerating || isRegenerating ) {
		buttonLabel = __( 'Generating…', 'ai' );
	} else if ( hasTitle || isOpen ) {
		buttonLabel = __( 'Regenerate', 'ai' );
	}

	// When the post content is too short, disable the button and surface the
	// minimum-length requirement as its accessible tooltip.
	const tooShortLabel = sprintf(
		/* translators: %d: minimum number of characters required. */
		__(
			'Title generation will be available when the post content has at least %d characters.',
			'ai'
		),
		minContentLength
	);

	const buttonTooltip = isContentTooShort ? tooShortLabel : buttonLabel;
	const isDisabled = isGenerating || isContentTooShort;

	/**
	 * Handles the toolbar Generate/Regenerate button click.
	 */
	const handleGenerate = async () => {
		if ( isGenerating ) {
			return;
		}

		if ( ! ensureProvider( NOTICE_ID ) ) {
			return;
		}

		setIsGenerating( true );
		setRegenerationError( '' );
		dispatch( noticesStore ).removeNotice( NOTICE_ID );

		try {
			const result = await generateTitle( postId as number, content );
			setGeneratedTitle( result );
			openModal();
		} catch ( error: any ) {
			const message =
				typeof error === 'string'
					? error
					: ( error?.message ??
						__( 'Failed to generate title.', 'ai' ) );
			dispatch( noticesStore ).createErrorNotice( message, {
				id: NOTICE_ID,
				isDismissible: true,
			} );
		} finally {
			setIsGenerating( false );
		}
	};

	/**
	 * Handles the Regenerate button inside the modal.
	 * Fetches a new suggestion without closing the modal.
	 */
	const handleRegenerate = async () => {
		setIsRegenerating( true );
		setRegenerationError( '' );
		dispatch( noticesStore ).removeNotice( NOTICE_ID );

		try {
			const result = await generateTitle( postId as number, content );
			setGeneratedTitle( result );

			focusTimeoutRef.current = setTimeout( () => {
				focusTimeoutRef.current = null;
				textAreaRef.current?.focus();
			}, 0 );
		} catch ( error: any ) {
			const message =
				typeof error === 'string'
					? error
					: ( error?.message ??
						__( 'Failed to generate title.', 'ai' ) );
			setRegenerationError( message );
		} finally {
			setIsRegenerating( false );
		}
	};

	/**
	 * Applies the generated title to the post and closes the modal.
	 */
	const handleInsert = () => {
		editPost( { title: generatedTitle } );
		closeModal();
	};

	// Don't render if disabled.
	if ( ! getSettings().enabled ) {
		return null;
	}

	return (
		<PostTypeSupportCheck supportKeys="title">
			{ isStandalone ? (
				<Button
					ref={ generateButtonRef }
					icon={ update }
					variant="secondary"
					label={ buttonTooltip }
					showTooltip
					onClick={ handleGenerate }
					disabled={ isDisabled }
					isBusy={ isGenerating }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ buttonLabel }
				</Button>
			) : (
				<ToolbarGroup>
					<ToolbarButton
						ref={ generateButtonRef }
						icon={ update }
						label={ buttonTooltip }
						showTooltip
						onClick={ handleGenerate }
						disabled={ isDisabled }
						isBusy={ isGenerating }
					>
						{ buttonLabel }
					</ToolbarButton>
				</ToolbarGroup>
			) }
			{ isOpen && (
				<Modal
					title={ __( 'Title suggestion', 'ai' ) }
					onRequestClose={ closeModal }
					isFullScreen={ false }
					focusOnMount="firstInputElement"
					size="medium"
					className="ai-title-generation-modal"
				>
					<p className="ai-title-generation-subtitle">
						{ __(
							'Review, edit and insert the suggested title or regenerate a new one.',
							'ai'
						) }
					</p>
					<div
						className="screen-reader-text"
						role="alert"
						aria-atomic="true"
					>
						{ errorAnnouncement }
					</div>
					{ regenerationError && (
						<Notice
							status="error"
							isDismissible={ false }
							spokenMessage=""
						>
							{ regenerationError }
						</Notice>
					) }
					<TextareaControl
						rows={ 2 }
						label={ __( 'Generated title', 'ai' ) }
						hideLabelFromVision
						value={ generatedTitle }
						onChange={ setGeneratedTitle }
						disabled={ isRegenerating }
						ref={ textAreaRef }
					/>
					<Flex
						justify="flex-end"
						gap="3"
						className="ai-title-generation-actions"
					>
						<FlexItem>
							<Button
								accessibleWhenDisabled
								variant="secondary"
								onClick={ handleRegenerate }
								disabled={ isRegenerating }
								isBusy={ isRegenerating }
								__next40pxDefaultSize
							>
								{ buttonLabel }
							</Button>
						</FlexItem>
						<FlexItem>
							<Button
								variant="primary"
								onClick={ handleInsert }
								disabled={ isRegenerating || ! generatedTitle }
								__next40pxDefaultSize
							>
								{ __( 'Insert', 'ai' ) }
							</Button>
						</FlexItem>
					</Flex>
				</Modal>
			) }
		</PostTypeSupportCheck>
	);
}
