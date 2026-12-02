/**
 * Components for type-ahead block.
 */

/**
 * External dependencies
 */
import type { ComponentType } from 'react';

/**
 * WordPress dependencies
 */
import { VisuallyHidden } from '@wordpress/components';
import { useCallback, useEffect } from '@wordpress/element';
import { isKeyboardEvent } from '@wordpress/keycodes';

/**
 * Internal dependencies
 */
import type { TypeAheadSettings } from '../types';
import { splitSuggestion } from '../utils/text';
import { useBlockDom } from '../hooks/useBlockDom';
import { useCaretData } from '../hooks/useCaretData';
import { useTypeAheadContext } from '../hooks/useTypeAheadContext';
import { useTypeAheadSuggestion } from '../hooks/useTypeAheadSuggestion';
import TypeAheadLoadingIndicator from './TypeAheadLoadingIndicator';
import TypeAheadOverlay from './TypeAheadOverlay';

type TypeAheadBlockProps = {
	BlockEdit: ComponentType< any >;
	blockProps: any;
	settings: TypeAheadSettings;
};

/**
 * Whether an event belongs to the rich text of a block.
 *
 * @param event    The event.
 * @param editable The rich text element of the block.
 * @return Whether the event is for the rich text.
 */
const isEventInEditable = ( event: Event, editable: HTMLElement ): boolean => {
	// Listened to on a document, so the target is a node. Not checked with
	// `instanceof Node`: the canvas iframe has its own `Node`.
	const target = event.target as Node;
	if ( editable.contains( target ) ) {
		return true;
	}

	// The event comes from an editing host around the block (the 7.2 canvas),
	// not from elsewhere in the document such as the sidebar.
	const anchorNode = editable.ownerDocument.getSelection()?.anchorNode;

	return (
		target.contains( editable ) &&
		!! anchorNode &&
		editable.contains( anchorNode )
	);
};

/**
 * Block wrapper that adds type-ahead behavior to supported blocks.
 *
 * @param {Object}                            props            Block wrapper props.
 * @param {TypeAheadBlockProps['BlockEdit']}  props.BlockEdit  Block edit component.
 * @param {TypeAheadBlockProps['blockProps']} props.blockProps Block wrapper props.
 * @param {TypeAheadSettings}                 props.settings   Type-ahead settings.
 * @return {React.JSX.Element} Wrapped block edit UI plus ghost text overlay.
 */
const TypeAheadBlock = ( {
	BlockEdit,
	blockProps,
	settings,
}: TypeAheadBlockProps ): React.JSX.Element => {
	const { clientId, attributes } = blockProps;
	const { block, editable } = useBlockDom( clientId );
	const { caret, rect } = useCaretData( editable );
	const { selectedClientId, siblingContext, postId, plainContent } =
		useTypeAheadContext( clientId, attributes?.content || '' );
	const followingText = caret ? plainContent.slice( caret.offset ) : '';
	const caretAtEnd = caret ? followingText.length === 0 : false;

	const shouldRequest =
		settings.enabled && selectedClientId === clientId && caretAtEnd;

	const {
		suggestion,
		setSuggestion,
		isLoading,
		cancelPendingRequest,
		triggerManualFetch,
	} = useTypeAheadSuggestion( {
		shouldRequest,
		caret,
		editable,
		plainContent,
		followingText,
		siblingContext,
		postId,
		clientId,
		settings,
	} );

	useEffect( () => {
		if ( ! editable ) {
			return;
		}

		const handleInput = () => {
			cancelPendingRequest();
			setSuggestion( null );
		};

		const doc = editable.ownerDocument;
		const onInput = ( event: Event ) => {
			if ( isEventInEditable( event, editable ) ) {
				handleInput();
			}
		};

		doc.addEventListener( 'input', onInput, true );
		return () => {
			doc.removeEventListener( 'input', onInput, true );
		};
	}, [ editable, cancelPendingRequest, setSuggestion ] );

	useEffect( () => {
		if ( ! block ) {
			return;
		}

		block.classList.add( 'ai-type-ahead-block' );
		return () => block.classList.remove( 'ai-type-ahead-block' );
	}, [ block ] );

	useEffect( () => {
		if ( ! editable ) {
			return;
		}

		const isEmptyBlock =
			editable.getAttribute( 'data-empty' ) === 'true' ||
			plainContent.trim().length === 0;
		const shouldHidePlaceholder =
			Boolean( suggestion?.text ) && isEmptyBlock;
		const shouldReserveSpace =
			Boolean( suggestion?.text ) && ! isEmptyBlock && caretAtEnd;

		editable.classList.toggle(
			'ai-type-ahead-hide-placeholder',
			shouldHidePlaceholder
		);

		editable.classList.toggle(
			'ai-type-ahead-reserve-space',
			shouldReserveSpace
		);

		if ( shouldReserveSpace && suggestion?.text ) {
			editable.setAttribute(
				'data-ai-type-ahead-suggestion',
				suggestion.text
			);
		} else {
			editable.removeAttribute( 'data-ai-type-ahead-suggestion' );
		}

		return () => {
			editable.classList.remove( 'ai-type-ahead-hide-placeholder' );
			editable.classList.remove( 'ai-type-ahead-reserve-space' );
			editable.removeAttribute( 'data-ai-type-ahead-suggestion' );
		};
	}, [ editable, suggestion?.text, plainContent, caretAtEnd ] );

	useEffect( () => {
		if ( ! editable ) {
			return;
		}

		const removeInlineGhost = () => {
			editable
				.querySelectorAll( '.ai-type-ahead-inline-ghost' )
				.forEach( ( node ) => node.remove() );
		};

		removeInlineGhost();

		if ( ! suggestion?.text || caretAtEnd || ! caret ) {
			return removeInlineGhost;
		}

		const doc = caret.ownerDocument;
		const selection = doc.getSelection();
		if ( ! selection || selection.rangeCount === 0 ) {
			return removeInlineGhost;
		}

		const range = selection.getRangeAt( 0 );
		if ( ! editable.contains( range.startContainer ) ) {
			return removeInlineGhost;
		}

		const ghost = doc.createElement( 'span' );
		ghost.className = 'ai-type-ahead-inline-ghost';
		ghost.setAttribute( 'contenteditable', 'false' );
		ghost.setAttribute( 'aria-hidden', 'true' );
		ghost.textContent = suggestion.text;

		range.insertNode( ghost );

		// Keep caret at original insertion point, before ghost content.
		const caretRange = doc.createRange();
		caretRange.setStartBefore( ghost );
		caretRange.collapse( true );
		selection.removeAllRanges();
		selection.addRange( caretRange );

		return removeInlineGhost;
	}, [ editable, suggestion?.text, caretAtEnd, caret ] );

	const insertText = useCallback(
		( text: string ) => {
			if ( ! caret || ! editable ) {
				return;
			}

			const doc = caret.ownerDocument;
			const selection = doc.getSelection();
			if ( ! selection || selection.rangeCount === 0 ) {
				return;
			}

			const range = selection.getRangeAt( 0 );
			if ( ! editable.contains( range.startContainer ) ) {
				return;
			}

			if ( ! range.collapsed ) {
				range.deleteContents();
			}

			const textNode = doc.createTextNode( text );
			range.insertNode( textNode );
			range.setStartAfter( textNode );
			range.collapse( true );
			selection.removeAllRanges();
			selection.addRange( range );

			const init: InputEventInit = {
				bubbles: true,
				cancelable: false,
				data: text,
				inputType: 'insertText',
			};

			try {
				const inputEvent = new InputEvent( 'input', init );
				editable.dispatchEvent( inputEvent );
			} catch {
				const fallbackEvent = doc.createEvent( 'HTMLEvents' );
				fallbackEvent.initEvent( 'input', true, false );
				editable.dispatchEvent( fallbackEvent );
			}
		},
		[ caret, editable ]
	);

	const acceptSuggestion = useCallback(
		( mode: 'word' | 'sentence' | 'all' ) => {
			if ( ! suggestion ) {
				return;
			}

			const { apply, remainder } = splitSuggestion(
				suggestion.text,
				mode
			);
			if ( ! apply ) {
				return;
			}

			insertText( apply );

			if ( remainder.trim() ) {
				setSuggestion( {
					text: remainder,
					confidence: suggestion.confidence,
				} );
				return;
			}

			setSuggestion( null );
		},
		[ insertText, setSuggestion, suggestion ]
	);

	useEffect( () => {
		if ( ! editable ) {
			return;
		}

		const handleKeyDown = ( event: KeyboardEvent ) => {
			if ( ! isEventInEditable( event, editable ) ) {
				return;
			}

			if ( suggestion && event.key === 'Tab' && ! event.shiftKey ) {
				event.preventDefault();
				acceptSuggestion( 'all' );
				return;
			}

			if (
				suggestion &&
				event.key === 'ArrowRight' &&
				( event.metaKey || event.ctrlKey )
			) {
				event.preventDefault();
				acceptSuggestion( event.shiftKey ? 'sentence' : 'word' );
				return;
			}

			if ( suggestion && event.key === 'Escape' ) {
				event.preventDefault();
				setSuggestion( null );
				return;
			}

			// Ctrl + Option + G on macOS, Shift + Alt + G elsewhere. Registered
			// in index.tsx so it shows in the Keyboard shortcuts modal.
			if ( isKeyboardEvent.access( event, 'g' ) ) {
				event.preventDefault();
				triggerManualFetch();
			}
		};

		const doc = editable.ownerDocument;
		doc.addEventListener( 'keydown', handleKeyDown, true );
		return () => doc.removeEventListener( 'keydown', handleKeyDown, true );
	}, [
		editable,
		suggestion,
		acceptSuggestion,
		setSuggestion,
		triggerManualFetch,
	] );

	return (
		<>
			<BlockEdit { ...blockProps } />
			<TypeAheadOverlay
				ownerDocument={ caret?.ownerDocument ?? document }
				rect={ rect }
				container={ editable ?? null }
				text={ caretAtEnd ? ( suggestion?.text ?? null ) : null }
			/>
			<TypeAheadLoadingIndicator
				ownerDocument={ caret?.ownerDocument ?? document }
				editable={ editable ?? null }
				rect={ rect }
				visible={ isLoading && ! suggestion?.text }
			/>
			<VisuallyHidden role="status" aria-live="polite">
				{ suggestion?.text ?? '' }
			</VisuallyHidden>
		</>
	);
};

export default TypeAheadBlock;
