/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * WordPress dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	ensureNoteAuthorEmail,
	getNoteErrorMessage,
	isMissingAuthorDataError,
} from '../note-author';

vi.mock( '@wordpress/data', () => ( { dispatch: vi.fn() } ) );
vi.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

const MESSAGE =
	"Notes can't be created because your profile has no email address and Settings > Discussion requires a name and email.";

describe( 'ensureNoteAuthorEmail', () => {
	const createErrorNotice = vi.fn();

	beforeEach( () => {
		createErrorNotice.mockClear();
		vi.mocked( dispatch as any ).mockReturnValue( { createErrorNotice } );
	} );

	afterEach( () => {
		vi.unstubAllGlobals();
	} );

	// wp_localize_script() turns false into an empty string and true into '1'.
	it.each( [ undefined, {}, { isEmailMissing: '' } ] )(
		'allows a review without a notice when the data is %o',
		( data ) => {
			vi.stubGlobal( 'window', { aiEditorialNotesData: data } );

			expect( ensureNoteAuthorEmail( 'notice' ) ).toBe( true );
			expect( createErrorNotice ).not.toHaveBeenCalled();
		}
	);

	it( 'stops the review and explains why when a required email is missing', () => {
		vi.stubGlobal( 'window', {
			aiEditorialNotesData: { isEmailMissing: '1' },
		} );

		expect( ensureNoteAuthorEmail( 'notice' ) ).toBe( false );
		expect( createErrorNotice ).toHaveBeenCalledWith( MESSAGE, {
			id: 'notice',
			isDismissible: true,
		} );
	} );
} );

describe( 'getNoteErrorMessage', () => {
	it( 'explains the missing author data error from Core', () => {
		const error = {
			code: 'rest_comment_author_data_required',
			message:
				'Creating a comment requires valid author name and email values.',
		};

		expect( isMissingAuthorDataError( error ) ).toBe( true );
		expect( getNoteErrorMessage( error ) ).toBe( MESSAGE );
	} );

	it( 'keeps the message of any other error', () => {
		const error = { code: 'rest_cannot_create', message: 'Not allowed.' };

		expect( isMissingAuthorDataError( error ) ).toBe( false );
		expect( getNoteErrorMessage( error ) ).toBe( 'Not allowed.' );
		expect( getNoteErrorMessage( 'Failed' ) ).toBe( 'Failed' );
	} );
} );
