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
		}
	>;
	hidden: Section[];
	stale: Section[];
	generationError: string;
	timeline: string;
};
type Entry = {
	data?: TopicState;
	busy?: boolean;
	error?: string;
	conflict?: boolean;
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
	receive( id, { busy: true, error: '' } );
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
		receive( id, { data, conflict: false } );
		return true;
	} catch ( error ) {
		receive( id, {
			error: getErrorMessage( error ),
			conflict: ( error as { code?: string } )?.code === 'topic_conflict',
		} );
		return false;
	} finally {
		receive( id, { busy: false } );
	}
}
