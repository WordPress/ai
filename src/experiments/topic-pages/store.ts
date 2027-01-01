/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, register, dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getErrorMessage } from '../../utils/errors';

export type Section = 'summary' | 'overview';
export type TopicState = {
	revision: string;
	sections: Record<
		Section,
		{
			approved: { preview_html?: string } | null;
			draft: { preview_html?: string } | null;
			can_publish: boolean;
			publish_error: string;
		}
	>;
	hidden: Section[];
	stale: Section[];
	generationError: string;
	timeline: string;
};
type Entry = {
	data?: TopicState | null;
	busy?: Section | 'load' | false;
	error?: string | null;
	errors?: Partial< Record< Section, string > >;
	conflict?: boolean;
	permissionDenied?: boolean;
};
type Action = { type: 'RECEIVE'; id: number; changes: Entry };

// All copies of a topic block share one revision and one pending request per term.
export const topicStore = createReduxStore( 'ai/topic-pages', {
	reducer( state: Record< number, Entry > = {}, action: Action ) {
		if ( action.type !== 'RECEIVE' ) {
			return state;
		}
		return {
			...state,
			[ action.id ]: { ...state[ action.id ], ...action.changes },
		};
	},
	actions: {
		receive( id: number, changes: Entry ): Action {
			return { type: 'RECEIVE', id, changes };
		},
	},
	selectors: {
		getTopic(
			state: Record< number, Entry >,
			id: number
		): Entry | undefined {
			return state[ id ];
		},
	},
} );
register( topicStore );

export function getTopicError(
	entry: Entry | undefined,
	section: Section | 'timeline'
) {
	return (
		entry?.error ||
		( section !== 'timeline' && entry?.errors?.[ section ] ) ||
		''
	);
}

export async function requestTopic(
	id: number,
	action?: 'generate' | 'save' | 'discard',
	section?: Section
) {
	const entry = select( topicStore ).getTopic( id );
	if ( entry?.busy ) {
		return;
	}
	const { receive } = dispatch( topicStore );
	const errors = { ...entry?.errors };
	if ( section ) {
		delete errors[ section ];
	}
	receive( id, { busy: section ?? 'load', error: null, errors } );
	try {
		const data = await apiFetch< TopicState >( {
			path: `/ai/v1/topic-pages/${ id }`,
			...( action
				? {
						method: 'POST',
						data: {
							action,
							section,
							revision: entry?.data?.revision ?? '',
						},
					}
				: {} ),
		} );
		receive( id, {
			data,
			conflict: false,
			permissionDenied: false,
			...( ! action ? { errors: {} } : {} ),
		} );
		return true;
	} catch ( error ) {
		const failure = error as { code?: string; data?: { status?: number } };
		const conflict = failure?.code === 'topic_conflict';
		const permissionDenied = failure?.data?.status === 403;
		const message = getErrorMessage( error );
		receive( id, {
			...( section && ! conflict && ! permissionDenied
				? { errors: { ...errors, [ section ]: message } }
				: { error: message } ),
			conflict,
			permissionDenied,
			...( permissionDenied ? { data: null } : {} ),
		} );
		// A source can change after loading the preview but before publication.
		if (
			failure?.code === 'topic_invalid_content' ||
			failure?.code === 'topic_sources_changed' ||
			failure?.code === 'topic_below_minimum'
		) {
			try {
				const data = await apiFetch< TopicState >( {
					path: `/ai/v1/topic-pages/${ id }`,
				} );
				receive( id, { data } );
			} catch ( refreshError ) {
				const refreshPermissionDenied =
					( refreshError as { data?: { status?: number } } )?.data
						?.status === 403;
				// Preserve the section error while exposing the failed read for retry.
				receive( id, {
					error: getErrorMessage( refreshError ),
					...( refreshPermissionDenied
						? { data: null, permissionDenied: true }
						: {} ),
				} );
			}
		}
		return false;
	} finally {
		receive( id, { busy: false } );
	}
}
