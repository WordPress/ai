/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Returns the translated label for a log status.
 *
 * @param status Log status.
 * @return Translated label, or the status itself when it is unknown.
 */
export const getStatusLabel = ( status: string ): string => {
	switch ( status ) {
		case 'success':
			return __( 'Success', 'ai' );
		case 'error':
			return __( 'Error', 'ai' );
		case 'failed':
			return __( 'Failed', 'ai' );
		case 'timeout':
			return __( 'Timeout', 'ai' );
		default:
			return status;
	}
};

export type LimitState = 'ok' | 'warning' | 'exceeded';

/**
 * Returns the translated label for a usage limit state.
 *
 * @param state Usage limit state.
 * @return Translated label.
 */
export const getLimitStateLabel = ( state: LimitState ): string => {
	switch ( state ) {
		case 'exceeded':
			return __( 'Limit exceeded', 'ai' );
		case 'warning':
			return __( 'Approaching limit', 'ai' );
		default:
			return __( 'Within limit', 'ai' );
	}
};

/**
 * Meter indicator tone for each usage limit state.
 */
export const LIMIT_STATE_TONES = {
	ok: 'success',
	warning: 'warning',
	exceeded: 'error',
} as const satisfies Record< LimitState, string >;
