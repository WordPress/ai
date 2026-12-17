/**
 * Unit coverage for the AI Workspace context chip helpers.
 */
/**
 * External dependencies
 */
import { describe, expect, test } from 'vitest';

/**
 * Internal dependencies
 */
import {
	MAX_CONTEXT_POSTS,
	addContextPost,
	chipMeta,
	contextIds,
	isContextFull,
	keptIds,
	notInContextMessage,
	removeContextPost,
	restoreContextPost,
	settledSaveIds,
	settleTurnContext,
	toContextPosts,
	toDroppedIds,
} from '../context';
import type { ContextPost } from '../../types';

const post = (
	id: number,
	overrides: Partial< ContextPost > = {}
): ContextPost => ( {
	id,
	title: 'Post ' + id,
	type: 'post',
	status: 'publish',
	...overrides,
} );

describe( 'AI Workspace context chips', () => {
	test( 'adds a post at the end', () => {
		expect( addContextPost( [ post( 1 ) ], post( 2 ) ) ).toEqual( [
			post( 1 ),
			post( 2 ),
		] );
	} );

	test( 'ignores a post already added', () => {
		const list = [ post( 1 ) ];

		expect( addContextPost( list, post( 1, { title: 'Renamed' } ) ) ).toBe(
			list
		);
	} );

	test( 'is full at five and adds nothing more', () => {
		const list = [ 1, 2, 3, 4, 5 ].map( ( id ) => post( id ) );

		expect( MAX_CONTEXT_POSTS ).toBe( 5 );
		expect( isContextFull( list ) ).toBe( true );
		expect( isContextFull( list.slice( 0, 4 ) ) ).toBe( false );
		expect( addContextPost( list, post( 6 ) ) ).toBe( list );
	} );

	test( 'removes a post by ID', () => {
		expect(
			removeContextPost( [ post( 1 ), post( 2 ), post( 3 ) ], 2 )
		).toEqual( [ post( 1 ), post( 3 ) ] );
		expect( removeContextPost( [ post( 1 ) ], 9 ) ).toEqual( [
			post( 1 ),
		] );
	} );

	test( 'puts a chip back where it was when its removal failed', () => {
		expect(
			restoreContextPost( [ post( 1 ), post( 3 ) ], post( 2 ), 1 )
		).toEqual( [ post( 1 ), post( 2 ), post( 3 ) ] );
		expect( restoreContextPost( [], post( 2 ), 4 ) ).toEqual( [
			post( 2 ),
		] );
	} );

	test( 'puts back nothing already there or past the limit', () => {
		const full = [ 1, 3, 4, 5, 6 ].map( ( id ) => post( id ) );

		expect( restoreContextPost( [ post( 2 ) ], post( 2 ), 0 ) ).toEqual( [
			post( 2 ),
		] );
		expect( restoreContextPost( full, post( 2 ), 1 ) ).toBe( full );
	} );

	test( 'lists IDs in chip order', () => {
		expect( contextIds( [ post( 3 ), post( 1 ), post( 2 ) ] ) ).toEqual( [
			3, 1, 2,
		] );
	} );

	test( 'keeps only saved IDs still on the list', () => {
		expect(
			keptIds( [ post( 1 ), post( 3 ), post( 4 ) ], [ 1, 2, 3 ] )
		).toEqual( [ 1, 3 ] );
	} );

	test( 'describes a chip by type, and status unless published', () => {
		expect( chipMeta( post( 1, { type: 'page' } ) ) ).toBe( 'page' );
		expect( chipMeta( post( 1, { status: 'draft' } ) ) ).toBe(
			'post, draft'
		);
		expect( chipMeta( post( 1, { status: '' } ) ) ).toBe( 'post' );
	} );
} );

describe( 'AI Workspace context payloads', () => {
	test( 'narrows a list of posts, skipping malformed rows', () => {
		expect(
			toContextPosts( [
				{ id: 4, title: 'Four', type: 'page', status: 'draft' },
				{ id: 0, title: 'Zero', type: 'post', status: 'publish' },
				{ id: '5', title: 'Five' },
				{ id: 6 },
				null,
				{ id: 4, title: 'Again', type: 'page', status: 'draft' },
			] )
		).toEqual( [
			post( 4, { title: 'Four', type: 'page', status: 'draft' } ),
			post( 6, { title: '', type: '', status: '' } ),
		] );
		expect( toContextPosts( 'nope' ) ).toEqual( [] );
	} );

	test( 'reads dropped IDs', () => {
		expect(
			toDroppedIds( [
				{ id: 2, reason: 'not-found' },
				{ id: 3, reason: 'unavailable' },
				{ reason: 'not-found' },
			] )
		).toEqual( [ 2, 3 ] );
		expect( toDroppedIds( undefined ) ).toEqual( [] );
	} );

	test( 'reads the refusal for a post removed from the chat', () => {
		expect(
			notInContextMessage( {
				code: 'workspace_post_not_in_context',
				message: 'This post was removed.',
			} )
		).toBe( 'This post was removed.' );
		expect(
			notInContextMessage( {
				code: 'workspace_proposal_expired',
				message: 'Expired.',
			} )
		).toBe( '' );
		expect( notInContextMessage( null ) ).toBe( '' );
	} );
} );

describe( 'AI Workspace context after a turn', () => {
	test( 'takes the server’s chips when nothing changed meanwhile', () => {
		const sent = [ post( 1, { status: '' } ), post( 2 ) ];

		expect(
			settleTurnContext( sent, sent, [ post( 1 ), post( 2 ) ], [] )
		).toEqual( {
			context: [ post( 1 ), post( 2 ) ],
			dropped: [],
			narrowed: null,
		} );
	} );

	test( 'strikes through a dropped post', () => {
		const sent = [ post( 1 ), post( 2 ) ];

		expect( settleTurnContext( sent, sent, [ post( 1 ) ], [ 2 ] ) ).toEqual(
			{
				context: [ post( 1 ) ],
				dropped: [ post( 2 ) ],
				narrowed: null,
			}
		);
	} );

	test( 'saves a removal made while the first turn ran', () => {
		const sent = [ post( 1 ), post( 2 ) ];
		const local = [ post( 1 ) ];

		expect(
			settleTurnContext( sent, local, [ post( 1 ), post( 2 ) ], [] )
		).toEqual( {
			context: [ post( 1 ) ],
			dropped: [],
			narrowed: [ 1 ],
		} );
	} );

	test( 'saves removing every chip while a turn ran', () => {
		const sent = [ post( 1 ) ];

		expect( settleTurnContext( sent, [], [ post( 1 ) ], [] ) ).toEqual( {
			context: [],
			dropped: [],
			narrowed: [],
		} );
	} );

	test( 'keeps a chip added while the turn ran, without saving it', () => {
		const sent = [ post( 1 ), post( 2 ) ];
		const local = [ post( 2 ), post( 3 ) ];

		expect(
			settleTurnContext( sent, local, [ post( 1 ), post( 2 ) ], [] )
		).toEqual( {
			context: [ post( 2 ), post( 3 ) ],
			dropped: [],
			narrowed: [ 2 ],
		} );
	} );

	test( 'keeps unsent chips after a follow-up', () => {
		const local = [ post( 1 ), post( 4 ) ];

		expect( settleTurnContext( [], local, [ post( 1 ) ], [] ) ).toEqual( {
			context: [ post( 1 ), post( 4 ) ],
			dropped: [],
			narrowed: null,
		} );
	} );

	test( 'does not strike through a dropped post already removed', () => {
		const sent = [ post( 1 ), post( 2 ) ];

		expect(
			settleTurnContext( sent, [ post( 1 ) ], [ post( 1 ) ], [ 2 ] )
		).toEqual( {
			context: [ post( 1 ) ],
			dropped: [],
			narrowed: null,
		} );
	} );
} );

describe( 'AI Workspace save after a turn with a removal', () => {
	test( 'a turn that errored narrows what was saved and sent', () => {
		expect(
			settledSaveIds(
				[ post( 1 ) ],
				[ 1, 2 ],
				[ post( 1 ), post( 2 ) ],
				null
			)
		).toEqual( [ 1 ] );
	} );

	test( 'a turn that returned posts narrows to those posts', () => {
		expect(
			settledSaveIds(
				[ post( 1 ) ],
				[ 1, 2 ],
				[ post( 1 ) ],
				[ post( 1 ), post( 2 ) ]
			)
		).toEqual( [ 1 ] );
	} );

	test( 'never widens past what the chat holds', () => {
		expect(
			settledSaveIds( [ post( 1 ), post( 3 ) ], [ 1 ], [], null )
		).toEqual( [ 1 ] );
	} );
} );
