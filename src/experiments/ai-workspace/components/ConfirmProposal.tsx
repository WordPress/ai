/**
 * The confirmation surface for a stored AI Workspace write proposal.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	ExternalLink,
	CheckboxControl,
	Notice,
	Spinner,
	VisuallyHidden,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { external } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { RenderedHtml } from './Markdown';
import ProposedChange from './ProposedChange';
import {
	readFollowUp,
	toEditError,
	toErrorExecution,
	toProposal,
	toProposalExecution,
} from '../utils/proposal';
import { notInContextMessage } from '../utils/context';
import {
	applyLabel,
	bulkSelectable,
	canOpen,
	changeLabel,
	createLabel,
	createdLabel,
	initialSelection,
	isUpdate,
	isUpdateExecution,
	listLink,
	openChangeLabel,
	openLabel,
	reviewLabel,
	templateNotice,
	updateOutcomeLabel,
	updatedLabel,
} from '../utils/proposal-card';
import { restFetch } from '../utils/rest';
import type {
	Proposal,
	ProposalExecution,
	ProposalItemOutcome,
	RestData,
} from '../types';

/**
 * How the confirmation is currently behaving; `waiting` means another window is writing.
 */
type ConfirmState =
	'loading' | 'ready' | 'working' | 'waiting' | 'done' | 'error';

/**
 * Poll interval, in milliseconds, while another window writes the proposal.
 */
const WAIT_INTERVAL = 1000;

/**
 * Returns the stored outcome of a proposal whose approval has finished.
 *
 * @param proposal The proposal as read back from the server.
 * @return The outcome, or null while nothing is settled.
 */
function settledOutcome( proposal: Proposal ): ProposalExecution | null {
	if ( 'executed' !== proposal.status && 'failed' !== proposal.status ) {
		return null;
	}

	return proposal.results;
}

/**
 * Names an outcome other than "created" for the person reading it.
 *
 * @param outcome The server's outcome code.
 * @return The label.
 */
function outcomeLabel( outcome: string ): string {
	switch ( outcome ) {
		case 'failed':
			return __( 'Not created', 'ai' );
		case 'denied':
			return __( 'Not created: you no longer have permission', 'ai' );
		case 'duplicate':
			return __( 'Already created earlier', 'ai' );
		case 'deselected':
			return __( 'Not selected', 'ai' );
		default:
			return outcome;
	}
}

/**
 * Renders one outcome row per item.
 *
 * @param props       Component props.
 * @param props.items The outcomes to list.
 * @return The rows.
 */
function OutcomeRows( { items }: { items: ProposalItemOutcome[] } ) {
	return (
		<ul className="ai-workspace__proposal-outcomes">
			{ items.map( ( item ) => (
				<li key={ item.key } className="ai-workspace__proposal-outcome">
					<span className="ai-workspace__proposal-outcome-text">
						<strong>{ item.title }</strong>
						{ 'created' !== item.outcome && (
							<span className="ai-workspace__proposal-outcome-reason">
								{ outcomeLabel( item.outcome ) }
								{ '' !== item.error_message &&
									': ' + item.error_message }
							</span>
						) }
					</span>
					{ canOpen( item ) && (
						<Button
							size="compact"
							variant="secondary"
							href={ item.edit_link }
							target="_blank"
							rel="noreferrer noopener"
							icon={ external }
							iconPosition="right"
							label={ sprintf(
								/* translators: %s: the item's title. */
								__( 'Open “%s” (opens in a new tab)', 'ai' ),
								item.title
							) }
							showTooltip={ false }
						>
							{ __( 'Open', 'ai' ) }
						</Button>
					) }
				</li>
			) ) }
		</ul>
	);
}

/**
 * Renders what an update changed, one row per change.
 *
 * @param props             Component props.
 * @param props.execution   The execution result.
 * @param props.interrupted True when the approval stopped part way.
 * @return The outcome.
 */
function UpdateOutcomes( {
	execution,
	interrupted,
}: {
	execution: ProposalExecution;
	interrupted: boolean;
} ) {
	const heading = updatedLabel( execution.items );

	return (
		<section className="ai-workspace__proposal" aria-label={ heading }>
			<h3 className="ai-workspace__proposal-title">{ heading }</h3>
			{ interrupted && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This approval stopped before it finished. These are the changes it got to; nothing else was changed.',
						'ai'
					) }
				</Notice>
			) }
			<ul className="ai-workspace__proposal-outcomes">
				{ execution.items.map( ( item ) => (
					<li
						key={ item.key }
						className="ai-workspace__proposal-outcome"
					>
						<span className="ai-workspace__proposal-outcome-text">
							<strong>{ changeLabel( item ) }</strong>
							<span className="ai-workspace__proposal-outcome-reason">
								{ updateOutcomeLabel( item.outcome ) }
								{ 'failed' === item.outcome &&
									'' !== item.error_message &&
									': ' + item.error_message }
							</span>
							{ /* Content is reported by length only, so it shows nothing here. */ }
							{ ( 'updated' === item.outcome ||
								'unchanged' === item.outcome ) &&
								'' !== item.value && (
									<span className="ai-workspace__proposal-outcome-value">
										{ sprintf(
											/* translators: %s: the value the field now holds. */
											__( 'Now: %s', 'ai' ),
											item.value
										) }
									</span>
								) }
						</span>
						{ '' !== item.edit_link && (
							<Button
								size="compact"
								variant="secondary"
								href={ item.edit_link }
								target="_blank"
								rel="noreferrer noopener"
								icon={ external }
								iconPosition="right"
							>
								{ openChangeLabel( item ) }
								<VisuallyHidden as="span">
									{
										/* translators: accessibility text */
										__( '(opens in a new tab)', 'ai' )
									}
								</VisuallyHidden>
							</Button>
						) }
					</li>
				) ) }
			</ul>
		</section>
	);
}

/**
 * Renders what happened after approval, with the way into the result.
 *
 * @param props             Component props.
 * @param props.execution   The execution result.
 * @param props.interrupted True when the approval stopped part way.
 * @return The outcome.
 */
function Outcomes( {
	execution,
	interrupted = false,
}: {
	execution: ProposalExecution;
	interrupted?: boolean;
} ) {
	if ( execution.discarded ) {
		return (
			<section
				className="ai-workspace__proposal"
				aria-label={ __( 'Discarded', 'ai' ) }
			>
				<h3 className="ai-workspace__proposal-title">
					{ __( 'Discarded', 'ai' ) }
				</h3>
				<p className="ai-workspace__proposal-hint">
					{ __( 'Nothing was written.', 'ai' ) }
				</p>
			</section>
		);
	}

	if ( isUpdateExecution( execution ) ) {
		return (
			<UpdateOutcomes
				execution={ execution }
				interrupted={ interrupted }
			/>
		);
	}

	const created = execution.items.filter(
		( item ) => 'created' === item.outcome
	);
	const heading = createdLabel( created );
	const [ only ] = created;

	if ( 1 === created.length && only && canOpen( only ) ) {
		const others = execution.items.filter( ( item ) => item !== only );

		return (
			<section className="ai-workspace__proposal" aria-label={ heading }>
				<h3 className="ai-workspace__proposal-title">{ heading }</h3>
				<p className="ai-workspace__proposal-created">{ only.title }</p>
				<div className="ai-workspace__proposal-actions">
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ only.edit_link }
						target="_blank"
						rel="noreferrer noopener"
						icon={ external }
						iconPosition="right"
					>
						{ openLabel( only ) }
						<VisuallyHidden as="span">
							{
								/* translators: accessibility text */
								__( '(opens in a new tab)', 'ai' )
							}
						</VisuallyHidden>
					</Button>
				</div>
				{ others.length > 0 && <OutcomeRows items={ others } /> }
			</section>
		);
	}

	const openable = created.filter( canOpen );
	const list = openable.length > 1 ? listLink( openable ) : null;

	return (
		<section className="ai-workspace__proposal" aria-label={ heading }>
			<h3 className="ai-workspace__proposal-title">{ heading }</h3>
			<OutcomeRows items={ execution.items } />
			{ list && (
				<ExternalLink href={ list.url }>{ list.label }</ExternalLink>
			) }
		</section>
	);
}

/**
 * Renders the server's stored copy of a proposal and the controls that approve it.
 *
 * @param props                Component props.
 * @param props.proposalId     The proposal to confirm.
 * @param props.conversationId The conversation the proposal belongs to.
 * @param props.rest           The REST transport data.
 * @param props.onSettled      Called on approve/discard with whether to follow up.
 * @param props.stored         Outcome already reported into a reopened chat.
 * @return The confirmation surface.
 */
export default function ConfirmProposal( {
	proposalId,
	conversationId,
	rest,
	onSettled,
	stored,
}: {
	proposalId: string;
	conversationId: string;
	rest: RestData;
	onSettled: ( canFollowUp: boolean ) => void;
	stored?: ProposalExecution | undefined;
} ) {
	const [ proposal, setProposal ] = useState< Proposal | null >( null );
	const [ selected, setSelected ] = useState< string[] >( [] );
	const [ state, setState ] = useState< ConfirmState >(
		stored ? 'done' : 'loading'
	);
	const [ detail, setDetail ] = useState( '' );
	const [ execution, setExecution ] = useState< ProposalExecution | null >(
		stored ?? null
	);
	const [ interrupted, setInterrupted ] = useState( false );
	const [ edits, setEdits ] = useState< Record< string, string > >( {} );
	const [ editErrors, setEditErrors ] = useState< Record< string, string > >(
		{}
	);

	const { proposals } = rest.routes;
	const base = ( proposals ?? '' ) + '/' + proposalId;

	// Clearing the conversation can unmount this mid-request.
	const mounted = useRef( true );

	useEffect( () => {
		mounted.current = true;

		return () => {
			mounted.current = false;
		};
	}, [] );

	// Never rejects: an escaped rejection would strand the card on `loading` or `working`.
	const request = useCallback(
		async ( url: string, method: string, body?: string ) => {
			let response: Response;

			try {
				response = await restFetch( rest.root + url, {
					method,
					headers: {
						'Content-Type': 'application/json',
					},
					...( undefined === body ? {} : { body } ),
				} );
			} catch {
				return { ok: false, status: 0, payload: null, sent: false };
			}

			let payload: unknown = null;

			try {
				payload = await response.json();
			} catch {
				payload = null;
			}

			return {
				ok: response.ok,
				status: response.status,
				payload,
				sent: true,
			};
		},
		[ rest.root ]
	);

	// The waiting loop calls the latest `settle` without depending on itself.
	const settleRef = useRef< ( narrowed: Proposal ) => void >( () => {} );

	// Shows a stored outcome, or polls while another window writes it.
	const settle = useCallback(
		( narrowed: Proposal ): void => {
			const outcome = settledOutcome( narrowed );

			if ( outcome ) {
				setExecution( outcome );
				setInterrupted( 'failed' === narrowed.status );
				setState( 'done' );
				return;
			}

			if ( 'executing' !== narrowed.status ) {
				// The other window let go without writing; keep this person's selection.
				setProposal( narrowed );
				setSelected( ( current ) =>
					current.filter( ( key ) =>
						narrowed.items.some( ( item ) => item.key === key )
					)
				);
				setState( 'ready' );
				return;
			}

			setState( 'waiting' );

			window.setTimeout( () => {
				void ( async () => {
					if ( ! mounted.current ) {
						return;
					}

					const { ok, payload } = await request( base, 'GET' );

					if ( ! mounted.current ) {
						return;
					}

					const next = ok ? toProposal( payload ) : null;

					if ( ! next ) {
						setState( 'error' );
						setDetail(
							__(
								'This proposal is being applied in another window, and its outcome could not be read here. Reload the page to see it.',
								'ai'
							)
						);
						return;
					}

					settleRef.current( next );
				} )();
			}, WAIT_INTERVAL );
		},
		[ base, request ]
	);

	settleRef.current = settle;

	useEffect( () => {
		// A reopened chat already knows how this proposal ended.
		if ( stored ) {
			return;
		}

		let cancelled = false;

		void ( async () => {
			const { ok, payload, sent } = await request( base, 'GET' );

			if ( cancelled ) {
				return;
			}

			const narrowed = ok ? toProposal( payload ) : null;

			if ( ! narrowed ) {
				setState( 'error' );
				setDetail(
					sent
						? __(
								'This proposal is no longer available. Ask the assistant to propose it again.',
								'ai'
							)
						: __(
								'This proposal could not be loaded. Check your connection and reload the page.',
								'ai'
							)
				);
				return;
			}

			if ( 'pending' !== narrowed.status ) {
				settle( narrowed );
				return;
			}

			setProposal( narrowed );
			setSelected( initialSelection( narrowed ) );
			setState( 'ready' );
		} )();

		return () => {
			cancelled = true;
		};
	}, [ base, request, settle, stored ] );

	const editItem = useCallback(
		( key: string, value: string | null ): void => {
			setEdits( ( current ) => {
				const next = { ...current };

				if ( null === value ) {
					delete next[ key ];
				} else {
					next[ key ] = value;
				}

				return next;
			} );
			setEditErrors( ( current ) => {
				const next = { ...current };
				delete next[ key ];

				return next;
			} );
		},
		[]
	);

	const toggle = useCallback( ( key: string, isChecked: boolean ): void => {
		setSelected( ( current ) =>
			isChecked
				? [ ...current, key ]
				: current.filter( ( item ) => item !== key )
		);
	}, [] );

	const approve = useCallback( async (): Promise< void > => {
		setState( 'working' );

		const updating = proposal ? isUpdate( proposal ) : false;

		// Only an edit that changes a selected item's value is sent.
		const changed: Record< string, { value: string } > = {};

		proposal?.items.forEach( ( item ) => {
			const edit = edits[ item.key ];

			if (
				undefined !== edit &&
				edit !== item.value &&
				selected.includes( item.key )
			) {
				changed[ item.key ] = { value: edit };
			}
		} );

		const { ok, status, payload, sent } = await request(
			base + '/execute',
			'POST',
			JSON.stringify( {
				conversation_id: conversationId,
				selected,
				...( Object.keys( changed ).length > 0
					? { edits: changed }
					: {} ),
			} )
		);

		if ( ! mounted.current ) {
			return;
		}

		// A refused edit leaves the proposal as it was, so the card stays open.
		const refused = 400 === status ? toEditError( payload ) : null;

		if ( refused && undefined !== edits[ refused.key ] ) {
			setEditErrors( { [ refused.key ]: refused.message } );
			setState( 'ready' );
			return;
		}

		const narrowed = ok ? toProposalExecution( payload ) : null;

		// Only a 4xx is known to have written nothing; anything else may follow a write.
		if ( ! narrowed && ! ( sent && status >= 400 && status < 500 ) ) {
			const current = await request( base, 'GET' );

			if ( ! mounted.current ) {
				return;
			}

			const reread = current.ok ? toProposal( current.payload ) : null;

			if ( ! reread ) {
				setState( 'error' );
				setDetail(
					updating
						? __(
								'The outcome could not be confirmed. Reload the page to see what was changed.',
								'ai'
							)
						: __(
								'The outcome could not be confirmed. Reload the page to see what was created.',
								'ai'
							)
				);
				return;
			}

			if ( 'pending' !== reread.status ) {
				settle( reread );

				// A write that stopped part way still told the assistant what it did.
				const partial = toErrorExecution( payload );

				if ( partial?.follow_up ) {
					onSettled( true );
				}
				return;
			}
		}

		const removed =
			! narrowed && 409 === status ? notInContextMessage( payload ) : '';

		if ( '' !== removed ) {
			setState( 'error' );
			setDetail( removed );
			return;
		}

		if ( ! narrowed ) {
			setState( 'error' );

			if ( updating ) {
				setDetail(
					sent
						? __(
								'Nothing was changed. The request was refused.',
								'ai'
							)
						: __(
								'The request could not be sent, so nothing was changed. Ask the assistant to propose this again.',
								'ai'
							)
				);
				return;
			}

			setDetail(
				sent
					? __(
							'Nothing was created. The request was refused.',
							'ai'
						)
					: __(
							'The request could not be sent, so nothing was created. Ask the assistant to propose this again.',
							'ai'
						)
			);
			return;
		}

		// No follow-up means another window already approved it; read its outcome.
		if ( ! narrowed.follow_up ) {
			const current = await request( base, 'GET' );

			if ( ! mounted.current ) {
				return;
			}

			const reread = current.ok ? toProposal( current.payload ) : null;

			// Still pending: another window holds the approval but has not started writing.
			if ( reread ) {
				settle(
					'pending' === reread.status
						? { ...reread, status: 'executing' }
						: reread
				);
				return;
			}
		}

		setExecution( narrowed );
		setState( 'done' );
		onSettled( narrowed.follow_up );
	}, [
		base,
		conversationId,
		edits,
		onSettled,
		proposal,
		request,
		selected,
		settle,
	] );

	const decline = useCallback( async (): Promise< void > => {
		setState( 'working' );

		const { ok, payload } = await request( base, 'DELETE' );

		if ( ! mounted.current ) {
			return;
		}

		// A discard is refused once an approval started elsewhere; show that outcome.
		if ( ! ok ) {
			const current = await request( base, 'GET' );

			if ( ! mounted.current ) {
				return;
			}

			const reread = current.ok ? toProposal( current.payload ) : null;

			if ( reread && 'pending' !== reread.status ) {
				settle( reread );
				return;
			}
		}

		setProposal( null );
		setState( 'error' );
		// A failed delete leaves the proposal stored, so don't claim it was discarded.
		const updating = proposal ? isUpdate( proposal ) : false;

		if ( updating ) {
			setDetail(
				ok
					? __( 'Discarded. Nothing was changed.', 'ai' )
					: __(
							'This proposal could not be discarded, so it is still stored. Nothing was changed.',
							'ai'
						)
			);
		} else {
			setDetail(
				ok
					? __( 'Discarded. Nothing was created.', 'ai' )
					: __(
							'This proposal could not be discarded, so it is still stored. Nothing was created.',
							'ai'
						)
			);
		}

		if ( ok ) {
			onSettled( readFollowUp( payload ) );
		}
	}, [ base, onSettled, proposal, request, settle ] );

	if ( 'loading' === state ) {
		return (
			<p>
				<Spinner />
				{ __( 'Loading what the assistant proposes to write…', 'ai' ) }
			</p>
		);
	}

	if ( 'error' === state ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ detail }
			</Notice>
		);
	}

	if ( 'waiting' === state ) {
		return (
			<p className="ai-workspace__progress" role="status">
				<Spinner />
				{ __( 'Applying in another window…', 'ai' ) }
			</p>
		);
	}

	if ( 'done' === state && execution ) {
		return <Outcomes execution={ execution } interrupted={ interrupted } />;
	}

	if ( ! proposal ) {
		return null;
	}

	if ( isUpdate( proposal ) ) {
		const heading = reviewLabel( proposal.items.length );

		return (
			<section className="ai-workspace__proposal" aria-label={ heading }>
				<h3 className="ai-workspace__proposal-title">{ heading }</h3>
				<p className="ai-workspace__proposal-hint">
					{ __(
						'Check each change against what is there now. Edit a new value if you like, then apply.',
						'ai'
					) }
				</p>

				{ proposal.items.map( ( item ) => (
					<ProposedChange
						key={ item.key }
						item={ item }
						isSelected={ selected.includes( item.key ) }
						onSelect={ toggle }
						edit={ edits[ item.key ] ?? null }
						onEdit={ editItem }
						error={ editErrors[ item.key ] ?? '' }
						disabled={ 'working' === state }
					/>
				) ) }

				<div className="ai-workspace__proposal-actions">
					<Button
						__next40pxDefaultSize
						variant="primary"
						disabled={
							0 === selected.length || 'working' === state
						}
						accessibleWhenDisabled
						isBusy={ 'working' === state }
						onClick={ () => {
							void approve();
						} }
					>
						{ applyLabel( selected.length ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ 'working' === state }
						onClick={ () => {
							void decline();
						} }
					>
						{ __( 'Discard', 'ai' ) }
					</Button>
				</div>
			</section>
		);
	}

	if ( 'template' === proposal.kind ) {
		const [ template ] = proposal.items;

		if ( ! template ) {
			return null;
		}

		const heading = sprintf(
			/* translators: %s: the template's title. */
			__( 'Create template: %s', 'ai' ),
			template.title
		);

		return (
			<section className="ai-workspace__proposal" aria-label={ heading }>
				<h3 className="ai-workspace__proposal-title">{ heading }</h3>
				<p className="ai-workspace__proposal-hint">
					{ sprintf(
						/* translators: 1: the template slug, 2: the theme name. */
						__( 'Template %1$s, for the theme %2$s.', 'ai' ),
						template.slug,
						template.theme
					) }
				</p>
				<p className="ai-workspace__proposal-value">
					{ templateNotice( template ) }
				</p>
				{ /* Shown open, not behind a toggle: this markup goes live as it is. */ }
				<div className="ai-workspace__code ai-workspace__proposal-code">
					<pre>
						<code>{ template.content }</code>
					</pre>
				</div>
				<div className="ai-workspace__proposal-actions">
					<Button
						__next40pxDefaultSize
						variant="primary"
						// Nothing is selected once the proposal is no longer pending.
						disabled={
							0 === selected.length || 'working' === state
						}
						accessibleWhenDisabled
						isBusy={ 'working' === state }
						onClick={ () => {
							void approve();
						} }
					>
						{ __( 'Create template', 'ai' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						disabled={ 'working' === state }
						onClick={ () => {
							void decline();
						} }
					>
						{ __( 'Discard', 'ai' ) }
					</Button>
				</div>
			</section>
		);
	}

	const title = createLabel( proposal.items, proposal.items.length );
	const chosen = proposal.items.filter( ( item ) =>
		selected.includes( item.key )
	);
	const bulk = bulkSelectable( proposal );
	const bulkChosen = bulk.filter( ( key ) => selected.includes( key ) );
	// Some items would be published or made private; "Select all" skips them.
	const bulkSkips = bulk.length > 0 && bulk.length < proposal.items.length;

	return (
		<section className="ai-workspace__proposal" aria-label={ title }>
			<h3 className="ai-workspace__proposal-title">{ title }</h3>
			<p className="ai-workspace__proposal-hint">
				{ 1 === proposal.items.length
					? __( 'Check it over, then create it.', 'ai' )
					: __( 'Check the ones you want.', 'ai' ) }
			</p>

			{ proposal.items.map( ( item ) => (
				<div key={ item.key } className="ai-workspace__proposal-item">
					<CheckboxControl
						__nextHasNoMarginBottom
						checked={ selected.includes( item.key ) }
						disabled={ 'working' === state }
						onChange={ ( isChecked: boolean ) =>
							toggle( item.key, isChecked )
						}
						label={ item.title }
						help={ sprintf(
							/* translators: 1: post type, 2: post status. */
							__( '%1$s — will be saved as %2$s', 'ai' ),
							item.post_type,
							item.status
						) }
					/>
					{ '' !== item.excerpt && (
						<p className="ai-workspace__proposal-value">
							{ item.excerpt }
						</p>
					) }
					{ '' !== item.content && (
						<details className="ai-workspace__proposal-preview">
							<summary>{ __( 'Preview', 'ai' ) }</summary>
							<RenderedHtml source={ item.content } />
						</details>
					) }
				</div>
			) ) }

			<div className="ai-workspace__proposal-actions">
				<Button
					__next40pxDefaultSize
					variant="primary"
					disabled={ 0 === selected.length || 'working' === state }
					accessibleWhenDisabled
					isBusy={ 'working' === state }
					onClick={ () => {
						void approve();
					} }
				>
					{ createLabel(
						// With nothing checked, still name what the card holds ("Create 0 drafts").
						chosen.length > 0 ? chosen : proposal.items,
						selected.length
					) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					disabled={ 'working' === state }
					onClick={ () => {
						void decline();
					} }
				>
					{ __( 'Discard', 'ai' ) }
				</Button>
				{ bulk.length > 0 && (
					<>
						<Button
							variant="link"
							isDestructive={ bulkChosen.length === bulk.length }
							disabled={ 'working' === state }
							onClick={ () =>
								setSelected( ( current ) =>
									bulkChosen.length === bulk.length
										? current.filter(
												( key ) =>
													! bulk.includes( key )
											)
										: [
												...current,
												...bulk.filter(
													( key ) =>
														! current.includes(
															key
														)
												),
											]
								)
							}
						>
							{ bulkChosen.length === bulk.length
								? __( 'Select none', 'ai' )
								: __( 'Select all', 'ai' ) }
						</Button>
						<span
							className="ai-workspace__proposal-hint"
							role="status"
							aria-atomic="true"
						>
							{ sprintf(
								/* translators: %d: number of selected proposal items. */
								_n(
									'%d item selected',
									'%d items selected',
									selected.length,
									'ai'
								),
								selected.length
							) }
						</span>
					</>
				) }
			</div>
			{ bulkSkips && (
				<p className="ai-workspace__proposal-hint">
					{ __(
						'Items that would be published or made private are not included. Check those one by one.',
						'ai'
					) }
				</p>
			) }
		</section>
	);
}
