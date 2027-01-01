/**
 * Collection of block utilities.
 */

/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { select, type SelectFunction } from '@wordpress/data';
import { serialize } from '@wordpress/blocks';

/**
 * Minimal block shape for text extraction and flattening.
 */
export interface BlockWithContent {
	name: string;
	attributes: {
		content?: string;
		value?: string;
		alt?: string;
		caption?: string;
		[ key: string ]: unknown;
	};
	innerBlocks?: BlockWithContent[];
}

export interface BlockWithClientId extends BlockWithContent {
	clientId: string;
	innerBlocks?: BlockWithClientId[];
}

type HTMLSerializable = {
	toHTMLString: () => string;
};

/**
 * Normalizes block attribute values into plain text.
 *
 * Newer editor versions may store RichText values as objects
 * (`{ text, formats, replacements }`) instead of raw strings.
 *
 * @param {unknown} value Attribute value.
 * @return {string} Plain text representation.
 */
function toPlainText( value: unknown ): string {
	if ( typeof value === 'string' ) {
		return value;
	}

	if (
		value &&
		typeof value === 'object' &&
		'text' in value &&
		typeof ( value as { text?: unknown } ).text === 'string'
	) {
		return ( value as { text: string } ).text;
	}

	return '';
}

/**
 * Extracts plain text content from a block's attributes.
 *
 * @param {BlockWithContent} block The block to extract text from.
 * @return {string} The plain text content of the block.
 */
export function getBlockText( block: BlockWithContent ): string {
	const attrs = block.attributes;

	switch ( block.name ) {
		case 'core/image':
			return [ attrs.alt ?? '', attrs.caption ?? '' ]
				.filter( Boolean )
				.join( ' ' );

		case 'core/table':
			// Tables don't have a simple text field; return empty to trigger
			// the general HTML content path.
			return '';

		default:
			// Most text blocks use `content` or `value`.
			return toPlainText( attrs.content ?? attrs.value ?? '' );
	}
}

/**
 * Returns the text an AI review or refinement of a block works on.
 *
 * Same as `getBlockText()`, except that an image gives only its alt text. Its
 * caption is passed as context instead (see `getBlockPlaceholder()`), so it is
 * not reviewed as alt text or copied into the alt text.
 *
 * @param {BlockWithContent} block The block.
 * @return {string} The text to review or refine.
 */
export function getReviewText( block: BlockWithContent ): string {
	if ( block.name === 'core/image' ) {
		return block.attributes.alt ?? '';
	}

	return getBlockText( block );
}

/**
 * Returns the placeholder that stands in for a block in the post context.
 *
 * An image keeps its visible caption next to the placeholder, as plain text,
 * so the model can use it as context for the alt text.
 *
 * @param {BlockWithContent} block       The block.
 * @param {string}           placeholder The placeholder text.
 * @return {string} The placeholder, followed by the image caption if there is one.
 */
export function getBlockPlaceholder(
	block: BlockWithContent,
	placeholder: string
): string {
	if ( block.name !== 'core/image' ) {
		return placeholder;
	}

	const caption = toPlainText( block.attributes.caption )
		.replace( /<[^>]+>/g, '' )
		.trim();

	return caption
		? `${ placeholder }\nImage has a visible caption: "${ caption }"`
		: placeholder;
}

/**
 * Recursively flattens a block tree into a flat array.
 *
 * @template T Block type extending BlockWithContent.
 * @param {T[]} blocks The top-level blocks array.
 * @return {T[]} A flat array of all blocks including inner blocks.
 */
export function flattenBlocks< T extends BlockWithContent >(
	blocks: T[]
): T[] {
	return blocks.reduce< T[] >( ( acc, block ) => {
		acc.push( block );
		if ( block.innerBlocks?.length ) {
			acc.push( ...flattenBlocks( block.innerBlocks as T[] ) );
		}
		return acc;
	}, [] );
}

/**
 * Replaces a block with a placeholder in the content.
 *
 * @param {string} content     The content to replace the block in.
 * @param {string} clientId    The client ID of the block to replace.
 * @param {string} placeholder The placeholder to replace the block with.
 * @return {string} The content with the block replaced by the placeholder.
 */
export function replaceBlockWithPlaceholder(
	content: string,
	clientId: string,
	placeholder: string
): string {
	// eslint-disable-next-line dot-notation -- getBlock from store index signature
	const block = select( blockEditorStore )[ 'getBlock' ]( clientId );
	if ( ! block ) {
		return content;
	}

	const serializedBlock = serialize( [ block ] );
	if ( ! serializedBlock || ! content.includes( serializedBlock ) ) {
		return content;
	}

	// Resolve which duplicate instance this clientId corresponds to and only
	// replace that occurrence in the serialized post content.
	// eslint-disable-next-line dot-notation -- getBlocks from store index signature
	const rootBlocks = select( blockEditorStore )[ 'getBlocks' ]();
	const flatBlocks = flattenBlocks(
		( rootBlocks ?? [] ) as BlockWithClientId[]
	);

	let targetOccurrence = 1;
	let matchCount = 0;

	for ( const flatBlock of flatBlocks ) {
		const flatSerialized = serialize( flatBlock as any );
		if ( flatSerialized !== serializedBlock ) {
			continue;
		}

		matchCount += 1;
		if ( flatBlock.clientId === clientId ) {
			targetOccurrence = matchCount;
			break;
		}
	}

	let occurrence = 0;
	let fromIndex = 0;

	while ( true ) {
		const index = content.indexOf( serializedBlock, fromIndex );
		if ( index === -1 ) {
			return content;
		}

		occurrence += 1;
		if ( occurrence === targetOccurrence ) {
			return (
				content.slice( 0, index ) +
				placeholder +
				content.slice( index + serializedBlock.length )
			);
		}

		fromIndex = index + serializedBlock.length;
	}
}

/**
 * Checks if a value is an object with a toHTMLString method.
 *
 * @param {unknown} value The value to check.
 * @return {boolean} True if the value is an object with a toHTMLString method, false otherwise.
 */
export function isHTMLSerializable(
	value: unknown
): value is HTMLSerializable {
	return (
		value !== null &&
		typeof value === 'object' &&
		'toHTMLString' in value &&
		typeof value.toHTMLString === 'function'
	);
}

/**
 * Converts a rich text attribute value into an HTML string.
 *
 * @param {unknown} value The attribute value: an HTML string, or a `RichTextData`
 *                        object in newer editor versions.
 * @return {string} The HTML string, or an empty string if the value isn't rich text.
 */
export function getRichTextHTML( value: unknown ): string {
	if ( typeof value === 'string' ) {
		return value;
	}

	if ( isHTMLSerializable( value ) ) {
		return value.toHTMLString();
	}

	return '';
}

/**
 * Extracts HTML content from a block's attributes.
 *
 * @param {BlockWithContent} block The block to extract HTML from.
 * @return {string} The HTML content of the block.
 */
export function getBlockHTML( block: BlockWithContent ): string {
	return getRichTextHTML(
		block.attributes.content ?? block.attributes.value ?? ''
	);
}

/**
 * Returns the attribute that stores a block's primary editable text.
 * Most text blocks use `content`; Pullquote uses `value`; and Image uses `alt`.
 *
 * @param {BlockWithContent} block The block to inspect.
 * @return {string | undefined} The editable text attribute.
 */
export function getEditableTextAttribute(
	block: BlockWithContent
): string | undefined {
	if ( block.name === 'core/image' ) {
		return 'alt';
	}

	if ( Object.hasOwn( block.attributes, 'content' ) ) {
		return 'content';
	}

	if ( Object.hasOwn( block.attributes, 'value' ) ) {
		return 'value';
	}

	return undefined;
}

/**
 * Resolves the block context for the current post/page being edited.
 *
 * In template mode, post blocks live inside `core/post-content` block.
 * In standard mode, the root blocks on the canvas are the post blocks directly.
 *
 * @param {SelectFunction} [selectFn] The WordPress data select function (defaults to `@wordpress/data` select).
 * @return An object containing rootClientId, allBlocks, and isMissingPostContent.
 */
export const getPostContentBlockContext = (
	selectFn: SelectFunction = select
) => {
	const { getBlocks, getBlocksByName, getBlockParentsByBlockName } =
		selectFn( blockEditorStore );

	// In template mode, post blocks live inside `core/post-content` block.
	const isShowingTemplate =
		selectFn( editorStore ).getRenderingMode() === 'template-locked';

	// Skip `post-content` blocks inside a Query Loop; those belong to
	// other posts in the list, not the current post. If none is found,
	// leave this `undefined` so `getBlocks()` uses the root canvas.
	const rootClientId = isShowingTemplate
		? getBlocksByName( 'core/post-content' ).find(
				( clientId ) =>
					getBlockParentsByBlockName( clientId, 'core/query' )
						.length === 0
			)
		: undefined;

	return {
		rootClientId,
		allBlocks: getBlocks( rootClientId ),
		isMissingPostContent: isShowingTemplate && ! rootClientId,
	};
};

/**
 * Returns a block's content: the plain-text alt and caption for images, the HTML otherwise.
 *
 * @param {BlockWithContent} block The block to extract content from.
 * @return {string} The content of the block.
 */
export function getBlockContent( block: BlockWithContent ): string {
	return block.name === 'core/image'
		? getBlockText( block )
		: getBlockHTML( block );
}

/**
 * Checks whether a block is no longer safe to update: it was removed, or its
 * content changed since it was captured.
 *
 * @param {string} clientId        The client ID of the block to check.
 * @param {string} originalContent The block's content, as returned by `getBlockContent()` when captured.
 * @return {boolean} True if the block is missing or its content changed, false otherwise.
 */
export function isBlockStale(
	clientId: string,
	originalContent: string
): boolean {
	const block = select( blockEditorStore ).getBlock( clientId );

	return ! block || getBlockContent( block ) !== originalContent;
}
