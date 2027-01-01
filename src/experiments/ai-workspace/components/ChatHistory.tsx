/**
 * The list of a person's stored chats, with the controls that manage them.
 */

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	__experimentalConfirmDialog as ConfirmDialog, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { moreVertical, plus as plusIcon } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { toChatList, toChatTotal } from '../utils/chat';
import { restFetch } from '../utils/rest';
import type { ChatSummary, RestData } from '../types';

/**
 * How the list is currently behaving.
 */
type ListState = 'loading' | 'ready' | 'error';

/**
 * Chats per request, the most the route allows.
 */
const PER_PAGE = 50;

/**
 * One request to the conversations route, never throwing.
 *
 * @param rest   The REST transport data.
 * @param path   The path under the conversations route.
 * @param method The HTTP method.
 * @param body   Optional JSON body.
 * @param query  Optional query arguments.
 * @return Whether it succeeded, and the decoded payload.
 */
async function request(
	rest: RestData,
	path: string,
	method: string,
	body?: Record< string, unknown >,
	query?: Record< string, unknown >
): Promise< { ok: boolean; payload: unknown } > {
	// The REST root may already carry a query string (`?rest_route=`).
	const url = addQueryArgs(
		rest.root + ( rest.routes[ 'conversations' ] ?? '' ) + path, // eslint-disable-line dot-notation
		query ?? {}
	);

	try {
		const response = await restFetch( url, {
			method,
			headers: {
				'Content-Type': 'application/json',
			},
			...( undefined === body ? {} : { body: JSON.stringify( body ) } ),
		} );

		let payload: unknown = null;

		try {
			payload = await response.json();
		} catch {
			payload = null;
		}

		return { ok: response.ok, payload };
	} catch {
		return { ok: false, payload: null };
	}
}

/**
 * Renders one chat row, which becomes a name field while it is renamed.
 *
 * @param props           Component props.
 * @param props.chat      The chat.
 * @param props.isCurrent Whether it is the chat on screen.
 * @param props.onOpen    Opens the chat.
 * @param props.onRename  Saves a new name.
 * @param props.onArchive Archives or restores the chat.
 * @param props.onDelete  Asks to delete the chat.
 * @return The row.
 */
function ChatRow( {
	chat,
	isCurrent,
	onOpen,
	onRename,
	onArchive,
	onDelete,
}: {
	chat: ChatSummary;
	isCurrent: boolean;
	onOpen: () => void;
	onRename: ( name: string ) => void;
	onArchive: () => void;
	onDelete: () => void;
} ) {
	const [ renaming, setRenaming ] = useState( false );
	const [ name, setName ] = useState( chat.name );
	const field = useRef< HTMLInputElement | null >( null );
	const shouldFocusOpenButton = useRef( false );

	const focusOpenButton = ( node: HTMLButtonElement | null ): void => {
		if ( shouldFocusOpenButton.current && node ) {
			shouldFocusOpenButton.current = false;
			node.focus();
		}
	};

	useEffect( () => {
		if ( renaming ) {
			field.current?.focus();
			field.current?.select();
		}
	}, [ renaming ] );

	// An empty name keeps the old one rather than being sent to be refused.
	const finish = ( save: boolean ): void => {
		setRenaming( false );

		const trimmed = name.trim();

		if ( save && '' !== trimmed && trimmed !== chat.name ) {
			onRename( trimmed );
			return;
		}

		setName( chat.name );
	};

	if ( renaming ) {
		return (
			<li className="ai-workspace__history-row">
				<TextControl
					__next40pxDefaultSize
					ref={ field }
					label={ __( 'Space name', 'ai' ) }
					hideLabelFromVision
					value={ name }
					onChange={ setName }
					onBlur={ () => finish( true ) }
					onKeyDown={ ( event: React.KeyboardEvent ) => {
						if ( 'Enter' === event.key ) {
							event.preventDefault();
							shouldFocusOpenButton.current = true;
							finish( true );
						}

						if ( 'Escape' === event.key ) {
							event.preventDefault();
							event.stopPropagation();
							shouldFocusOpenButton.current = true;
							finish( false );
						}
					} }
				/>
			</li>
		);
	}

	return (
		<li className="ai-workspace__history-row" data-chat-id={ chat.id }>
			<Button
				__next40pxDefaultSize
				ref={ focusOpenButton }
				className="ai-workspace__history-open"
				variant="tertiary"
				isPressed={ isCurrent }
				aria-current={ isCurrent ? 'true' : undefined }
				onClick={ onOpen }
			>
				{ chat.name }
			</Button>
			<DropdownMenu
				icon={ moreVertical }
				label={ sprintf(
					/* translators: %s: the chat's name. */
					__( 'Actions for “%s”', 'ai' ),
					chat.name
				) }
				toggleProps={ { size: 'small' } }
			>
				{ ( { onClose } ) => (
					<MenuGroup>
						{ ! chat.archived && (
							<MenuItem
								onClick={ () => {
									onClose();
									setName( chat.name );
									setRenaming( true );
								} }
							>
								{ __( 'Rename', 'ai' ) }
							</MenuItem>
						) }
						<MenuItem
							onClick={ () => {
								onClose();
								onArchive();
							} }
						>
							{ chat.archived
								? __( 'Restore', 'ai' )
								: __( 'Archive', 'ai' ) }
						</MenuItem>
						<MenuItem
							isDestructive
							onClick={ () => {
								onClose();
								onDelete();
							} }
						>
							{ __( 'Delete', 'ai' ) }
						</MenuItem>
					</MenuGroup>
				) }
			</DropdownMenu>
		</li>
	);
}

/**
 * Renders the history panel; changes apply to the list only after the server confirms them.
 *
 * @param props            Component props.
 * @param props.rest       The REST transport data.
 * @param props.currentId  The chat on screen, or an empty string.
 * @param props.refreshKey Changes whenever the list may be out of date.
 * @param props.onOpen     Opens a chat.
 * @param props.onNew      Starts a new chat.
 * @param props.onRemoved  Called with a chat's ID once it is deleted.
 * @return The panel contents.
 */
export default function ChatHistory( {
	rest,
	currentId,
	refreshKey,
	onOpen,
	onNew,
	onRemoved,
}: {
	rest: RestData;
	currentId: string;
	refreshKey: number;
	onOpen: ( id: string ) => void;
	onNew: () => void;
	onRemoved: ( id: string ) => void;
} ) {
	const [ archived, setArchived ] = useState( false );
	const [ chats, setChats ] = useState< ChatSummary[] >( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ isLoadingMore, setIsLoadingMore ] = useState( false );
	const [ state, setState ] = useState< ListState >( 'loading' );
	const [ notice, setNotice ] = useState( '' );
	const [ deleting, setDeleting ] = useState< ChatSummary | null >( null );
	const [ attempt, setAttempt ] = useState( 0 );
	// The row to focus once rows are removed or added; null focuses "New space".
	const [ focusAfter, setFocusAfter ] = useState< string | null | undefined >(
		undefined
	);
	const listRef = useRef< HTMLUListElement | null >( null );
	const newSpace = useRef< HTMLButtonElement | null >( null );
	// Counts list loads, so a "Load more" answer for a replaced list is dropped.
	const loads = useRef( 0 );
	const hasMore = chats.length < total;

	// The removed row or "Load more" held focus, so move it to a neighbour or the first added row.
	useEffect( () => {
		if ( undefined === focusAfter ) {
			return;
		}

		const target =
			null === focusAfter
				? null
				: listRef.current?.querySelector< HTMLButtonElement >(
						`[data-chat-id="${ CSS.escape(
							focusAfter
						) }"] .ai-workspace__history-open`
					);

		( target ?? newSpace.current )?.focus();
		setFocusAfter( undefined );
	}, [ chats, focusAfter ] );

	/**
	 * Takes a chat out of the list and moves focus to the row that takes its place.
	 *
	 * @param chat    The chat leaving the list.
	 * @param message What to announce.
	 */
	const dropChat = useCallback(
		( chat: ChatSummary, message: string ): void => {
			const index = chats.findIndex( ( item ) => item.id === chat.id );
			const neighbour = chats[ index + 1 ] ?? chats[ index - 1 ] ?? null;

			setChats( ( current ) =>
				current.filter( ( item ) => item.id !== chat.id )
			);
			setTotal( ( current ) => current - 1 );
			setFocusAfter( neighbour ? neighbour.id : null );
			speak( message );
		},
		[ chats ]
	);

	useEffect( () => {
		let cancelled = false;
		loads.current++;

		setState( ( current ) =>
			'ready' === current ? current : 'loading'
		);

		void ( async () => {
			const { ok, payload } = await request( rest, '', 'GET', undefined, {
				archived: archived ? 1 : 0,
				per_page: PER_PAGE,
			} );

			if ( cancelled ) {
				return;
			}

			const list = ok ? toChatList( payload ) : null;

			if ( ! list ) {
				setState( 'error' );
				return;
			}

			setChats( list );
			setTotal( toChatTotal( payload ) );
			setState( 'ready' );
		} )();

		return () => {
			cancelled = true;
		};
	}, [ archived, attempt, refreshKey, rest ] );

	const loadMore = async (): Promise< void > => {
		const load = loads.current;

		setIsLoadingMore( true );

		const { ok, payload } = await request( rest, '', 'GET', undefined, {
			archived: archived ? 1 : 0,
			per_page: PER_PAGE,
			page: Math.floor( chats.length / PER_PAGE ) + 1,
		} );

		setIsLoadingMore( false );

		if ( load !== loads.current ) {
			return;
		}

		const list = ok ? toChatList( payload ) : null;

		if ( ! list ) {
			setNotice( __( 'More spaces could not be loaded.', 'ai' ) );
			return;
		}

		// Removing a chat shifts the pages, so some of these may be listed already.
		const added = list.filter(
			( chat ) => ! chats.some( ( item ) => item.id === chat.id )
		);

		setNotice( '' );
		setChats( ( current ) => [ ...current, ...added ] );
		setTotal( toChatTotal( payload ) );

		if ( added[ 0 ] ) {
			setFocusAfter( added[ 0 ].id );
		} else {
			// The list changed elsewhere, such as in another tab, so reload it.
			setFocusAfter( null );
			setAttempt( ( count ) => count + 1 );
		}
	};

	const rename = useCallback(
		async ( chat: ChatSummary, name: string ): Promise< void > => {
			const { ok, payload } = await request(
				rest,
				'/' + chat.id,
				'POST',
				{
					name,
				}
			);
			const saved =
				ok && payload && typeof payload === 'object'
					? ( payload as Record< string, unknown > )[ 'name' ] // eslint-disable-line dot-notation
					: null;

			if ( typeof saved !== 'string' ) {
				setNotice( __( 'The space could not be renamed.', 'ai' ) );
				return;
			}

			setNotice( '' );
			setChats( ( current ) =>
				current.map( ( item ) =>
					item.id === chat.id ? { ...item, name: saved } : item
				)
			);
		},
		[ rest ]
	);

	const archive = useCallback(
		async ( chat: ChatSummary ): Promise< void > => {
			const { ok } = await request( rest, '/' + chat.id, 'POST', {
				archived: ! chat.archived,
			} );

			if ( ! ok ) {
				setNotice(
					chat.archived
						? __( 'The space could not be restored.', 'ai' )
						: __( 'The space could not be archived.', 'ai' )
				);
				return;
			}

			setNotice( '' );
			// It now belongs to the other list.
			dropChat(
				chat,
				chat.archived
					? __( 'Space restored.', 'ai' )
					: __( 'Space archived.', 'ai' )
			);
		},
		[ dropChat, rest ]
	);

	const remove = useCallback(
		async ( chat: ChatSummary ): Promise< void > => {
			const { ok } = await request( rest, '/' + chat.id, 'DELETE' );

			if ( ! ok ) {
				setNotice( __( 'The space could not be deleted.', 'ai' ) );
				return;
			}

			setNotice( '' );
			dropChat( chat, __( 'Space deleted.', 'ai' ) );
			onRemoved( chat.id );
		},
		[ dropChat, onRemoved, rest ]
	);

	let body: React.ReactNode;

	if ( 'loading' === state ) {
		body = (
			<p className="ai-workspace__history-state">
				<Spinner />
				{ __( 'Loading spaces…', 'ai' ) }
			</p>
		);
	} else if ( 'error' === state ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				<p>{ __( 'Your spaces could not be loaded.', 'ai' ) }</p>
				<Button
					variant="secondary"
					size="compact"
					onClick={ () => setAttempt( ( count ) => count + 1 ) }
				>
					{ __( 'Retry', 'ai' ) }
				</Button>
			</Notice>
		);
	} else if ( 0 === chats.length && ! hasMore ) {
		body = (
			<p className="ai-workspace__history-state">
				{ archived
					? __( 'No archived spaces.', 'ai' )
					: __( 'No spaces yet.', 'ai' ) }
			</p>
		);
	} else {
		body = (
			<ul className="ai-workspace__history-list" ref={ listRef }>
				{ chats.map( ( chat ) => (
					<ChatRow
						key={ chat.id }
						chat={ chat }
						isCurrent={ chat.id === currentId }
						onOpen={ () => onOpen( chat.id ) }
						onRename={ ( name ) => {
							void rename( chat, name );
						} }
						onArchive={ () => {
							void archive( chat );
						} }
						onDelete={ () => setDeleting( chat ) }
					/>
				) ) }
			</ul>
		);
	}

	return (
		<>
			<div className="ai-workspace__history-actions">
				<Button
					__next40pxDefaultSize
					ref={ newSpace }
					variant="secondary"
					icon={ plusIcon }
					onClick={ onNew }
				>
					{ __( 'New space', 'ai' ) }
				</Button>
				<Button
					size="compact"
					variant="tertiary"
					isPressed={ archived }
					aria-pressed={ archived }
					onClick={ () => setArchived( ( current ) => ! current ) }
				>
					{ __( 'Archived', 'ai' ) }
				</Button>
			</div>

			{ '' !== notice && (
				<Notice status="error" onRemove={ () => setNotice( '' ) }>
					{ notice }
				</Notice>
			) }

			{ body }

			{ 'ready' === state && hasMore && (
				<div className="ai-workspace__history-actions">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isBusy={ isLoadingMore }
						disabled={ isLoadingMore }
						accessibleWhenDisabled
						onClick={ () => {
							void loadMore();
						} }
					>
						{ __( 'Load more spaces', 'ai' ) }
					</Button>
				</div>
			) }

			<ConfirmDialog
				isOpen={ null !== deleting }
				confirmButtonText={ __( 'Delete', 'ai' ) }
				onConfirm={ () => {
					const chat = deleting;
					setDeleting( null );

					if ( chat ) {
						void remove( chat );
					}
				} }
				onCancel={ () => setDeleting( null ) }
			>
				{ sprintf(
					/* translators: %s: the chat's name. */
					__( 'Delete “%s” for good? This cannot be undone.', 'ai' ),
					deleting?.name ?? ''
				) }
			</ConfirmDialog>
		</>
	);
}
