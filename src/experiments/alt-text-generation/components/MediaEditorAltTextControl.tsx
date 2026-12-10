/**
 * Alt text generation control for Gutenberg's experimental Media Editor.
 */

/**
 * WordPress dependencies
 */
import { Button, TextareaControl, Notice } from '@wordpress/components';
import { update } from '@wordpress/icons';
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { DataFormControlProps } from '@wordpress/dataviews/wp';

/**
 * Internal dependencies
 */
import { getButtonLabel } from './AltTextControls';
import { generateAltText } from '../../../utils/generate-alt-text';
import type { MediaEditorAttachment } from '../types';

/**
 * MediaEditorAltTextControl component.
 *
 * Replaces the core `alt_text` field to add a generate/regenerate button.
 *
 * @param {DataFormControlProps<MediaEditorAttachment>}             props                     The DataForm control props.
 * @param {MediaEditorAttachment}                                   props.data                The attachment record.
 * @param {Object}                                                  props.field               The normalized field definition.
 * @param {DataFormControlProps<MediaEditorAttachment>['onChange']} props.onChange            Callback to update the attachment record.
 * @param {boolean}                                                 props.hideLabelFromVision Whether to visually hide the textarea label.
 * @return {React.JSX.Element|null} The control.
 */
export function MediaEditorAltTextControl( {
	data,
	field,
	onChange,
	hideLabelFromVision,
}: DataFormControlProps< MediaEditorAttachment > ): React.JSX.Element | null {
	const {
		id: attachmentId,
		alt_text: currentAlt,
		source_url: imageUrl,
	} = data || {};

	const [ isGenerating, setIsGenerating ] = useState< boolean >( false );
	const [ showDecorativeNotice, setShowDecorativeNotice ] =
		useState< boolean >( false );
	const [ error, setError ] = useState< string | null >( null );
	const generateButtonRef = useRef< HTMLButtonElement >( null );

	const hasExistingAlt =
		typeof currentAlt === 'string' && currentAlt.trim().length > 0;
	const canGenerate = !! attachmentId || !! imageUrl;
	const isDisabled = field.isDisabled?.( { item: data, field } ) ?? false;

	/**
	 * Handles the generate/regenerate button click.
	 * Writes the returned suggestion directly into the textarea.
	 */
	const handleGenerate = async () => {
		setIsGenerating( true );
		setShowDecorativeNotice( false );
		setError( null );

		try {
			const result = await generateAltText( attachmentId, imageUrl );

			if ( result.is_decorative ) {
				onChange( { alt_text: '' } );
				setShowDecorativeNotice( true );
			} else {
				onChange( { alt_text: result.alt_text } );
			}
		} catch ( err: any ) {
			setError(
				err?.message ||
					__( 'An error occurred while generating alt text.', 'ai' )
			);
		} finally {
			setIsGenerating( false );
		}
	};

	return (
		<div className="ai-alt-text-controls ai-alt-text-controls--media-editor">
			{ /* Core alt text textarea (mirrors the field being replaced). */ }
			<TextareaControl
				label={ field.label }
				help={ field.description }
				hideLabelFromVision={ !! hideLabelFromVision }
				value={ currentAlt || '' }
				onChange={ ( value ) => onChange( { alt_text: value } ) }
				disabled={ isDisabled }
				rows={ 2 }
			/>

			{ /* Decorative image notice. */ }
			{ showDecorativeNotice && (
				<div style={ { marginTop: '12px' } }>
					<Notice status="info" isDismissible={ false }>
						{ __(
							'This image appears to be decorative. Applying will set an empty alt attribute, which tells screen readers to skip it.',
							'ai'
						) }
					</Notice>
				</div>
			) }

			{ /* Generation error notice. */ }
			{ error && (
				<div style={ { marginTop: '12px' } }>
					<Notice
						status="error"
						onRemove={ () => {
							setError( null );
							generateButtonRef.current?.focus();
						} }
					>
						{ error }
					</Notice>
				</div>
			) }

			{ /* Generate / Regenerate button. */ }
			{ canGenerate && (
				<Button
					ref={ generateButtonRef }
					variant="secondary"
					onClick={ handleGenerate }
					disabled={ isGenerating || isDisabled }
					style={ {
						width: '100%',
						justifyContent: 'center',
						marginTop: '8px',
					} }
					isBusy={ isGenerating }
					icon={ update }
					__next40pxDefaultSize
					accessibleWhenDisabled
				>
					{ getButtonLabel( hasExistingAlt, isGenerating ) }
				</Button>
			) }
		</div>
	);
}
