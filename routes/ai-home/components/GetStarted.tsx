/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Button, ButtonLink, Link } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	COMPLETED_SETTING,
	HIDDEN_USER_META,
	buildUseCaseEdits,
	countChosenToolsOn,
	getAddedTryIds,
	getChosenFeatureIds,
	normalizeChosen,
} from '../onboarding';
import type { OnboardingData, TryPointer, UseCase } from '../onboarding';

type GuideStep = 'connect' | 'choose' | 'try' | 'done';

interface GetStartedProps {
	/** Guide data passed from PHP. */
	onboarding: OnboardingData;
	/** Whether any AI provider has credentials. */
	hasCredentials: boolean;
	/** Whether a connected provider can generate text. */
	hasValidCredentials: boolean;
	/** URL of the Connectors screen. */
	connectorsUrl: string;
	/** The saved use case and add-on IDs. */
	selected: string[];
	/** Whether the last step was finished or skipped. */
	completed: boolean;
	/** The number of Features and Experiments that are on. */
	enabledCount: number;
	/** The IDs of the Features and Experiments that are on. */
	enabledFeatureIds: string[];
	/** The IDs of the tools the guide turned on itself. */
	guideFeatureIds: string[];
	/** Saves settings edits. Resolves to whether the save succeeded. */
	onSave: (
		edits: Record< string, unknown >,
		options?: { message?: string }
	) => Promise< boolean >;
	/** Moves to the full list of settings below the guide. */
	onShowAllSettings: () => void;
	/** Shown above the guide while it is collapsed, such as the provider notice. */
	collapsedNotice?: React.ReactNode;
}

const STEPS: Array< { id: GuideStep; label: string } > = [
	{ id: 'connect', label: __( 'Connect', 'ai' ) },
	{ id: 'choose', label: __( 'Choose', 'ai' ) },
	{ id: 'try', label: __( 'Try it', 'ai' ) },
];

/**
 * Still copies of the sprites, as data URIs keyed by sprite URL.
 */
const stillSprites = new Map< string, string >();

const STILL_SPRITE_STYLES = '<style>*{animation:none!important}</style>';

/**
 * Returns the source to show for a sprite, swapping in a still copy when asked.
 *
 * The sprites animate with CSS inside the SVG, and a page cannot pause that
 * from outside an `<img>`. A still copy is the same SVG with its animations
 * switched off. The moving sprite shows until the copy is ready, and stays
 * if the sprite cannot be fetched.
 *
 * @param src     The sprite URL.
 * @param isStill Whether to show the sprite without motion.
 * @return The URL or data URI to use as the image source.
 */
function useSpriteSource( src: string, isStill: boolean ): string {
	const [ , setLoadedCount ] = useState( 0 );

	useEffect( () => {
		if ( ! isStill || ! src || stillSprites.has( src ) ) {
			return;
		}

		let isCurrent = true;

		window
			.fetch( src )
			.then( ( response ) =>
				response.ok
					? response.text()
					: Promise.reject( new Error( response.statusText ) )
			)
			.then( ( svg ) => {
				const end = svg.lastIndexOf( '</svg>' );
				if ( end === -1 ) {
					return;
				}

				stillSprites.set(
					src,
					'data:image/svg+xml,' +
						encodeURIComponent(
							svg.slice( 0, end ) +
								STILL_SPRITE_STYLES +
								svg.slice( end )
						)
				);

				if ( isCurrent ) {
					setLoadedCount( ( count ) => count + 1 );
				}
			} )
			.catch( () => {} );

		return () => {
			isCurrent = false;
		};
	}, [ src, isStill ] );

	return ( isStill && stillSprites.get( src ) ) || src;
}

/**
 * Renders a Wapuu sprite. The sprite is decorative, so it has no alt text.
 *
 * @param props         The component props.
 * @param props.sprites Sprite URLs by pose.
 * @param props.pose    The pose to show.
 * @param props.size    The rendered size in pixels.
 * @param props.isStill Whether to show the sprite without motion.
 * @return The sprite image, or null when the pose has no sprite.
 */
function Wapuu( {
	sprites,
	pose,
	size = 72,
	isStill = false,
}: {
	sprites: Record< string, string >;
	pose: string;
	size?: number;
	isStill?: boolean;
} ): React.JSX.Element | null {
	const src = useSpriteSource( sprites[ pose ] ?? '', isStill );
	if ( ! src ) {
		return null;
	}

	return (
		<img
			className="ai-get-started__wapuu"
			src={ src }
			alt=""
			width={ size }
			height={ size }
		/>
	);
}

function getToolCountLabel( count: number ): string {
	return sprintf(
		// translators: %d: Number of AI tools.
		_n( '%d tool', '%d tools', count, 'ai' ),
		count
	);
}

function getToolsOnLabel( count: number ): string {
	return sprintf(
		// translators: %d: Number of AI tools that are turned on.
		_n( '%d tool is on.', '%d tools are on.', count, 'ai' ),
		count
	);
}

/**
 * A secondary action, shown in the same underlined style as the page's links.
 *
 * It stays a button because it acts on the page instead of leaving it.
 *
 * @param props           The component props.
 * @param props.onClick   Called when the action is chosen.
 * @param props.disabled  Whether the action is unavailable, such as while saving.
 * @param props.buttonRef Ref to the button, for moving focus to it.
 * @param props.children  The action's label.
 * @return The action.
 */
function QuietAction( {
	onClick,
	disabled = false,
	buttonRef,
	children,
}: {
	onClick: () => void;
	disabled?: boolean;
	buttonRef?: React.Ref< HTMLButtonElement >;
	children: React.ReactNode;
} ): React.JSX.Element {
	return (
		<Link
			className="ai-get-started__link"
			render={
				<button
					ref={ buttonRef }
					type="button"
					disabled={ disabled }
					onClick={ onClick }
				/>
			}
		>
			{ children }
		</Link>
	);
}

/**
 * Shows the three steps and which one is current.
 *
 * @param props         The component props.
 * @param props.current The current step.
 * @return The step tracker.
 */
function StepTracker( { current }: { current: GuideStep } ): React.JSX.Element {
	const currentIndex =
		current === 'done'
			? STEPS.length
			: STEPS.findIndex( ( step ) => step.id === current );

	return (
		<ol className="ai-get-started__steps">
			{ STEPS.map( ( step, index ) => {
				let className = 'ai-get-started__step';
				let status = '';
				if ( index < currentIndex ) {
					className += ' is-done';
					status = __( 'Done', 'ai' );
				} else if ( index === currentIndex ) {
					className += ' is-current';
					status = __( 'Current step', 'ai' );
				}

				return (
					<li
						key={ step.id }
						className={ className }
						aria-current={
							index === currentIndex ? 'step' : undefined
						}
					>
						<span
							className="ai-get-started__step-number"
							aria-hidden="true"
						>
							{ index < currentIndex ? '✓' : index + 1 }
						</span>
						<span>{ step.label }</span>
						{ status && (
							<span className="screen-reader-text">
								{ status }
							</span>
						) }
					</li>
				);
			} ) }
		</ol>
	);
}

/**
 * One selectable use case, with its optional automatic add-on.
 *
 * @param props             The component props.
 * @param props.useCase     The use case.
 * @param props.sprites     Sprite URLs by pose.
 * @param props.chosen      The chosen use case and add-on IDs.
 * @param props.isSuggested Whether Wapuu suggests starting with this use case.
 * @param props.alreadyOn   How many of its tools were turned on outside the guide.
 * @param props.isDisabled  Whether choices are locked, such as while saving.
 * @param props.onToggle    Called with an ID and whether it is now chosen.
 * @return The use case card.
 */
function UseCaseCard( {
	useCase,
	sprites,
	chosen,
	isSuggested,
	alreadyOn,
	isDisabled,
	onToggle,
}: {
	useCase: UseCase;
	sprites: Record< string, string >;
	chosen: string[];
	isSuggested: boolean;
	alreadyOn: number;
	isDisabled: boolean;
	onToggle: ( id: string, isChosen: boolean ) => void;
} ): React.JSX.Element {
	const baseId = useId();
	const isChosen = chosen.includes( useCase.id );
	const isUnavailable = useCase.unsupported.length >= useCase.features.length;
	const addon = useCase.addon;

	const note =
		useCase.unsupported.length > 0
			? sprintf(
					// translators: %s: Comma-separated list of AI tool names.
					__( 'Needs another provider: %s', 'ai' ),
					useCase.unsupported.join( ', ' )
				)
			: '';

	// A tick shows what was chosen in the guide. Tools turned on elsewhere
	// are named here, so the card does not read as switched off.
	let alreadyOnNote = '';
	if ( alreadyOn >= useCase.features.length ) {
		alreadyOnNote = __( 'Already on', 'ai' );
	} else if ( alreadyOn > 0 ) {
		alreadyOnNote = sprintf(
			// translators: 1: Number of the use case's tools that are on. 2: Number of tools in the use case.
			__( '%1$d of %2$d already on', 'ai' ),
			alreadyOn,
			useCase.features.length
		);
	}

	return (
		<div
			className={
				'ai-get-started__card' +
				( isChosen ? ' is-chosen' : '' ) +
				( isUnavailable ? ' is-unavailable' : '' )
			}
		>
			<label
				className="ai-get-started__card-main"
				htmlFor={ `${ baseId }-input` }
			>
				<input
					id={ `${ baseId }-input` }
					type="checkbox"
					checked={ isChosen }
					disabled={ isDisabled || ( isUnavailable && ! isChosen ) }
					aria-labelledby={ `${ baseId }-label` }
					aria-describedby={
						( isSuggested ? `${ baseId }-suggested ` : '' ) +
						`${ baseId }-description` +
						( note ? ` ${ baseId }-note` : '' ) +
						( alreadyOnNote ? ` ${ baseId }-already-on` : '' )
					}
					onChange={ ( event ) =>
						onToggle( useCase.id, event.target.checked )
					}
				/>
				<Wapuu
					sprites={ sprites }
					pose={ useCase.sprite }
					size={ 44 }
					isStill={ ! isChosen }
				/>
				<span className="ai-get-started__card-text">
					{ isSuggested && (
						<span
							id={ `${ baseId }-suggested` }
							className="ai-get-started__suggested"
						>
							<Badge intent="stable">
								{ __( 'Wapuu suggests', 'ai' ) }
							</Badge>
						</span>
					) }
					<strong
						id={ `${ baseId }-label` }
						className="ai-get-started__card-name"
					>
						{ useCase.label }
					</strong>
					<span id={ `${ baseId }-description` }>
						{ useCase.description }
					</span>
				</span>
			</label>
			{ note && (
				<p id={ `${ baseId }-note` } className="ai-get-started__note">
					{ note }
				</p>
			) }
			{ alreadyOnNote && (
				<p
					id={ `${ baseId }-already-on` }
					className="ai-get-started__note"
				>
					{ alreadyOnNote }
				</p>
			) }
			{ addon && (
				<label
					className="ai-get-started__addon"
					htmlFor={ `${ baseId }-addon-input` }
				>
					<input
						id={ `${ baseId }-addon-input` }
						type="checkbox"
						checked={ isChosen && chosen.includes( addon.id ) }
						disabled={ isDisabled || ! isChosen }
						aria-labelledby={ `${ baseId }-addon-label` }
						aria-describedby={ `${ baseId }-addon-description` }
						onChange={ ( event ) =>
							onToggle( addon.id, event.target.checked )
						}
					/>
					<span className="ai-get-started__card-text">
						<span className="ai-get-started__addon-label">
							<span id={ `${ baseId }-addon-label` }>
								{ addon.label }
							</span>
							<Badge intent="informational">
								{ __( 'Auto', 'ai' ) }
							</Badge>
						</span>
						<span id={ `${ baseId }-addon-description` }>
							{ addon.description }
						</span>
					</span>
				</label>
			) }
		</div>
	);
}

/**
 * The Get started guide on Settings > AI.
 *
 * Wapuu leads the site owner through three steps: connect an AI provider,
 * choose what AI helps with, and try a tool. Nothing is turned on until the
 * owner chooses it, and the guide can be hidden at any point.
 *
 * @param props                     The component props.
 * @param props.onboarding          Guide data passed from PHP.
 * @param props.hasCredentials      Whether any AI provider has credentials.
 * @param props.hasValidCredentials Whether a connected provider can generate text.
 * @param props.connectorsUrl       URL of the Connectors screen.
 * @param props.selected            The saved use case and add-on IDs.
 * @param props.completed           Whether the last step was finished or skipped.
 * @param props.enabledCount        The number of Features and Experiments that are on.
 * @param props.enabledFeatureIds   The IDs of the Features and Experiments that are on.
 * @param props.guideFeatureIds     The IDs of the tools the guide turned on itself.
 * @param props.onSave              Saves settings edits.
 * @param props.onShowAllSettings   Moves to the full list of settings.
 * @param props.collapsedNotice     Shown above the guide while it is collapsed.
 * @return The guide.
 */
export function GetStarted( {
	onboarding,
	hasCredentials,
	hasValidCredentials,
	connectorsUrl,
	selected,
	completed,
	enabledCount,
	enabledFeatureIds,
	guideFeatureIds,
	onSave,
	onShowAllSettings,
	collapsedNotice,
}: GetStartedProps ): React.JSX.Element {
	const { useCases, sprites, providerName, suggested } = onboarding;
	const headingId = useId();
	const headingRef = useRef< HTMLHeadingElement >( null );
	const openButtonRef = useRef< HTMLButtonElement >( null );

	// A site that already has tools on, but never used the guide, is treated
	// as set up: the guide starts collapsed and stays out of the way.
	const [ isExpanded, setIsExpanded ] = useState(
		() =>
			! onboarding.hidden &&
			! (
				onboarding.selected.length === 0 &&
				onboarding.enabledCount > 0 &&
				! onboarding.completed
			)
	);
	const [ isChoosing, setIsChoosing ] = useState( false );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ chosen, setChosen ] = useState< string[] >( selected );
	// The use cases the last change added, so Try it can start with one of them.
	const [ addedIds, setAddedIds ] = useState< string[] >( [] );
	// Set while a Try it link is taking the owner to another screen.
	const [ isLeaving, setIsLeaving ] = useState( false );
	// Set while the guide is open because the owner opened it from its closed
	// line, so Cancel can put it back there.
	const [ wasClosed, setWasClosed ] = useState( false );

	// Keep the ticked choices in step with what is saved, unless the owner is
	// in the middle of changing them.
	const selectedKey = selected.join( ',' );
	useEffect( () => {
		if ( ! isChoosing ) {
			setChosen( selected );
		}
		// `selectedKey` stands in for `selected`, which is a new array each render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ selectedKey, isChoosing ] );

	let step: GuideStep = 'done';
	if ( ! hasValidCredentials ) {
		step = 'connect';
	} else if ( isChoosing || selected.length === 0 ) {
		step = 'choose';
	} else if ( ! completed || isLeaving ) {
		// Following a Try it link finishes the tour, and that is saved
		// before the page leaves. The guide stays as it is in the meantime,
		// so it does not redraw under the owner on the way out.
		step = 'try';
	}

	// A browser can keep this page as it was left and show it again when the
	// owner comes back with the Back button. That is a new visit, so the
	// guide catches up with the finished tour.
	useEffect( () => {
		const onPageShow = ( event: PageTransitionEvent ) => {
			if ( event.persisted ) {
				setIsLeaving( false );
			}
		};
		window.addEventListener( 'pageshow', onPageShow );
		return () => window.removeEventListener( 'pageshow', onPageShow );
	}, [] );

	// Move focus to the heading when the step changes, so keyboard and screen
	// reader users land on the new content instead of a removed button. The
	// closed line has no heading, so the button that opens the guide takes
	// the focus there.
	const previousStep = useRef< string >( `${ step }:${ isExpanded }` );
	useEffect( () => {
		const current = `${ step }:${ isExpanded }`;
		if ( previousStep.current !== current ) {
			previousStep.current = current;
			( isExpanded ? headingRef : openButtonRef ).current?.focus();
		}
	}, [ step, isExpanded ] );

	const persistHidden = useCallback( ( hidden: boolean ) => {
		// Hiding the guide is a personal preference, so a failed save only
		// means the guide shows again on the next visit.
		apiFetch( {
			path: '/wp/v2/users/me',
			method: 'POST',
			data: { meta: { [ HIDDEN_USER_META ]: hidden } },
		} ).catch( () => {} );
	}, [] );

	const hideGuide = useCallback( () => {
		setIsExpanded( false );
		setIsChoosing( false );
		setWasClosed( false );
		persistHidden( true );
	}, [ persistHidden ] );

	const openGuide = useCallback( () => {
		setIsExpanded( true );
		setIsChoosing( selected.length > 0 || enabledCount > 0 );
		setWasClosed( true );
		persistHidden( false );
	}, [ enabledCount, persistHidden, selected.length ] );

	// Cancel goes back to where the owner was: the closed line when the
	// guide was opened from there, otherwise the step before.
	const cancelChoosing = useCallback( () => {
		setChosen( selected );
		if ( wasClosed ) {
			hideGuide();
			return;
		}
		setIsChoosing( false );
		// `selectedKey` stands in for `selected`, which is a new array each render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ hideGuide, selectedKey, wasClosed ] );

	const toggleChoice = useCallback(
		( id: string, isChosen: boolean ) => {
			setChosen( ( current ) => {
				const next = isChosen
					? [ ...current, id ]
					: current.filter( ( item ) => item !== id );
				return normalizeChosen( useCases, next );
			} );
		},
		[ useCases ]
	);

	const chosenUseCaseCount = useMemo(
		() =>
			useCases.filter( ( useCase ) => chosen.includes( useCase.id ) )
				.length,
		[ chosen, useCases ]
	);
	const chosenToolCount = useMemo(
		() => getChosenFeatureIds( useCases, chosen ).length,
		[ chosen, useCases ]
	);
	const chosenAutoCount = useMemo(
		() =>
			useCases.reduce(
				( count, useCase ) =>
					useCase.addon &&
					chosen.includes( useCase.id ) &&
					chosen.includes( useCase.addon.id )
						? count + useCase.addon.features.length
						: count,
				0
			),
		[ chosen, useCases ]
	);
	const hasSavedChoices = selected.length > 0;
	const isUnchanged =
		normalizeChosen( useCases, chosen ).join( ',' ) ===
		normalizeChosen( useCases, selected ).join( ',' );

	const saveChoices = useCallback( async () => {
		// Stay on this step until the save succeeds, since the saved choices
		// update optimistically and would otherwise move the guide on early.
		setIsChoosing( true );
		setIsSaving( true );
		const edits = buildUseCaseEdits( useCases, selected, chosen, {
			enabled: enabledFeatureIds,
			guideEnabled: guideFeatureIds,
		} );
		// A use case added after the tour has a tool the owner has not been
		// shown yet, so the last step comes back for it.
		const added = getAddedTryIds( useCases, selected, chosen );
		if ( completed && added.length > 0 ) {
			edits[ COMPLETED_SETTING ] = false;
		}
		// Tools of a use case that stays ticked are left as they are, so
		// the count is of the ones that will be on, not of every tool chosen.
		const toolCount = countChosenToolsOn(
			useCases,
			chosen,
			enabledFeatureIds,
			edits
		);
		const saved = await onSave( edits, {
			message:
				toolCount > 0
					? getToolsOnLabel( toolCount )
					: __( 'Use cases saved.', 'ai' ),
		} );
		setIsSaving( false );
		if ( saved ) {
			setAddedIds( added );
			setIsChoosing( false );
			setWasClosed( false );
			// Saving with nothing chosen leaves the guide on this step with
			// its button disabled, so focus goes back to the heading, as it
			// does when a save moves the guide to another step.
			if ( normalizeChosen( useCases, chosen ).length === 0 ) {
				headingRef.current?.focus();
			}
		}
	}, [
		chosen,
		completed,
		enabledFeatureIds,
		guideFeatureIds,
		onSave,
		selected,
		useCases,
	] );

	const completeGuide = useCallback( async () => {
		setIsSaving( true );
		await onSave(
			{ [ COMPLETED_SETTING ]: true },
			{ message: __( 'Setup guide finished.', 'ai' ) }
		);
		setIsSaving( false );
	}, [ onSave ] );

	const followTryLink = useCallback(
		( event: React.MouseEvent< HTMLAnchorElement >, url: string ) => {
			// Let the browser handle new-tab and new-window clicks itself.
			const opensElsewhere =
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey ||
				event.button !== 0;

			if ( ! opensElsewhere ) {
				event.preventDefault();
				setIsLeaving( true );
			}

			onSave( { [ COMPLETED_SETTING ]: true }, { message: '' } ).finally(
				() => {
					if ( ! opensElsewhere ) {
						window.location.assign( url );
					}
				}
			);
		},
		[ onSave ]
	);

	if ( ! isExpanded ) {
		let restingText: string = __(
			"I'm having a rest. Wake me when you want a hand with setup.",
			'ai'
		);
		if ( enabledCount > 0 ) {
			restingText = sprintf(
				// translators: %s: Sentence saying how many tools are on, such as "3 tools are on."
				__(
					"%s I'm having a rest. Wake me if you want to change anything.",
					'ai'
				),
				getToolsOnLabel( enabledCount )
			);
		}

		return (
			<>
				{ collapsedNotice }
				<div className="ai-get-started ai-get-started--resting">
					<Wapuu sprites={ sprites } pose="napping" size={ 32 } />
					<span className="ai-get-started__resting-text">
						{ restingText }
					</span>
					<QuietAction
						buttonRef={ openButtonRef }
						onClick={ openGuide }
					>
						{ hasSavedChoices || enabledCount > 0
							? __( 'Use cases', 'ai' )
							: __( 'Open guide', 'ai' ) }
					</QuietAction>
				</div>
			</>
		);
	}

	// Tools to try are things to click. Automatic tools are already running,
	// so they are listed as a status instead.
	const tryPointers: Array< TryPointer & { key: string } > = [];
	const autoStatuses: string[] = [];
	for ( const useCase of useCases ) {
		if ( ! selected.includes( useCase.id ) ) {
			continue;
		}
		if ( useCase.try ) {
			tryPointers.push( { ...useCase.try, key: useCase.id } );
		}
		if (
			useCase.addon &&
			useCase.addon.status &&
			selected.includes( useCase.addon.id )
		) {
			autoStatuses.push( useCase.addon.status );
		}
	}

	// The place to start is a tool the last change added, so a later change
	// does not point back at one the owner has already been shown. The tool
	// Wapuu suggested comes first when it is one of them.
	const addedPointers = tryPointers.filter( ( pointer ) =>
		addedIds.includes( pointer.key )
	);
	const startCandidates =
		addedPointers.length > 0 ? addedPointers : tryPointers;
	const startPointer =
		startCandidates.find( ( pointer ) => pointer.key === suggested ) ??
		startCandidates[ 0 ];
	const otherPointers = tryPointers.filter(
		( pointer ) => pointer !== startPointer
	);

	// Wapuu suggests a place to start the first time around, and never
	// chooses it for the owner.
	const suggestedUseCase = hasSavedChoices
		? undefined
		: useCases.find( ( useCase ) => useCase.id === suggested );

	const selectedToolCount = countChosenToolsOn(
		useCases,
		selected,
		enabledFeatureIds
	);

	let pose = 'celebrating';
	let heading: string = __( "That's the tour. You're all set.", 'ai' );
	let intro: string =
		enabledCount > 0
			? sprintf(
					// translators: %d: Number of AI tools that are turned on.
					_n(
						'%d tool is on, and you can change it any time below.',
						'%d tools are on, and you can change them any time below.',
						enabledCount,
						'ai'
					),
					enabledCount
				)
			: __(
					'No tools are on right now. Choose use cases whenever you like.',
					'ai'
				);

	if ( step === 'connect' && hasCredentials ) {
		pose = 'oops';
		heading = __( "Hmm, I can't write with this provider.", 'ai' );
		intro = __(
			"Most tools need one that can generate text. Add another, or check the one you connected, and we'll carry on.",
			'ai'
		);
	} else if ( step === 'connect' ) {
		pose = 'navigating';
		heading = __(
			"I'm Wapuu, your guide. First stop: an AI provider.",
			'ai'
		);
		intro = __(
			"Most tools here send their requests to a provider such as Anthropic, Google, or OpenAI. You'll need an account and an API key with one of them, and they bill you for what you use. I'll be right here when you're connected.",
			'ai'
		);
	} else if ( step === 'choose' ) {
		pose = 'juggling';
		heading = providerName
			? sprintf(
					// translators: %s: AI provider name, such as OpenAI.
					__(
						"We're connected to %s. What should I help with?",
						'ai'
					),
					providerName
				)
			: __( "We're connected. What should I help with?", 'ai' );
		intro = suggestedUseCase
			? sprintf(
					// translators: %s: Sentence suggesting a use case, such as "I'd start with an image."
					__(
						"%s Add more if you like. I won't turn anything on until you say so.",
						'ai'
					),
					suggestedUseCase.suggestion ||
						sprintf(
							// translators: %s: Use case name, such as "Write and publish".
							__( "I'd start with %s.", 'ai' ),
							suggestedUseCase.label
						)
				)
			: __(
					"Pick as many as you like. I won't turn anything on until you say so.",
					'ai'
				);
	} else if ( step === 'try' ) {
		pose = 'navigating';
		heading = sprintf(
			// translators: %s: Sentence saying how many tools are on, such as "3 tools are on."
			__( '%s Let me show you the first one.', 'ai' ),
			getToolsOnLabel( selectedToolCount )
		);
		intro = __(
			'Start with the one below. The others are ready whenever you are.',
			'ai'
		);
	}

	let chooseButtonLabel: string = sprintf(
		// translators: %d: Number of use cases.
		_n(
			'Turn on %d use case',
			'Turn on %d use cases',
			chosenUseCaseCount,
			'ai'
		),
		chosenUseCaseCount
	);
	if ( hasSavedChoices ) {
		chooseButtonLabel = __( 'Save use cases', 'ai' );
	} else if ( chosenUseCaseCount === 0 ) {
		chooseButtonLabel = __( 'Turn on use cases', 'ai' );
	}

	return (
		<section
			className={ `ai-get-started ai-get-started--${ step }` }
			aria-labelledby={ headingId }
		>
			<div className="ai-get-started__top">
				<StepTracker current={ step } />
				{ step !== 'done' && (
					<QuietAction onClick={ hideGuide }>
						{ __( 'Hide guide', 'ai' ) }
					</QuietAction>
				) }
			</div>
			<div className="ai-get-started__intro">
				<Wapuu sprites={ sprites } pose={ pose } />
				<div className="ai-get-started__intro-text">
					<h2
						id={ headingId }
						ref={ headingRef }
						tabIndex={ -1 }
						className="ai-get-started__heading"
					>
						{ heading }
					</h2>
					<p>{ intro }</p>
				</div>
			</div>

			{ step === 'connect' && connectorsUrl && (
				<div className="ai-get-started__actions">
					<ButtonLink variant="solid" href={ connectorsUrl }>
						{ hasCredentials
							? __( 'Add a provider', 'ai' )
							: __( 'Choose a provider', 'ai' ) }
					</ButtonLink>
				</div>
			) }

			{ step === 'choose' && (
				<>
					<div
						className="ai-get-started__cards"
						role="group"
						aria-labelledby={ headingId }
					>
						{ useCases.map( ( useCase ) => (
							<UseCaseCard
								key={ useCase.id }
								useCase={ useCase }
								sprites={ sprites }
								chosen={ chosen }
								isSuggested={
									useCase.id === suggestedUseCase?.id
								}
								alreadyOn={
									selected.includes( useCase.id )
										? 0
										: useCase.features.filter( ( id ) =>
												enabledFeatureIds.includes( id )
											).length
								}
								isDisabled={ isSaving }
								onToggle={ toggleChoice }
							/>
						) ) }
					</div>
					<div className="ai-get-started__actions">
						<Button
							variant="solid"
							disabled={
								isSaving ||
								isUnchanged ||
								( ! hasSavedChoices &&
									chosenUseCaseCount === 0 )
							}
							onClick={ () => {
								void saveChoices();
							} }
						>
							{ chooseButtonLabel }
						</Button>
						{ ( wasClosed ||
							( isChoosing &&
								( hasSavedChoices || completed ) ) ) && (
							<QuietAction
								disabled={ isSaving }
								onClick={ cancelChoosing }
							>
								{ __( 'Cancel', 'ai' ) }
							</QuietAction>
						) }
						{ chosenToolCount > 0 && (
							<span
								className="ai-get-started__count"
								aria-live="polite"
							>
								{ getToolCountLabel( chosenToolCount ) }
								{ chosenAutoCount > 0 &&
									' · ' +
										sprintf(
											// translators: %d: Number of AI tools that run automatically.
											_n(
												'%d runs on its own',
												'%d run on their own',
												chosenAutoCount,
												'ai'
											),
											chosenAutoCount
										) }
							</span>
						) }
					</div>
					<p className="ai-get-started__footnote">
						{ __(
							'Want to pick tool by tool, or set up tools for developers?',
							'ai'
						) }{ ' ' }
						<QuietAction onClick={ onShowAllSettings }>
							{ __( 'All settings', 'ai' ) }
						</QuietAction>
					</p>
				</>
			) }

			{ step === 'try' && (
				<>
					{ startPointer && (
						<div className="ai-get-started__start">
							<span className="ai-get-started__card-text">
								<span className="ai-get-started__start-label">
									{ __( 'Start here', 'ai' ) }
								</span>
								<strong>{ startPointer.label }</strong>
								<span>{ startPointer.description }</span>
							</span>
							<ButtonLink
								variant="solid"
								href={ startPointer.url }
								onClick={ ( event ) =>
									followTryLink( event, startPointer.url )
								}
							>
								{ startPointer.linkText || __( 'Open', 'ai' ) }
							</ButtonLink>
						</div>
					) }
					{ otherPointers.length > 0 && (
						<ul className="ai-get-started__tries">
							{ otherPointers.map( ( pointer ) => (
								<li
									key={ pointer.key }
									className="ai-get-started__try"
								>
									<span
										id={ `${ headingId }-try-${ pointer.key }` }
									>
										{ pointer.label }
									</span>
									<Link
										href={ pointer.url }
										aria-describedby={ `${ headingId }-try-${ pointer.key }` }
										onClick={ ( event ) =>
											followTryLink( event, pointer.url )
										}
									>
										{ pointer.linkText ||
											__( 'Open', 'ai' ) }
									</Link>
								</li>
							) ) }
						</ul>
					) }
					{ autoStatuses.length > 0 && (
						<p className="ai-get-started__status">
							{ sprintf(
								// translators: %s: Comma-separated list of what the automatic tools do, such as "comment checks".
								__( 'Running on their own: %s.', 'ai' ),
								autoStatuses.join( ', ' )
							) }
						</p>
					) }
					<div className="ai-get-started__footer">
						<QuietAction
							disabled={ isSaving }
							onClick={ () => setIsChoosing( true ) }
						>
							{ __( 'Change use cases', 'ai' ) }
						</QuietAction>
						<QuietAction onClick={ onShowAllSettings }>
							{ __( 'All settings', 'ai' ) }
						</QuietAction>
						<QuietAction
							disabled={ isSaving }
							onClick={ () => {
								void completeGuide();
							} }
						>
							{ __( 'Skip', 'ai' ) }
						</QuietAction>
					</div>
				</>
			) }

			{ step === 'done' && (
				<div className="ai-get-started__footer">
					<QuietAction onClick={ () => setIsChoosing( true ) }>
						{ __( 'Change use cases', 'ai' ) }
					</QuietAction>
					<QuietAction onClick={ hideGuide }>
						{ __( 'Close guide', 'ai' ) }
					</QuietAction>
				</div>
			) }
		</section>
	);
}
