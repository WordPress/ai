/**
 * WordPress dependencies
 */
import { applyFormat, create, toHTMLString } from '@wordpress/rich-text';

export interface LinkSuggestion {
	anchor_text: string;
	url: string;
	title: string;
	context: string;
}

/**
 * Collapses whitespace while retaining offsets into the rich-text value.
 *
 * @param text Text to normalize.
 * @return Normalized text and its original character offsets.
 */
function normalizeText( text: string ) {
	let normalized = '';
	const offsets: number[] = [];

	for ( let i = 0; i < text.length; i++ ) {
		const character = text.charAt( i );
		if ( /\s/.test( character ) ) {
			if ( ! normalized || normalized.endsWith( ' ' ) ) {
				continue;
			}
			normalized += ' ';
		} else {
			normalized += character;
		}
		offsets.push( i );
	}

	return { text: normalized.trimEnd(), offsets };
}

/**
 * Formats one unambiguous anchor in its suggested context.
 *
 * @param contents   Editable HTML fields in document order.
 * @param suggestion The accepted suggestion.
 * @return The updated field, or null if the anchor cannot be safely located.
 */
export function getLinkInsertion(
	contents: string[],
	suggestion: LinkSuggestion
): { index: number; html: string } | null {
	const anchor = normalizeText( suggestion.anchor_text ).text;
	const context = normalizeText( suggestion.context ).text;
	if ( ! anchor || ( context && ! context.includes( anchor ) ) ) {
		return null;
	}

	const values = contents.map( ( html ) => create( { html } ) );
	const texts = values.map( ( value ) => normalizeText( value.text ) );
	// A model may reorder context sentences. Prefer the complete context, then
	// use only exact sentences containing the anchor when it cannot be found.
	const contexts = texts.some( ( { text } ) => text.includes( context ) )
		? [ context ]
		: context
				.split( /(?<=[.!?])\s+/ )
				.filter( ( sentence ) => sentence.includes( anchor ) );

	let match: {
		index: number;
		value: ReturnType< typeof create >;
		start: number;
		end: number;
	} | null = null;

	for ( const [ index, value ] of values.entries() ) {
		const normalized = texts[ index ]!;
		let start = normalized.text.indexOf( anchor );

		while ( start !== -1 ) {
			const matchesContext =
				! context ||
				contexts.some( ( sentence ) => {
					const contextStart = normalized.text.lastIndexOf(
						sentence,
						start
					);
					return (
						contextStart !== -1 &&
						contextStart + sentence.length >= start + anchor.length
					);
				} );

			if ( matchesContext ) {
				// More than one matching occurrence is unsafe, even across blocks.
				if ( match ) {
					return null;
				}
				match = {
					index,
					value,
					start: normalized.offsets[ start ]!,
					end: normalized.offsets[ start + anchor.length - 1 ]! + 1,
				};
			}
			start = normalized.text.indexOf( anchor, start + 1 );
		}
	}

	if ( ! match ) {
		return null;
	}

	const { index, value, start, end } = match;
	for ( let i = start; i < end; i++ ) {
		if (
			value.formats[ i ]?.some(
				( format ) => format.type === 'core/link' || format.type === 'a'
			)
		) {
			return null;
		}
	}

	return {
		index,
		html: toHTMLString( {
			value: applyFormat(
				value,
				{ type: 'core/link', attributes: { url: suggestion.url } },
				start,
				end
			),
		} ),
	};
}
