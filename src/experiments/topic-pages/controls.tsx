/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getTopicError, requestTopic, type Section } from './store';
import type { useTopic } from './use-topic';

export default function TopicControls( {
	section,
	topic,
}: {
	section: Section;
	topic: ReturnType< typeof useTopic >;
} ) {
	const { category, entry } = topic;
	if ( ! category || ! entry?.data ) {
		return null;
	}
	const { data, busy, conflict } = entry;
	const error = getTopicError( entry, section );
	const actionsDisabled = !! busy || !! conflict || !! entry.error;
	const item = data.sections[ section ];
	const warning = item.publish_error || data.generationError;
	const label =
		section === 'summary'
			? __( 'Summary', 'ai' )
			: __( 'Narrative overview', 'ai' );
	const generate =
		item.draft || item.approved
			? __( 'Regenerate', 'ai' )
			: __( 'Generate', 'ai' );
	return (
		<div className="ai-topic-review">
			<p>{ category.name }</p>
			<p>
				{ __(
					'Previews stay private until published. Toolbar Save saves the layout.',
					'ai'
				) }
			</p>
			{ error && error !== warning && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ warning && (
				<Notice status="warning" isDismissible={ false }>
					{ warning }
				</Notice>
			) }
			{ data.hidden.includes( section ) && (
				<p>{ __( 'Published text is hidden.', 'ai' ) }</p>
			) }
			{ data.stale.includes( section ) && (
				<p>
					{ __(
						'Source articles changed. Regenerate to update.',
						'ai'
					) }
				</p>
			) }
			{ ( conflict || entry.error ) && (
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ !! busy }
					onClick={ () => void requestTopic( category.id ) }
				>
					{ __( 'Load latest version', 'ai' ) }
				</Button>
			) }
			<div className="ai-topic-review__actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ actionsDisabled || !! data.generationError }
					onClick={ () =>
						void requestTopic( category.id, 'generate', section )
					}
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
							disabled={ actionsDisabled || ! item.can_publish }
							onClick={ () =>
								void requestTopic(
									category.id,
									'save',
									section
								)
							}
						>
							{ __( 'Publish section', 'ai' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							disabled={ actionsDisabled }
							onClick={ () =>
								void requestTopic(
									category.id,
									'discard',
									section
								)
							}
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
