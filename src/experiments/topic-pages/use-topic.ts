/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { store as coreStore } from '@wordpress/core-data';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { topicStore, requestTopic } from './store';

type Category = { id: number; name: string; link: string };

export function useTopic() {
	const context = useSelect( ( select ) => {
		const editor = select( editorStore );
		if ( editor.getCurrentPostType() !== 'wp_template' ) {
			return {};
		}
		const templateId = editor.getCurrentPostId();
		const core = select( coreStore );
		const template = core.getEditedEntityRecord(
			'postType',
			'wp_template',
			templateId
		);
		const slug = template?.slug;
		if ( typeof slug !== 'string' || ! slug.startsWith( 'category-' ) ) {
			return {};
		}
		// WordPress creates category-{slug}. Older themes can also use category-{id}.
		const suffix = slug.slice( 'category-'.length );
		let decoded = suffix;
		try {
			decoded = decodeURIComponent( suffix );
		} catch {
			/* Keep a literal malformed slug. */
		}
		// Resolving a public term must not require permission to edit its taxonomy.
		const query = { slug: decoded, per_page: 1, context: 'view' };
		const categories = core.getEntityRecords(
			'taxonomy',
			'category',
			query
		) as Category[] | null;
		if (
			! core.hasFinishedResolution( 'getEntityRecords', [
				'taxonomy',
				'category',
				query,
			] )
		) {
			return { loading: true };
		}
		let category = categories?.[ 0 ];
		if ( ! category && /^\d+$/.test( suffix ) ) {
			const termQuery = { context: 'view' };
			category = core.getEntityRecord(
				'taxonomy',
				'category',
				Number( suffix ),
				termQuery
			) as Category | undefined;
			if (
				! core.hasFinishedResolution( 'getEntityRecord', [
					'taxonomy',
					'category',
					Number( suffix ),
					termQuery,
				] )
			) {
				return { loading: true };
			}
		}
		return { category };
	}, [] );
	const id = context.category?.id;
	const entry = useSelect(
		( select ) => ( id ? select( topicStore ).getTopic( id ) : undefined ),
		[ id ]
	);
	useEffect( () => {
		if ( id ) {
			void requestTopic( id );
		}
	}, [ id ] );
	return { ...context, entry };
}
