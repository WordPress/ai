/**
 * The posts added to a chat as context, kept apart from the components for testing.
 */

/**
 * Internal dependencies
 */
import type { ContextPost } from '../types';

/**
 * Most posts a chat can hold at once (`Conversation_Store::MAX_CONTEXT_POSTS`).
 */
export const MAX_CONTEXT_POSTS = 5;

/**
 * Narrows a value to a plain record.
 *
 * @param value The value.
 * @return The record, or null.
 */
function toRecord( value: unknown ): Record< string, unknown > | null {
	if ( ! value || typeof value !== 'object' || Array.isArray( value ) ) {
		return null;
	}

	return value as Record< string, unknown >;
}

/**
 * Reads a string property from an untrusted record.
 *
 * @param record The record.
 * @param key    The property to read.
 * @return The string value, or an empty string.
 */
function readString( record: Record< string, unknown >, key: string ): string {
	const value = record[ key ];

	return typeof value === 'string' ? value : '';
}

/**
 * Reads a positive integer ID from an untrusted record.
 *
 * @param record The record.
 * @return The ID, or zero.
 */
function readId( record: Record< string, unknown > ): number {
	const value = record[ 'id' ]; // eslint-disable-line dot-notation

	return typeof value === 'number' && Number.isInteger( value ) && value > 0
		? value
		: 0;
}

/**
 * Adds a post to the end of the list.
 *
 * @param list The chips.
 * @param post The post to add.
 * @return The new list, or the same list when the post is there already or the list is full.
 */
export function addContextPost(
	list: ContextPost[],
	post: ContextPost
): ContextPost[] {
	if (
		isContextFull( list ) ||
		list.some( ( item ) => item.id === post.id )
	) {
		return list;
	}

	return [ ...list, post ];
}

/**
 * Removes a post from the list.
 *
 * @param list The chips.
 * @param id   The post ID.
 * @return The new list.
 */
export function removeContextPost(
	list: ContextPost[],
	id: number
): ContextPost[] {
	return list.filter( ( item ) => item.id !== id );
}

/**
 * Puts a chip back at its old place after its removal failed.
 *
 * @param list  The chips.
 * @param post  The post to put back.
 * @param index Where it was.
 * @return The new list, or the same list when the post is there already or the list is full.
 */
export function restoreContextPost(
	list: ContextPost[],
	post: ContextPost,
	index: number
): ContextPost[] {
	if (
		isContextFull( list ) ||
		list.some( ( item ) => item.id === post.id )
	) {
		return list;
	}

	const next = [ ...list ];

	next.splice( Math.max( 0, index ), 0, post );

	return next;
}

/**
 * Lists the chips' post IDs, in order.
 *
 * @param list The chips.
 * @return The IDs.
 */
export function contextIds( list: ContextPost[] ): number[] {
	return list.map( ( item ) => item.id );
}

/**
 * Reports whether the list holds as many posts as a chat can.
 *
 * @param list The chips.
 * @return Whether it is full.
 */
export function isContextFull( list: ContextPost[] ): boolean {
	return list.length >= MAX_CONTEXT_POSTS;
}

/**
 * Returns the saved IDs still on the list, so a save only ever narrows.
 *
 * @param list  The chips.
 * @param saved The IDs the chat has saved.
 * @return The saved IDs to keep.
 */
export function keptIds( list: ContextPost[], saved: number[] ): number[] {
	const ids = contextIds( list );

	return saved.filter( ( id ) => ids.includes( id ) );
}

/**
 * Describes a chip's post: its type, and its status unless published.
 *
 * @param post The post.
 * @return The description, such as `post, draft`.
 */
export function chipMeta( post: ContextPost ): string {
	return [ post.type, 'publish' === post.status ? '' : post.status ]
		.filter( ( part ) => '' !== part )
		.join( ', ' );
}

/**
 * Narrows a list of posts from the server, once each.
 *
 * @param value The raw list.
 * @return The posts with a valid ID.
 */
export function toContextPosts( value: unknown ): ContextPost[] {
	if ( ! Array.isArray( value ) ) {
		return [];
	}

	const posts: ContextPost[] = [];

	value.forEach( ( row ) => {
		const record = toRecord( row );
		const id = record ? readId( record ) : 0;

		if (
			! record ||
			0 === id ||
			posts.some( ( item ) => item.id === id )
		) {
			return;
		}

		posts.push( {
			id,
			title: readString( record, 'title' ),
			type: readString( record, 'type' ),
			status: readString( record, 'status' ),
		} );
	} );

	return posts;
}

/**
 * Reads the IDs a turn dropped from its context.
 *
 * @param value The raw `context_dropped` list.
 * @return The IDs.
 */
export function toDroppedIds( value: unknown ): number[] {
	if ( ! Array.isArray( value ) ) {
		return [];
	}

	return value
		.map( ( row ) => {
			const record = toRecord( row );

			return record ? readId( record ) : 0;
		} )
		.filter( ( id ) => id > 0 );
}

/**
 * Reads the refusal of a change to a post removed from the chat.
 *
 * @param value The raw error response.
 * @return The server's message, or an empty string for any other error.
 */
export function notInContextMessage( value: unknown ): string {
	const record = toRecord( value );

	if (
		! record ||
		'workspace_post_not_in_context' !== readString( record, 'code' )
	) {
		return '';
	}

	return readString( record, 'message' );
}

/**
 * Works out the chips after a turn, keeping what the person changed while it ran.
 *
 * @param sent     The chips the turn was sent with; empty for a follow-up, which sends none.
 * @param local    The chips on screen now.
 * @param response The posts the turn used.
 * @param dropped  The IDs the turn dropped.
 * @return The chips, the dropped chips to strike through, and the IDs to save when a removal made during the turn must be saved again, else null.
 */
export function settleTurnContext(
	sent: ContextPost[],
	local: ContextPost[],
	response: ContextPost[],
	dropped: number[]
): {
	context: ContextPost[];
	dropped: ContextPost[];
	narrowed: number[] | null;
} {
	const sentIds = contextIds( sent );
	const localIds = contextIds( local );
	const used = new Map( response.map( ( post ) => [ post.id, post ] ) );

	const context = local
		.filter( ( post ) =>
			used.has( post.id )
				? true
				: ! sentIds.includes( post.id ) && ! dropped.includes( post.id )
		)
		.map( ( post ) => used.get( post.id ) ?? post );

	const removed = response.some( ( post ) => ! localIds.includes( post.id ) );

	return {
		context,
		dropped: local.filter( ( post ) => dropped.includes( post.id ) ),
		narrowed: removed ? keptIds( local, contextIds( response ) ) : null,
	};
}

/**
 * Lists the IDs to save after a turn in which a chip was removed.
 *
 * @param local The chips on screen now.
 * @param saved The IDs the chat had saved.
 * @param sent  The chips the turn was sent with.
 * @param used  The posts the turn used, or null when it returned none.
 * @return The IDs to keep, never wider than what the chat holds.
 */
export function settledSaveIds(
	local: ContextPost[],
	saved: number[],
	sent: ContextPost[],
	used: ContextPost[] | null
): number[] {
	const held = used
		? contextIds( used )
		: Array.from( new Set( [ ...saved, ...contextIds( sent ) ] ) );

	return keptIds( local, held );
}
