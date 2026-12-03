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
	busy?: boolean;
	error?: { message: string; section?: Section } | null;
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
	receive( id, { busy: true, error: null } );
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
		receive( id, { data, conflict: false, permissionDenied: false } );
		return true;
	} catch ( error ) {
		const failure = error as { code?: string; data?: { status?: number } };
		const conflict = failure?.code === 'topic_conflict';
		const permissionDenied = failure?.data?.status === 403;
		receive( id, {
			error: {
				message: getErrorMessage( error ),
				...( section && ! conflict ? { section } : {} ),
			},
			conflict,
			permissionDenied,
			...( permissionDenied ? { data: null } : {} ),
		} );
		// A source can change after loading the preview but before publication.
		if (
			failure?.code === 'topic_invalid_content' ||
			failure?.code === 'topic_sources_changed'
		) {
			try {
				const data = await apiFetch< TopicState >( {
					path: `/ai/v1/topic-pages/${ id }`,
				} );
				receive( id, { data } );
			} catch {
				// Keep the original error and let the editor retry the read.
			}
		}
		return false;
	} finally {
		receive( id, { busy: false } );
	}
}
