/**
 * The posts added to the chat, shown as chips above the message.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { chipMeta } from '../utils/context';
import type { ContextPost } from '../types';

/**
 * Renders one chip.
 *
 * @param props          Component props.
 * @param props.post     The post.
 * @param props.dropped  Whether the post is no longer available.
 * @param props.onRemove Remove handler.
 * @return The rendered chip.
 */
function Chip( {
	post,
	dropped,
	onRemove,
}: {
	post: ContextPost;
	dropped: boolean;
	onRemove: () => void;
} ) {
	const title = '' !== post.title ? post.title : __( '(no title)', 'ai' );
	const meta = chipMeta( post );
	const name = (
		<span className="ai-workspace__chip-title">
			{ title }
			{ '' !== meta && (
				<span className="ai-workspace__chip-meta">
					{ ' ' }
					{ sprintf(
						/* translators: %s: the post's type and status, such as "post, draft". */
						__( '(%s)', 'ai' ),
						meta
					) }
				</span>
			) }
		</span>
	);

	return (
		<li
			className={
				'ai-workspace__chip' + ( dropped ? ' is-dropped' : '' )
			}
		>
			{ dropped ? <s>{ name }</s> : name }
			{ dropped && (
				<span className="ai-workspace__chip-reason">
					{ __( 'No longer available', 'ai' ) }
				</span>
			) }
			<Button
				size="small"
				icon={ closeSmall }
				label={ sprintf(
					/* translators: %s: the post's title. */
					__( 'Remove “%s”', 'ai' ),
					title
				) }
				description={ __(
					"Removing stops new reads; what's already in this chat stays.",
					'ai'
				) }
				onClick={ onRemove }
			/>
		</li>
	);
}

/**
 * Renders the chips; nothing when there are none.
 *
 * @param props          Component props.
 * @param props.context  The posts added to the chat.
 * @param props.dropped  Posts the last turn dropped, shown struck through.
 * @param props.onRemove Remove handler.
 * @param props.onEmpty  Called after the last chip is removed, to move focus.
 * @return The rendered chips.
 */
export default function ContextChips( {
	context,
	dropped,
	onRemove,
	onEmpty,
}: {
	context: ContextPost[];
	dropped: ContextPost[];
	onRemove: ( id: number ) => void;
	onEmpty: () => void;
} ) {
	const list = useRef< HTMLUListElement | null >( null );
	// Index of the chip whose remove button had focus, so focus stays in the row.
	const [ removedAt, setRemovedAt ] = useState< number | null >( null );
	const chips = [
		...context.map( ( post ) => ( { post, isDropped: false } ) ),
		...dropped.map( ( post ) => ( { post, isDropped: true } ) ),
	];

	useEffect( () => {
		if ( null === removedAt ) {
			return;
		}

		setRemovedAt( null );

		const buttons =
			list.current?.querySelectorAll< HTMLButtonElement >( 'button' );

		if ( ! buttons || 0 === buttons.length ) {
			onEmpty();
			return;
		}

		buttons[ Math.min( removedAt, buttons.length - 1 ) ]?.focus();
	}, [ onEmpty, removedAt ] );

	if ( 0 === chips.length ) {
		return null;
	}

	return (
		<ul
			ref={ list }
			className="ai-workspace__chips"
			aria-label={ __( 'Added posts', 'ai' ) }
		>
			{ chips.map( ( { post, isDropped }, index ) => (
				<Chip
					key={ ( isDropped ? 'dropped-' : '' ) + post.id }
					post={ post }
					dropped={ isDropped }
					onRemove={ () => {
						setRemovedAt( index );
						onRemove( post.id );
					} }
				/>
			) ) }
		</ul>
	);
}
