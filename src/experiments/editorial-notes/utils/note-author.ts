/**
 * Utilities for the author details WordPress requires to create a Note.
 */

/**
 * WordPress dependencies
 */
import { dispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Returns the message shown when the current user has no email address.
 *
 * @return The translated message.
 */
function getMissingEmailMessage(): string {
	return __(
		"Notes can't be created because your profile has no email address and Settings > Discussion requires a name and email.",
		'ai'
	);
}

/**
 * Checks whether a Note failed to save because its author has no name or email address.
 *
 * @param error The error to check.
 * @return True for Core's missing author data error.
 */
export function isMissingAuthorDataError( error: any ): boolean {
	return error?.code === 'rest_comment_author_data_required';
}

/**
 * Returns the message to show for an error raised while reviewing.
 *
 * @param error The error to describe.
 * @return The message to show.
 */
export function getNoteErrorMessage( error: any ): string {
	return isMissingAuthorDataError( error )
		? getMissingEmailMessage()
		: ( error?.message ?? String( error ) );
}

/**
 * Checks whether the current user can be a Note author and creates a notice if not.
 *
 * @param noticeId Unique ID for the notice to prevent duplicates.
 * @return True if Notes can be created, false if a required email address is missing.
 */
export function ensureNoteAuthorEmail( noticeId: string ): boolean {
	if ( ! ( window as any ).aiEditorialNotesData?.isEmailMissing ) {
		return true;
	}

	dispatch( noticesStore ).createErrorNotice( getMissingEmailMessage(), {
		id: noticeId,
		isDismissible: true,
	} );

	return false;
}
