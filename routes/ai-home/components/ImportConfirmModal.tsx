/**
 * WordPress dependencies
 */
import { Button, Notice, Stack } from '@wordpress/ui';
import { Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

interface ImportConfirmModalProps {
	onConfirm: () => void;
	onCancel: () => void;
	isImporting: boolean;
	importError: string;
}

/**
 * ImportConfirmModal component.
 *
 * Displayed to ask the user to confirm before overwriting settings during
 * an AI settings import.
 *
 * @param {ImportConfirmModalProps}              props             The component props.
 * @param {ImportConfirmModalProps['onConfirm']} props.onConfirm   Called when the import is confirmed.
 * @param {ImportConfirmModalProps['onCancel']}  props.onCancel    Called when the import is cancelled.
 * @param {boolean}                              props.isImporting Whether the import request is in flight.
 * @param {string}                               props.importError Error from the last import attempt.
 * @return {React.JSX.Element} The component.
 */
export function ImportConfirmModal( {
	onConfirm,
	onCancel,
	isImporting,
	importError,
}: ImportConfirmModalProps ): React.JSX.Element {
	return (
		<Modal
			title={ __( 'Import AI Settings', 'ai' ) }
			onRequestClose={ onCancel }
			size="medium"
		>
			<p>
				{ __(
					'This will overwrite your existing AI settings. Are you sure?',
					'ai'
				) }
			</p>
			<Stack direction="column" gap="md">
				<Notice.List>
					{ importError && (
						<Notice.Root intent="error" politeness="assertive">
							<Notice.Description>
								{ importError }
							</Notice.Description>
						</Notice.Root>
					) }
				</Notice.List>
				<Stack direction="row" gap="sm" justify="flex-end">
					<Button
						variant="outline"
						onClick={ onCancel }
						disabled={ isImporting }
					>
						{ __( 'Cancel', 'ai' ) }
					</Button>
					<Button
						variant="solid"
						onClick={ onConfirm }
						disabled={ isImporting }
						loading={ isImporting }
						loadingAnnouncement={
							isImporting ? __( 'Importing settings…', 'ai' ) : ''
						}
					>
						{ __( 'Import', 'ai' ) }
					</Button>
				</Stack>
			</Stack>
		</Modal>
	);
}
