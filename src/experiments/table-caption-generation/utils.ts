/**
 * WordPress dependencies
 */
import { select, type SelectFunction } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import {
	type BlockWithContent,
	flattenBlocks,
	getBlockHTML,
	getPostContentBlockContext,
	getRichTextHTML,
} from '../../utils/blocks';
import type { TableAttributes, TableData, TableSnapshot } from './types';

const MAX_CONTEXT_BLOCKS = 3;

/**
 * Serializes table cells without including the existing caption.
 *
 * @param attributes Table attributes.
 * @return Serialized table data.
 */
export function getTableContent( attributes: TableAttributes ): string {
	const table: TableData = { head: [], body: [], foot: [] };

	for ( const section of [ 'head', 'body', 'foot' ] as const ) {
		table[ section ] = ( attributes[ section ] ?? [] ).map( ( row ) =>
			row.cells.map( ( cell ) => ( {
				content: getRichTextHTML( cell.content ),
				tag: cell.tag ?? 'td',
				...( cell.scope ? { scope: cell.scope } : {} ),
				...( Number( cell.colspan ) > 1
					? { colspan: Number( cell.colspan ) }
					: {} ),
				...( Number( cell.rowspan ) > 1
					? { rowspan: Number( cell.rowspan ) }
					: {} ),
			} ) )
		);
	}

	return JSON.stringify( table );
}

/**
 * Checks whether HTML contains visible text.
 *
 * @param html HTML to check.
 * @return Whether the HTML contains visible text.
 */
function hasText( html: string ): boolean {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	return Boolean( template.content.textContent?.trim() );
}

/**
 * Reads the selected table and its nearby post content.
 *
 * @param clientId Table client ID.
 * @param selectFn Registry selector.
 * @return Current source, or null if the table is not editable post content.
 */
export function getSnapshot(
	clientId: string,
	selectFn: SelectFunction = select
): TableSnapshot | null {
	const editor = selectFn( blockEditorStore );
	const block = editor.getBlock( clientId );
	const { getBlockEditingMode } = editor as unknown as {
		getBlockEditingMode: ( id: string ) => string;
	};

	if (
		! block ||
		block.name !== 'core/table' ||
		getBlockEditingMode( clientId ) !== 'default' ||
		editor.getBlockParentsByBlockName( clientId, [
			'core/block',
			'core/template-part',
			'core/query',
		] ).length > 0
	) {
		return null;
	}

	const post = getPostContentBlockContext( selectFn );

	if (
		post.isMissingPostContent ||
		( post.rootClientId &&
			! editor.getBlockParents( clientId ).includes( post.rootClientId ) )
	) {
		return null;
	}

	const attributes = block.attributes as TableAttributes;
	const siblings = editor.getBlocks(
		editor.getBlockRootClientId( clientId ) ?? undefined
	);
	const index = siblings.findIndex(
		( sibling ) => sibling.clientId === clientId
	);
	const [ before = [], after = [] ] = [ -1, 1 ].map( ( direction ) => {
		let siblingIndex = index + direction;
		let sibling = siblings[ siblingIndex ];
		// Layout-only blocks and blank paragraphs should not hide nearby text.
		while (
			sibling?.name === 'core/spacer' ||
			sibling?.name === 'core/separator' ||
			( sibling?.name === 'core/paragraph' &&
				! hasText( getBlockHTML( sibling ) ) )
		) {
			siblingIndex += direction;
			sibling = siblings[ siblingIndex ];
		}
		return sibling
			? flattenBlocks( [ sibling ] )
					.map(
						( nearbyBlock: BlockWithContent ) =>
							getBlockHTML( nearbyBlock ) ||
							getRichTextHTML( nearbyBlock.attributes.caption )
					)
					.filter( hasText )
			: [];
	} );
	// Keep the closest preceding text and reserve space for following text.
	const beforeCount = Math.min(
		before.length,
		MAX_CONTEXT_BLOCKS - ( after.length ? 1 : 0 )
	);
	const context = [
		...before.slice( before.length - beforeCount ),
		...after.slice( 0, MAX_CONTEXT_BLOCKS - beforeCount ),
	].join( '\n' );
	const postEditor = selectFn( editorStore );
	const title = String( postEditor.getEditedPostAttribute( 'title' ) ?? '' );

	return {
		postId: postEditor.getCurrentPostId() as number,
		table: getTableContent( attributes ),
		caption: getRichTextHTML( attributes.caption ),
		title,
		context,
	};
}

/**
 * Checks whether a suggestion still matches the current source.
 *
 * @param current Current source.
 * @param source  Source used for generation.
 * @return Whether the source is unchanged.
 */
export function isSameSource(
	current: TableSnapshot | null,
	source: TableSnapshot
): boolean {
	return (
		current !== null &&
		current.postId === source.postId &&
		current.table === source.table &&
		current.caption === source.caption &&
		current.title === source.title &&
		current.context === source.context
	);
}
