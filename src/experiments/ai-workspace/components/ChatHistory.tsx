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
import { useInstanceId } from '@wordpress/compose';
import { dateI18n, getSettings, humanTimeDiff } from '@wordpress/date';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { moreVertical, plus as plusIcon } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { toChatList, toChatSummary } from '../utils/chat';
import { restFetch } from '../utils/rest';
import type { ChatSummary, RestData } from '../types';

/**
 * How the list is currently behaving.
 */
type ListState = 'loading' | 'ready' | 'error';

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
 * @param props.now       Current time for relative date labels, in milliseconds.
 * @param props.onOpen    Opens the chat.
 * @param props.onRename  Saves a new name.
 * @param props.onArchive Archives or restores the chat.
 * @param props.onDelete  Asks to delete the chat.
 * @return The row.
 */
function ChatRow( {
	chat,
	isCurrent,
	now,
	onOpen,
	onRename,
	onArchive,
	onDelete,
}: {
	chat: ChatSummary;
	isCurrent: boolean;
	now: number;
	onOpen: () => void;
	onRename: ( name: string ) => void;
	onArchive: () => void;
	onDelete: () => void;
} ) {
	const [ renaming, setRenaming ] = useState( false );
	const [ name, setName ] = useState( chat.name );
	const field = useRef< HTMLInputElement | null >( null );
	const shouldFocusOpenButton = useRef( false );
	const updatedId = useInstanceId( ChatRow, 'ai-workspace-space-updated' );
	const updated = new Date( chat.updated * 1000 );
	const hasUpdated = chat.updated > 0 && ! Number.isNaN( updated.getTime() );
	const { formats } = getSettings();
	const fullDate = hasUpdated
		? dateI18n( `${ formats.date } ${ formats.time }`, updated )
		: '';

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
			<div className="ai-workspace__history-details">
				<Button
					__next40pxDefaultSize
					ref={ focusOpenButton }
					className="ai-workspace__history-open"
					variant="tertiary"
					isPressed={ isCurrent }
					aria-current={ isCurrent ? 'true' : undefined }
					aria-label={ chat.name }
					aria-describedby={ hasUpdated ? updatedId : undefined }
					onClick={ onOpen }
				>
					<span className="ai-workspace__history-name">
						{ chat.name }
					</span>
					{ hasUpdated && (
						<time
							id={ updatedId }
							className="ai-workspace__history-updated"
							dateTime={ updated.toISOString() }
							title={ fullDate }
							aria-label={ sprintf(
								/* translators: %s: Full date and time when the Space was last updated. */
								__( 'Last updated %s', 'ai' ),
								fullDate
							) }
						>
							{ sprintf(
								/* translators: %s: Relative time, such as "2 hours ago". */
								__( 'Last updated %s', 'ai' ),
								humanTimeDiff( updated, now )
							) }
						</time>
					) }
				</Button>
			</div>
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
	const [ state, setState ] = useState< ListState >( 'loading' );
	const [ notice, setNotice ] = useState( '' );
	const [ deleting, setDeleting ] = useState< ChatSummary | null >( null );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ now, setNow ] = useState( Date.now );

	useEffect( () => {
		const interval = setInterval( () => setNow( Date.now() ), 60000 );
		return () => clearInterval( interval );
	}, [] );
	// The row to focus once a removed row is gone; null focuses "New space".
	const [ focusAfter, setFocusAfter ] = useState< string | null | undefined >(
		undefined
	);
	const listRef = useRef< HTMLUListElement | null >( null );
	const newSpace = useRef< HTMLButtonElement | null >( null );

	// The removed row held focus (its menu, or the dialog returning to it), so move it to a neighbour.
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
			setFocusAfter( neighbour ? neighbour.id : null );
			speak( message );
		},
		[ chats ]
	);

	useEffect( () => {
		let cancelled = false;

		setState( ( current ) =>
			'ready' === current ? current : 'loading'
		);

		void ( async () => {
			const { ok, payload } = await request( rest, '', 'GET', undefined, {
				archived: archived ? 1 : 0,
				per_page: 50,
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
			setState( 'ready' );
		} )();

		return () => {
			cancelled = true;
		};
	}, [ archived, attempt, refreshKey, rest ] );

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
			const saved = ok ? toChatSummary( payload ) : null;

			if ( ! saved ) {
				setNotice( __( 'The space could not be renamed.', 'ai' ) );
				return;
			}

			setNotice( '' );
			setChats( ( current ) =>
				current.map( ( item ) =>
					item.id === chat.id
						? { ...item, name: saved.name, updated: saved.updated }
						: item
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
	} else if ( 0 === chats.length ) {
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
						now={ now }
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
