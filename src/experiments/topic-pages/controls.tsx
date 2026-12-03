/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { requestTopic, type Section } from './store';
import type { useTopic } from './use-topic';

export default function TopicControls( {
	section,
	topic,
}: {
	section: Section;
	topic: ReturnType< typeof useTopic >;
} ) {
	const { category, entry } = topic;
	const [ notice, setNotice ] = useState( '' );
	const mounted = useRef( true );
	const focusAfterRequest = useRef( false );
	const statusElement = useRef< HTMLParagraphElement | null >( null );
	const generateButton = useRef< HTMLButtonElement | null >( null );
	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );
	useEffect( () => {
		if ( ! entry?.busy && focusAfterRequest.current ) {
			focusAfterRequest.current = false;
			if ( generateButton.current && ! generateButton.current.disabled ) {
				generateButton.current.focus();
			} else {
				statusElement.current?.focus();
			}
		}
	}, [ entry?.busy, notice ] );
	if ( ! category || ! entry?.data ) {
		return null;
	}
	const { data, busy, conflict } = entry;
	const error =
		entry.error &&
		( ! entry.error.section || entry.error.section === section )
			? entry.error.message
			: '';
	const item = data.sections[ section ];
	const label =
		section === 'summary'
			? __( 'Summary', 'ai' )
			: __( 'Narrative overview', 'ai' );
	const generate =
		item.draft || item.approved
			? __( 'Regenerate', 'ai' )
			: __( 'Generate', 'ai' );
	async function act( action: 'generate' | 'save' | 'discard' ) {
		setNotice( '' );
		const saved = await requestTopic( category!.id, action, section );
		if ( ! saved || ! mounted.current ) {
			return;
		}
		const text = {
			generate: __(
				'Preview ready. Publish this section when you have reviewed it.',
				'ai'
			),
			save: __( 'Section published.', 'ai' ),
			discard: __( 'Preview discarded.', 'ai' ),
		}[ action ];
		focusAfterRequest.current = true;
		setNotice( text );
		speak( text );
	}
	async function loadLatest() {
		setNotice( '' );
		const loaded = await requestTopic( category!.id );
		if ( loaded && mounted.current ) {
			focusAfterRequest.current = true;
			const text = __( 'Latest version loaded.', 'ai' );
			setNotice( text );
			speak( text );
		}
	}
	let status: string = __( 'Not generated yet', 'ai' );
	if ( item.approved ) {
		status = __( 'Published', 'ai' );
	}
	if ( item.draft ) {
		status = item.can_publish
			? __( 'Private preview awaiting review.', 'ai' )
			: __( 'Preview needs regeneration.', 'ai' );
	}
	return (
		<div className="ai-topic-review">
			<p>{ category.name }</p>
			<p ref={ statusElement } tabIndex={ -1 }>
				{ status }
			</p>
			<p>
				{ __(
					'Generate creates a private preview in the canvas. Publish section updates the public topic text. Save in the editor toolbar saves the template layout.',
					'ai'
				) }
			</p>
			{ notice && (
				<Notice status="success" onRemove={ () => setNotice( '' ) }>
					{ notice }
				</Notice>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ item.publish_error && (
				<Notice status="warning" isDismissible={ false }>
					{ item.publish_error }
				</Notice>
			) }
			{ data.generationError && ! item.publish_error && (
				<Notice status="warning" isDismissible={ false }>
					{ data.generationError }
				</Notice>
			) }
			{ data.hidden.includes( section ) && (
				<p>
					{ __(
						'Published text is hidden because its sources no longer qualify.',
						'ai'
					) }
				</p>
			) }
			{ data.stale.includes( section ) && (
				<p>
					{ __(
						'Source articles have changed. Regenerate to review an update.',
						'ai'
					) }
				</p>
			) }
			{ conflict && (
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ !! busy }
					onClick={ () => void loadLatest() }
				>
					{ __( 'Load latest version', 'ai' ) }
				</Button>
			) }
			<div className="ai-topic-review__actions">
				<Button
					__next40pxDefaultSize
					ref={ generateButton }
					variant="secondary"
					disabled={
						!! busy || !! data.generationError || !! conflict
					}
					onClick={ () => void act( 'generate' ) }
					aria-label={ sprintf(
						/* translators: 1: action, 2: section name. */ __(
							'%1$s %2$s',
							'ai'
						),
						generate,
						label
					) }
				>
					{ busy ? __( 'Working…', 'ai' ) : generate }
				</Button>
				{ item.draft && (
					<>
						<Button
							__next40pxDefaultSize
							variant="primary"
							disabled={
								!! busy || !! conflict || ! item.can_publish
							}
							onClick={ () => void act( 'save' ) }
						>
							{ __( 'Publish section', 'ai' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							disabled={ !! busy || !! conflict }
							onClick={ () => void act( 'discard' ) }
						>
							{ __( 'Discard preview', 'ai' ) }
						</Button>
					</>
				) }
			</div>
			<a href={ category.link } target="_blank" rel="noreferrer">
				{ __( 'View topic page', 'ai' ) }
			</a>
		</div>
	);
}
