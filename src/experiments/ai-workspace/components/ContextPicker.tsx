/**
 * The Add context control: a search over the posts the assistant can read.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Dropdown,
	SearchControl,
	Spinner,
	Tooltip,
} from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import {
	MAX_CONTEXT_POSTS,
	chipMeta,
	isContextFull,
	toContextPosts,
} from '../utils/context';
import { restFetch } from '../utils/rest';
import type { ContextPost } from '../types';

/**
 * Renders the search and its results.
 *
 * @param props           Component props.
 * @param props.searchUrl The context search route.
 * @param props.context   The posts already added.
 * @param props.onAdd     Add handler.
 * @param props.onClose   Closes the dropdown.
 * @return The rendered search.
 */
function PickerSearch( {
	searchUrl,
	context,
	onAdd,
	onClose,
}: {
	searchUrl: string;
	context: ContextPost[];
	onAdd: ( post: ContextPost ) => void;
	onClose: () => void;
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ results, setResults ] = useState< ContextPost[] >( [] );
	const [ status, setStatus ] = useState< 'loading' | 'ready' | 'error' >(
		'loading'
	);
	const debouncedQuery = useDebounce( setQuery, 300 );

	useEffect( () => () => debouncedQuery.cancel(), [ debouncedQuery ] );

	useEffect( () => {
		const abort = new AbortController();

		setStatus( 'loading' );

		restFetch( addQueryArgs( searchUrl, { search: query } ), {
			signal: abort.signal,
		} )
			.then( async ( response ) => {
				if ( ! response.ok ) {
					throw new Error( 'search failed' );
				}

				setResults( toContextPosts( await response.json() ) );
				setStatus( 'ready' );
			} )
			.catch( () => {
				if ( ! abort.signal.aborted ) {
					setStatus( 'error' );
				}
			} );

		return () => abort.abort();
	}, [ query, searchUrl ] );

	const added = context.map( ( post ) => post.id );

	return (
		<div className="ai-workspace__picker">
			<SearchControl
				__nextHasNoMarginBottom
				label={ __( 'Search posts and pages', 'ai' ) }
				value={ search }
				onChange={ ( value: string ) => {
					setSearch( value );
					debouncedQuery( value.trim() );
				} }
			/>

			{ 'loading' === status && (
				<p className="ai-workspace__picker-status" role="status">
					<Spinner />
					{ __( 'Searching…', 'ai' ) }
				</p>
			) }

			{ 'error' === status && (
				<p className="ai-workspace__picker-status" role="status">
					{ __( 'Posts could not be loaded.', 'ai' ) }
				</p>
			) }

			{ 'ready' === status && 0 === results.length && (
				<p className="ai-workspace__picker-status" role="status">
					{ __( 'No posts found.', 'ai' ) }
				</p>
			) }

			{ 'ready' === status && results.length > 0 && (
				<ul
					className="ai-workspace__picker-results"
					aria-label={ __( 'Search results', 'ai' ) }
				>
					{ results.map( ( post ) => {
						const meta = chipMeta( post );

						return (
							<li key={ post.id }>
								<Button
									__next40pxDefaultSize
									className="ai-workspace__picker-result"
									variant="tertiary"
									disabled={ added.includes( post.id ) }
									accessibleWhenDisabled
									onClick={ () => {
										onAdd( post );
										onClose();
									} }
								>
									<span className="ai-workspace__chip-title">
										{ '' !== post.title
											? post.title
											: __( '(no title)', 'ai' ) }
									</span>
									{ '' !== meta && (
										<span className="ai-workspace__chip-meta">
											{ meta }
										</span>
									) }
								</Button>
							</li>
						);
					} ) }
				</ul>
			) }
		</div>
	);
}

/**
 * Renders the Add context button and its search.
 *
 * @param props           Component props.
 * @param props.searchUrl The context search route.
 * @param props.context   The posts already added.
 * @param props.onAdd     Add handler.
 * @param props.disabled  Whether the control is disabled.
 * @return The rendered control.
 */
export default function ContextPicker( {
	searchUrl,
	context,
	onAdd,
	disabled,
}: {
	searchUrl: string;
	context: ContextPost[];
	onAdd: ( post: ContextPost ) => void;
	disabled: boolean;
} ) {
	const full = isContextFull( context );
	const limit = sprintf(
		/* translators: %d: the most posts a chat can hold. */
		_n(
			'You can add up to %d post.',
			'You can add up to %d posts.',
			MAX_CONTEXT_POSTS,
			'ai'
		),
		MAX_CONTEXT_POSTS
	);

	return (
		<Dropdown
			className="ai-workspace__context-picker"
			popoverProps={ { placement: 'top-start' } }
			renderToggle={ ( { isOpen, onToggle } ) => {
				const toggle = (
					<Button
						size="compact"
						variant="tertiary"
						icon={ plus }
						aria-expanded={ isOpen }
						disabled={ disabled || full }
						accessibleWhenDisabled
						{ ...( full ? { description: limit } : {} ) }
						onClick={ onToggle }
					>
						{ __( 'Add context', 'ai' ) }
					</Button>
				);

				return full ? (
					<Tooltip text={ limit }>{ toggle }</Tooltip>
				) : (
					toggle
				);
			} }
			renderContent={ ( { onClose } ) => (
				<PickerSearch
					searchUrl={ searchUrl }
					context={ context }
					onAdd={ onAdd }
					onClose={ onClose }
				/>
			) }
		/>
	);
}
