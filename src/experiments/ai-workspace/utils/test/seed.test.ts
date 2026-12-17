/**
 * External dependencies
 */
import { describe, expect, it } from 'vitest';

/**
 * Internal dependencies
 */
import { getSeedNotice, getSeedPrompt, seedContextPost } from '../seed';
import type { WorkspaceSeed } from '../../types';

const seed = ( overrides: Partial< WorkspaceSeed > = {} ): WorkspaceSeed => ( {
	postId: 12,
	status: 'ready',
	postType: 'post',
	title: 'Hello',
	prompt: '',
	...overrides,
} );

describe( 'getSeedNotice', () => {
	it( 'is null without a seed or when ready', () => {
		expect( getSeedNotice( null ) ).toBeNull();
		expect( getSeedNotice( seed() ) ).toBeNull();
		expect( getSeedNotice( seed( { status: 'prompt' } ) ) ).toBeNull();
	} );

	it( 'explains denied, not-found and unavailable', () => {
		expect( getSeedNotice( seed( { status: 'denied' } ) ) ).toContain(
			'permission'
		);
		expect( getSeedNotice( seed( { status: 'not-found' } ) ) ).toContain(
			'no longer exists'
		);
		expect( getSeedNotice( seed( { status: 'unavailable' } ) ) ).toBe(
			"The assistant can't read this post, so it wasn't added."
		);
	} );
} );

describe( 'getSeedPrompt', () => {
	it( 'does not name the post when ready', () => {
		expect( getSeedPrompt( seed() ) ).toBe( 'Help me improve this.' );
	} );

	it( 'keeps the palette prompt and is empty otherwise', () => {
		expect(
			getSeedPrompt( seed( { status: 'prompt', prompt: 'list drafts' } ) )
		).toBe( 'list drafts' );
		expect( getSeedPrompt( null ) ).toBe( '' );
		expect( getSeedPrompt( seed( { status: 'denied' } ) ) ).toBe( '' );
	} );
} );

describe( 'seedContextPost', () => {
	it( 'returns the post as a chip when ready', () => {
		expect( seedContextPost( seed() ) ).toEqual( {
			id: 12,
			title: 'Hello',
			type: 'post',
			status: '',
		} );
	} );

	it( 'is null for any other seed', () => {
		expect( seedContextPost( null ) ).toBeNull();
		expect( seedContextPost( seed( { status: 'denied' } ) ) ).toBeNull();
		expect(
			seedContextPost( seed( { status: 'unavailable' } ) )
		).toBeNull();
		expect( seedContextPost( seed( { status: 'prompt' } ) ) ).toBeNull();
	} );
} );
