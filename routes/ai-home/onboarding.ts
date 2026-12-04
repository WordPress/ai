/**
 * Types and parsing for the Get started guide data passed from PHP.
 */

export interface TryPointer {
	label: string;
	description: string;
	url: string;
	linkText: string;
}

export interface UseCaseAddon {
	id: string;
	label: string;
	description: string;
	features: string[];
	/** Short phrase for what the automatic tool does, such as "comment checks". */
	status: string;
}

export interface UseCase {
	id: string;
	label: string;
	description: string;
	sprite: string;
	/** The sentence Wapuu uses to suggest this use case, when it has one. */
	suggestion: string;
	features: string[];
	unsupported: string[];
	addon: UseCaseAddon | null;
	try: TryPointer | null;
}

export interface OnboardingData {
	useCases: UseCase[];
	/** The ID of the use case Wapuu suggests starting with, or an empty string. */
	suggested: string;
	selected: string[];
	/** The IDs of the tools the guide turned on itself. */
	guideFeatures: string[];
	completed: boolean;
	hidden: boolean;
	enabledCount: number;
	/** The IDs of the tools that were on when the page was built. */
	enabledFeatures: string[];
	providerName: string;
	sprites: Record< string, string >;
}

export const USE_CASES_SETTING = 'wpai_onboarding_use_cases';
export const GUIDE_FEATURES_SETTING = 'wpai_onboarding_enabled_features';
export const COMPLETED_SETTING = 'wpai_onboarding_completed';
export const HIDDEN_USER_META = 'wpai_onboarding_guide_hidden';

type Raw< T > = { [ K in keyof T ]?: unknown };

function isRecord( value: unknown ): value is Record< string, unknown > {
	return typeof value === 'object' && value !== null;
}

function toStringValue( value: unknown ): string {
	return typeof value === 'string' ? value : '';
}

/**
 * Returns the string items of a value, or an empty list when it is not an array.
 *
 * @param value The value to read.
 * @return The string items.
 */
export function toStringList( value: unknown ): string[] {
	return Array.isArray( value )
		? value.filter( ( item ): item is string => typeof item === 'string' )
		: [];
}

function parseTryPointer( value: unknown ): TryPointer | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const raw = value as Raw< TryPointer >;

	const label = toStringValue( raw.label );
	const url = toStringValue( raw.url );
	if ( ! label || ! url ) {
		return null;
	}

	return {
		label,
		url,
		description: toStringValue( raw.description ),
		linkText: toStringValue( raw.linkText ),
	};
}

function parseAddon( value: unknown ): UseCaseAddon | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const raw = value as Raw< UseCaseAddon >;

	const id = toStringValue( raw.id );
	const features = toStringList( raw.features );
	if ( ! id || features.length === 0 ) {
		return null;
	}

	return {
		id,
		features,
		label: toStringValue( raw.label ) || id,
		description: toStringValue( raw.description ),
		status: toStringValue( raw.status ),
	};
}

function parseUseCase( value: unknown ): UseCase | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const raw = value as Raw< UseCase >;

	const id = toStringValue( raw.id );
	const features = toStringList( raw.features );
	if ( ! id || features.length === 0 ) {
		return null;
	}

	return {
		id,
		features,
		label: toStringValue( raw.label ) || id,
		description: toStringValue( raw.description ),
		sprite: toStringValue( raw.sprite ),
		suggestion: toStringValue( raw.suggestion ),
		unsupported: toStringList( raw.unsupported ),
		addon: parseAddon( raw.addon ),
		try: parseTryPointer( raw.try ),
	};
}

/**
 * Parses the `onboarding` entry of the settings page data.
 *
 * @param value The raw value from the script module data.
 * @return The guide data, or null when it is missing or has no use cases.
 */
export function parseOnboardingData( value: unknown ): OnboardingData | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const raw = value as Raw< OnboardingData >;
	if ( ! Array.isArray( raw.useCases ) ) {
		return null;
	}

	const useCases = raw.useCases
		.map( parseUseCase )
		.filter( ( useCase ): useCase is UseCase => useCase !== null );

	if ( useCases.length === 0 ) {
		return null;
	}

	const sprites: Record< string, string > = {};
	if ( isRecord( raw.sprites ) ) {
		for ( const [ pose, url ] of Object.entries( raw.sprites ) ) {
			if ( typeof url === 'string' && url ) {
				sprites[ pose ] = url;
			}
		}
	}

	return {
		useCases,
		sprites,
		suggested: toStringValue( raw.suggested ),
		selected: toStringList( raw.selected ),
		guideFeatures: toStringList( raw.guideFeatures ),
		completed: Boolean( raw.completed ),
		hidden: Boolean( raw.hidden ),
		enabledCount:
			typeof raw.enabledCount === 'number' ? raw.enabledCount : 0,
		enabledFeatures: toStringList( raw.enabledFeatures ),
		providerName: toStringValue( raw.providerName ),
	};
}

/**
 * Returns the setting name that turns a feature on or off.
 *
 * @param featureId The feature ID.
 * @return The setting name.
 */
export function getFeatureSettingName( featureId: string ): string {
	return `wpai_feature_${ featureId }_enabled`;
}

/**
 * Returns the feature IDs that a set of chosen use cases and add-ons turns on.
 *
 * An add-on only counts when its use case is chosen too.
 *
 * @param useCases The use case definitions.
 * @param chosen   The chosen use case and add-on IDs.
 * @return The feature IDs, without duplicates.
 */
export function getChosenFeatureIds(
	useCases: UseCase[],
	chosen: string[]
): string[] {
	const featureIds = new Set< string >();

	for ( const useCase of useCases ) {
		if ( ! chosen.includes( useCase.id ) ) {
			continue;
		}

		useCase.features.forEach( ( id ) => featureIds.add( id ) );

		if ( useCase.addon && chosen.includes( useCase.addon.id ) ) {
			useCase.addon.features.forEach( ( id ) => featureIds.add( id ) );
		}
	}

	return Array.from( featureIds );
}

/**
 * Which tools are on, and which of them the guide turned on itself.
 */
export interface ToolState {
	/** The IDs of the tools that are on now. */
	enabled: string[];
	/** The IDs of the tools the guide turned on itself. */
	guideEnabled: string[];
}

/**
 * Builds the settings edits that move from one set of choices to another.
 *
 * A save acts only on what changed. Tools the new choices add are turned on,
 * and the ones that were off are noted as turned on by the guide. Of the
 * tools the new choices drop, the ones the guide turned on are turned off. A
 * tool that was already on when its use case was chosen is the owner's own
 * choice, so it is left on.
 *
 * Tools of a use case that stays chosen are left as they are, so one the
 * owner has since switched off stays off. It also comes off the guide's
 * list, since the guide no longer has it on.
 *
 * @param useCases The use case definitions.
 * @param previous The previously saved use case and add-on IDs.
 * @param next     The newly chosen use case and add-on IDs.
 * @param tools    Which tools are on, and which the guide turned on.
 * @return The edits to save, keyed by setting name.
 */
export function buildUseCaseEdits(
	useCases: UseCase[],
	previous: string[],
	next: string[],
	tools: ToolState
): Record< string, unknown > {
	const edits: Record< string, unknown > = {};
	const previousFeatureIds = getChosenFeatureIds( useCases, previous );
	const nextFeatureIds = getChosenFeatureIds( useCases, next );
	const guideEnabled: string[] = [];

	for ( const featureId of previousFeatureIds ) {
		if (
			! nextFeatureIds.includes( featureId ) &&
			tools.guideEnabled.includes( featureId )
		) {
			edits[ getFeatureSettingName( featureId ) ] = false;
		}
	}

	for ( const featureId of nextFeatureIds ) {
		const isOn = tools.enabled.includes( featureId );
		const isGuideEnabled = tools.guideEnabled.includes( featureId );

		if ( previousFeatureIds.includes( featureId ) ) {
			if ( isOn && isGuideEnabled ) {
				guideEnabled.push( featureId );
			}
			continue;
		}

		edits[ getFeatureSettingName( featureId ) ] = true;

		if ( ! isOn || isGuideEnabled ) {
			guideEnabled.push( featureId );
		}
	}

	edits[ USE_CASES_SETTING ] = normalizeChosen( useCases, next );
	edits[ GUIDE_FEATURES_SETTING ] = guideEnabled;

	return edits;
}

/**
 * Counts the tools of a set of choices that are on once its edits are saved.
 *
 * @param useCases The use case definitions.
 * @param chosen   The chosen use case and add-on IDs.
 * @param enabled  The IDs of the tools that are on now.
 * @param edits    The edits about to be saved, keyed by setting name.
 * @return The number of chosen tools that are on after the save.
 */
export function countChosenToolsOn(
	useCases: UseCase[],
	chosen: string[],
	enabled: string[],
	edits: Record< string, unknown > = {}
): number {
	return getChosenFeatureIds( useCases, chosen ).filter( ( featureId ) => {
		const edit = edits[ getFeatureSettingName( featureId ) ];

		return edit === undefined ? enabled.includes( featureId ) : !! edit;
	} ).length;
}

/**
 * Takes tools the owner switched by hand off the guide's list.
 *
 * A tool switched on or off in the settings is the owner's own choice from
 * then on, so a later change of use cases leaves it as it is. Edits from the
 * guide carry the list themselves and are returned unchanged.
 *
 * @param edits        The settings edits about to be saved.
 * @param guideEnabled The IDs of the tools the guide turned on itself.
 * @return The edits, with the shorter list when a listed tool is among them.
 */
export function releaseToolsSwitchedByHand(
	edits: Record< string, unknown >,
	guideEnabled: string[]
): Record< string, unknown > {
	if ( GUIDE_FEATURES_SETTING in edits ) {
		return edits;
	}

	const remaining = guideEnabled.filter(
		( featureId ) => ! ( getFeatureSettingName( featureId ) in edits )
	);

	if ( remaining.length === guideEnabled.length ) {
		return edits;
	}

	return { ...edits, [ GUIDE_FEATURES_SETTING ]: remaining };
}

/**
 * Returns the use cases a change adds that have a tool to try.
 *
 * Add-ons are left out: they run on their own, so adding one gives the owner
 * nothing new to click.
 *
 * @param useCases The use case definitions.
 * @param previous The previously saved use case and add-on IDs.
 * @param next     The newly chosen use case and add-on IDs.
 * @return The added use case IDs, in the order of the definitions.
 */
export function getAddedTryIds(
	useCases: UseCase[],
	previous: string[],
	next: string[]
): string[] {
	return useCases
		.filter(
			( useCase ) =>
				useCase.try &&
				next.includes( useCase.id ) &&
				! previous.includes( useCase.id )
		)
		.map( ( useCase ) => useCase.id );
}

/**
 * Orders chosen IDs like the definitions and drops add-ons without their use case.
 *
 * @param useCases The use case definitions.
 * @param chosen   The chosen use case and add-on IDs.
 * @return The normalized IDs.
 */
export function normalizeChosen(
	useCases: UseCase[],
	chosen: string[]
): string[] {
	const normalized: string[] = [];

	for ( const useCase of useCases ) {
		if ( ! chosen.includes( useCase.id ) ) {
			continue;
		}

		normalized.push( useCase.id );

		if ( useCase.addon && chosen.includes( useCase.addon.id ) ) {
			normalized.push( useCase.addon.id );
		}
	}

	return normalized;
}
