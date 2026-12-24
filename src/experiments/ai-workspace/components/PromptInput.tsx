/**
 * The workspace composer: the message input and its turn controls.
 */

/**
 * WordPress dependencies
 */
import { Button, TextareaControl } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';
/**
 * External dependencies
 */
import type { KeyboardEvent, MutableRefObject, ReactNode } from 'react';

/**
 * Renders the multi-line prompt input and its turn controls.
 *
 * @param props                Component props.
 * @param props.value          The current draft message.
 * @param props.onChange       Draft change handler.
 * @param props.onSubmit       Send handler.
 * @param props.onStop         Stop handler.
 * @param props.isRunning      Whether a turn is in flight; the draft stays editable but cannot be sent.
 * @param props.isStopping     Whether a stop has been requested.
 * @param props.isBusy         Whether the input is held for a short request that cannot be stopped.
 * @param props.inputRef       Ref for the textarea, used to restore focus.
 * @param props.scopeControl   The context-scope control, rendered in the footer.
 * @param props.contextChips   The added posts, rendered above the message.
 * @param props.contextControl The Add context control, rendered before the scope control.
 * @return The rendered composer.
 */
export default function PromptInput( {
	value,
	onChange,
	onSubmit,
	onStop,
	isRunning,
	isStopping,
	isBusy = false,
	inputRef,
	scopeControl,
	contextChips = null,
	contextControl = null,
}: {
	value: string;
	onChange: ( value: string ) => void;
	onSubmit: () => void;
	onStop: () => void;
	isRunning: boolean;
	isStopping: boolean;
	isBusy?: boolean;
	inputRef: MutableRefObject< HTMLTextAreaElement | null >;
	scopeControl: ReactNode;
	contextChips?: ReactNode;
	contextControl?: ReactNode;
} ) {
	const shortcutId = useInstanceId(
		PromptInput,
		'ai-workspace-composer-shortcut'
	) as string;

	const canSend = ! isRunning && ! isBusy && '' !== value.trim();

	const onKeyDown = ( event: KeyboardEvent< HTMLTextAreaElement > ): void => {
		if ( 'Enter' === event.key && ( event.metaKey || event.ctrlKey ) ) {
			event.preventDefault();

			if ( canSend ) {
				onSubmit();
			}
		}
	};

	return (
		<div className="ai-workspace__composer-fields">
			{ contextChips }
			<TextareaControl
				hideLabelFromVision
				ref={ inputRef }
				label={ __( 'Message', 'ai' ) }
				placeholder={ __(
					'Ask about your site or describe what you want to make. ⌘/Ctrl + Enter to send.',
					'ai'
				) }
				// The placeholder disappears once typing starts, so describe the shortcut too.
				aria-describedby={ shortcutId }
				aria-keyshortcuts="Meta+Enter Control+Enter"
				rows={ 3 }
				value={ value }
				// Read-only rather than disabled while busy, so focus stays here.
				readOnly={ isBusy }
				onChange={ onChange }
				onKeyDown={ onKeyDown }
			/>
			<p id={ shortcutId } className="screen-reader-text">
				{ __( 'Press Command or Control and Enter to send.', 'ai' ) }
			</p>

			<div className="ai-workspace__actions">
				<div className="ai-workspace__actions-start">
					{ contextControl }
					{ scopeControl }
				</div>

				<div className="ai-workspace__actions-end">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ ! isRunning || isStopping }
						accessibleWhenDisabled
						onClick={ onStop }
					>
						{ isStopping
							? __( 'Stopping…', 'ai' )
							: __( 'Stop', 'ai' ) }
					</Button>

					<Button
						__next40pxDefaultSize
						variant="primary"
						disabled={ ! canSend }
						accessibleWhenDisabled
						onClick={ onSubmit }
					>
						{ __( 'Send', 'ai' ) }
					</Button>
				</div>
			</div>
		</div>
	);
}
