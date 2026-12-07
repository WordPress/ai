/**
 * WordPress dependencies
 */
import { Page } from '@wordpress/admin-ui';
import { Button, Card, Link, Notice, Stack } from '@wordpress/ui';
import {
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Spinner,
} from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import type {
	DataFormControlProps,
	Field,
	Form,
} from '@wordpress/dataviews/wp';
import { DataForm } from '@wordpress/dataviews/wp';
import { useCallback, useMemo, useRef, useState } from '@wordpress/element';
import type { ComponentType } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	check as checkIcon,
	download as downloadIcon,
	tool as toolIcon,
	upload as uploadIcon,
} from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import AIIcon from './ai-icon';
import { CustomLanguagesField } from './components/CustomLanguagesField';
import { EmbeddingModelField } from './components/EmbeddingModelField';
import { EmbeddingSyncPanel } from './components/EmbeddingSyncPanel';
import {
	DeveloperSettings,
	useIsDeveloperLocked,
} from './components/DeveloperSettings';
import type { DeveloperLock } from './components/DeveloperSettings';
import {
	AccessControlSettings,
	AccessRestrictedNotice,
} from './components/AccessControlSettings';
import { FeatureToggle } from './components/FeatureToggle';
import { GetStarted } from './components/GetStarted';
import {
	FeatureToggleControl,
	parseFeatureUsage,
} from './components/FeatureToggleText';
import type { FeatureUsage } from './components/FeatureToggleText';
import { ImportConfirmModal } from './components/ImportConfirmModal';
import {
	AdvancedSettingsContext,
	useAdvancedSettings,
	useAdvancedSettingsContext,
} from './hooks/use-advanced-settings';
import {
	DeveloperModeContext,
	useDeveloperMode,
	useDeveloperModeContext,
} from './hooks/use-developer-mode';
import {
	AccessControlModeContext,
	useAccessControlMode,
	useAccessControlModeContext,
} from './hooks/use-access-control-mode';
import { RolesUsersProvider } from './hooks/use-roles-users';
import type { Role } from './hooks/use-roles-users';
import { useSettingsImportExport } from './hooks/use-settings-import-export';
import {
	COMPLETED_SETTING,
	GUIDE_FEATURES_SETTING,
	USE_CASES_SETTING,
	parseOnboardingData,
	releaseToolsSwitchedByHand,
	toStringList,
} from './onboarding';
import type { OnboardingData } from './onboarding';
import './style.scss';

type AISettings = Record< string, boolean >;

interface FeatureGroupData {
	id: string;
	label: string;
	description: string;
}

interface SettingsFieldData {
	id: string;
	label: string;
	type: string;
	default?: unknown;
	elements?: Array< { value: string; label: string } >;
	isValid?: Record< string, number >;
	visibleWhen?: { field: string; equals: string };
	disabledWhen?: { field: string; equals: string; note?: string };
	edit?: 'embedding-model' | 'embedding-sync' | 'custom-languages';
	props?: Record< string, unknown >;
}

interface FeatureData {
	id: string;
	settingName: string;
	label: string;
	description: string;
	category: string;
	settingsFields: SettingsFieldData[];
	stability: string;
	image: string;
	capability: string;
	developerLock: DeveloperLock | null;
	usage: FeatureUsage | null;
	docsUrl: string;
	supportsAccessControl: boolean;
}

interface PageData {
	hasCredentials: boolean;
	hasValidCredentials: boolean;
	connectorsUrl: string;
	featureGroups: FeatureGroupData[];
	features: FeatureData[];
	roles: Role[];
	defaultAccessRoles: string[];
	onboarding: OnboardingData | null;
}

const ALL_SETTINGS_ID = 'ai-all-settings';

// Feature toggles only; access control toggles also end in `_enabled`.
const FEATURE_SETTING_PATTERN =
	/^wpai_feature_(?!.*_access_control_enabled$)(.+)_enabled$/;

function isRecord( value: unknown ): value is Record< string, unknown > {
	return typeof value === 'object' && value !== null;
}

function toStringValue( value: unknown ): string {
	return typeof value === 'string' ? value : '';
}

function isDefined< T >( value: T | null | undefined ): value is T {
	return value !== null && value !== undefined;
}

function isSettingsField( value: unknown ): value is SettingsFieldData {
	if ( ! isRecord( value ) ) {
		return false;
	}
	// eslint-disable-next-line dot-notation
	const id = value[ 'id' ];
	return typeof id === 'string' && id !== '';
}

function parseDeveloperLock( value: unknown ): DeveloperLock | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const lock = value as Partial< DeveloperLock >;
	const field = toStringValue( lock.field );
	const equals = toStringValue( lock.equals );
	if ( ! field || ! equals ) {
		return null;
	}

	return { field, equals, note: toStringValue( lock.note ) };
}

function parseFeatureGroup( value: unknown ): FeatureGroupData | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const featureGroup = value as Partial< FeatureGroupData >;
	const id = toStringValue( featureGroup.id );
	if ( ! id ) {
		return null;
	}

	return {
		id,
		label: toStringValue( featureGroup.label ) || id,
		description: toStringValue( featureGroup.description ),
	};
}

function parseFeature( value: unknown ): FeatureData | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const feature = value as Partial< FeatureData >;
	const settingName = toStringValue( feature.settingName );
	if ( ! settingName ) {
		return null;
	}

	const id =
		toStringValue( feature.id ) ||
		getFeatureIdFromSettingName( settingName );

	const rawFields = Array.isArray( feature.settingsFields )
		? feature.settingsFields
		: [];

	return {
		id,
		settingName,
		label: toStringValue( feature.label ) || getDefaultLabel( id ),
		description: toStringValue( feature.description ),
		category: toStringValue( feature.category ) || 'other',
		settingsFields: ( rawFields as unknown[] ).filter( isSettingsField ),
		stability: toStringValue( feature.stability ) || 'experimental',
		image: toStringValue( feature.image ),
		capability: toStringValue( feature.capability ) || 'text_generation',
		developerLock: parseDeveloperLock( feature.developerLock ),
		usage: parseFeatureUsage( feature.usage ),
		docsUrl: toStringValue( feature.docsUrl ),
		supportsAccessControl: feature.supportsAccessControl === true,
	};
}

function parseRole( value: unknown ): Role | null {
	if ( ! isRecord( value ) ) {
		return null;
	}
	const role = value as Partial< Role >;
	const id = toStringValue( role.id );
	return id ? { id, name: toStringValue( role.name ) || id } : null;
}

function getFeatureIdFromSettingName( settingName: string ): string {
	const match = FEATURE_SETTING_PATTERN.exec( settingName );
	return match?.[ 1 ] ?? settingName;
}

function getDefaultLabel( key: string ): string {
	return key
		.split( /[-_]/ )
		.filter( Boolean )
		.map( ( part ) => part[ 0 ]?.toUpperCase() + part.slice( 1 ) )
		.join( ' ' );
}

function getSectionId( groupId: string ): string {
	return `feature-group-${ groupId.replace( /[^a-zA-Z0-9_-]/g, '-' ) }`;
}

function buildFallbackFeatureGroups(
	features: FeatureData[]
): FeatureGroupData[] {
	const categories = Array.from(
		new Set( features.map( ( feature ) => feature.category || 'other' ) )
	);

	return categories.map( ( category ) => ( {
		id: category,
		label:
			category === 'other'
				? __( 'Other Features', 'ai' )
				: getDefaultLabel( category ),
		description:
			category === 'other'
				? __( 'Additional AI-powered features.', 'ai' )
				: '',
	} ) );
}

function getPageData(): PageData {
	const fallback: PageData = {
		hasCredentials: false,
		hasValidCredentials: false,
		connectorsUrl: '',
		featureGroups: [],
		features: [],
		roles: [],
		defaultAccessRoles: [],
		onboarding: null,
	};

	try {
		const script = document.querySelector(
			'script[id="wp-script-module-data-ai-wp-admin"]'
		);
		if ( ! ( script instanceof HTMLScriptElement ) ) {
			return fallback;
		}
		const rawData = JSON.parse( script.text );

		if ( ! isRecord( rawData ) ) {
			return fallback;
		}

		const pageData = rawData as Partial< PageData >;
		const featureGroups = Array.isArray( pageData.featureGroups )
			? pageData.featureGroups
					.map( parseFeatureGroup )
					.filter( isDefined )
			: [];

		const features = Array.isArray( pageData.features )
			? pageData.features.map( parseFeature ).filter( isDefined )
			: [];

		return {
			hasCredentials: Boolean( pageData.hasCredentials ),
			hasValidCredentials: Boolean( pageData.hasValidCredentials ),
			connectorsUrl: toStringValue( pageData.connectorsUrl ),
			featureGroups,
			features,
			roles: Array.isArray( pageData.roles )
				? pageData.roles.map( parseRole ).filter( isDefined )
				: [],
			defaultAccessRoles: Array.isArray( pageData.defaultAccessRoles )
				? pageData.defaultAccessRoles.filter(
						( id ): id is string => typeof id === 'string'
					)
				: [],
			onboarding: parseOnboardingData( pageData.onboarding ),
		};
	} catch {
		return fallback;
	}
}

const PAGE_DATA = getPageData();

// Pre-computed at module level so the reference is stable across re-renders.
// When this is non-empty, the featureDefinitions useMemo returns it directly,
// preventing unnecessary downstream re-computation when unrelated parts of the
// entity record change (e.g. saving developer settings).
const STABLE_FEATURE_DEFINITIONS: FeatureData[] = ( () => {
	const unique: FeatureData[] = [];
	const seen = new Set< string >();
	for ( const feature of PAGE_DATA.features ) {
		if ( ! seen.has( feature.settingName ) ) {
			seen.add( feature.settingName );
			unique.push( feature );
		}
	}
	return unique;
} )();

function buildToggleMessage(
	edits: Record< string, unknown >,
	featureDefinitions: FeatureData[]
): string {
	const entries = Object.entries( edits );
	if ( entries.length === 0 ) {
		return __( 'Settings saved.', 'ai' );
	}

	// Bulk toggle (multiple experiments).
	if ( entries.length > 1 ) {
		const allEnabled = entries.every( ( [ , value ] ) => value === true );
		const allDisabled = entries.every( ( [ , value ] ) => value === false );
		const count = entries.length;

		if ( allEnabled ) {
			return sprintf(
				// translators: %d: Number of experiments.
				_n(
					'%d experiment enabled',
					'%d experiments enabled',
					count,
					'ai'
				),
				count
			);
		}
		if ( allDisabled ) {
			return sprintf(
				// translators: %d: Number of experiments.
				_n(
					'%d experiment disabled',
					'%d experiments disabled',
					count,
					'ai'
				),
				count
			);
		}
		// Just a fallback for mixed state (shouldn't happen with our buttons, but handle it).
		return sprintf(
			// translators: %d: Number of experiments.
			_n(
				'%d experiment updated',
				'%d experiments updated',
				count,
				'ai'
			),
			count
		);
	}

	// Single toggle
	const entry = entries[ 0 ];
	if ( ! entry ) {
		return __( 'Settings saved.', 'ai' );
	}

	const feature = featureDefinitions.find(
		( f ) => f.settingName === entry[ 0 ]
	);
	const label = feature?.label ?? entry[ 0 ];
	return entry[ 1 ]
		? // translators: %s: Feature label.
			sprintf( __( '%s enabled.', 'ai' ), label )
		: // translators: %s: Feature label.
			sprintf( __( '%s disabled.', 'ai' ), label );
}

interface SectionActionsProps extends DataFormControlProps< AISettings > {
	experimentSettings: string[];
	onBulkChange: ( edits: Record< string, boolean > ) => void;
}

function SectionActions( {
	experimentSettings,
	data,
	onBulkChange,
}: SectionActionsProps ) {
	const allEnabled = useMemo( () => {
		return experimentSettings.every(
			( settingName ) => data[ settingName ]
		);
	}, [ experimentSettings, data ] );

	const allDisabled = useMemo( () => {
		return experimentSettings.every(
			( settingName ) => ! data[ settingName ]
		);
	}, [ experimentSettings, data ] );

	const handleEnableAll = useCallback( () => {
		const edits: Record< string, boolean > = {};
		let enabledCount = 0;

		for ( const settingName of experimentSettings ) {
			if ( ! data[ settingName ] ) {
				edits[ settingName ] = true;
				enabledCount++;
			}
		}

		if ( enabledCount > 0 ) {
			onBulkChange( edits );
		}
	}, [ experimentSettings, data, onBulkChange ] );

	const handleDisableAll = useCallback( () => {
		const edits: Record< string, boolean > = {};
		let disabledCount = 0;

		for ( const settingName of experimentSettings ) {
			if ( data[ settingName ] ) {
				edits[ settingName ] = false;
				disabledCount++;
			}
		}

		if ( disabledCount > 0 ) {
			onBulkChange( edits );
		}
	}, [ experimentSettings, data, onBulkChange ] );

	return (
		<Stack className="ai-section-actions" direction="row" gap="sm">
			<Button
				variant="outline"
				size="compact"
				onClick={ handleEnableAll }
				disabled={ allEnabled }
			>
				{ __( 'Enable all', 'ai' ) }
			</Button>
			<Button
				variant="outline"
				size="compact"
				onClick={ handleDisableAll }
				disabled={ allDisabled }
			>
				{ __( 'Disable all', 'ai' ) }
			</Button>
		</Stack>
	);
}

type FeatureSettings = Record< string, unknown >;

/**
 * Field `edit` names whose component only displays state. Their field IDs
 * have no registered option, so they are never saved or tracked as dirty.
 */
const DISPLAY_ONLY_EDITS = new Set< string >( [ 'embedding-sync' ] );

/**
 * Closed map of custom field controls a PHP settings field can request via
 * `edit`. Each entry builds the DataForm `Edit` component for one field.
 * Unknown names are ignored. This is deliberately not a public extension API.
 */
const FIELD_EDIT_COMPONENTS: Record<
	NonNullable< SettingsFieldData[ 'edit' ] >,
	(
		field: SettingsFieldData,
		siblings: SettingsFieldData[]
	) => ComponentType< DataFormControlProps< FeatureSettings > >
> = {
	'embedding-model': () => EmbeddingModelField,
	'embedding-sync': ( field, siblings ) => {
		// eslint-disable-next-line dot-notation
		const consumer = String( field.props?.[ 'consumer' ] ?? '' );
		// eslint-disable-next-line dot-notation
		const enabledField = String( field.props?.[ 'enabledField' ] ?? '' );
		const methodField = field.visibleWhen?.field ?? '';
		const modelField =
			siblings.find( ( sibling ) => sibling.edit === 'embedding-model' )
				?.id ?? '';

		return function EmbeddingSyncControl(
			props: DataFormControlProps< FeatureSettings >
		) {
			return (
				<EmbeddingSyncPanel
					{ ...props }
					consumer={ consumer }
					enabledField={ enabledField }
					methodField={ methodField }
					modelField={ modelField }
				/>
			);
		};
	},
	'custom-languages': ( field ) => {
		// eslint-disable-next-line dot-notation
		const rawDefaults = field.props?.[ 'defaultLanguages' ];
		const defaultLanguages = Array.isArray( rawDefaults )
			? ( rawDefaults as string[] )
			: [];
		// eslint-disable-next-line dot-notation
		const maxLanguages = Number( field.props?.[ 'maxLanguages' ] ) || 50;

		return function CustomLanguagesControl(
			props: DataFormControlProps< FeatureSettings >
		) {
			return (
				<CustomLanguagesField
					{ ...props }
					defaultLanguages={ defaultLanguages }
					maxLanguages={ maxLanguages }
				/>
			);
		};
	},
};

function isConditionMet(
	item: FeatureSettings,
	condition: { field: string; equals: string }
): boolean {
	return item[ condition.field ] === condition.equals;
}

function InlineFeatureSettings( { feature }: { feature: FeatureData } ) {
	const fieldIds = useMemo(
		() =>
			feature.settingsFields
				.filter( ( f ) => ! DISPLAY_ONLY_EDITS.has( f.edit ?? '' ) )
				.map( ( f ) => f.id ),
		[ feature.settingsFields ]
	);

	const { editedRecord, nonTransientEdits } = useSelect( ( select ) => {
		const store: any = select( coreStore );
		return {
			editedRecord: store.getEditedEntityRecord( 'root', 'site' ) as
				Record< string, unknown > | undefined,
			nonTransientEdits: ( store.getEntityRecordNonTransientEdits(
				'root',
				'site'
			) ?? {} ) as Record< string, unknown >,
		};
	}, [] );

	const [ isSaving, setIsSaving ] = useState( false );

	const isDirty = useMemo(
		() => fieldIds.some( ( id ) => id in nonTransientEdits ),
		[ fieldIds, nonTransientEdits ]
	);

	const { editEntityRecord } = useDispatch( coreStore );
	const { __experimentalSaveSpecifiedEntityEdits: saveSpecifiedEdits } =
		useDispatch( coreStore ) as any;
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );

	const dataFormRef = useRef< HTMLDivElement >( null );

	const moveFocusToLastFormElement = () => {
		const elements =
			dataFormRef.current?.querySelectorAll< HTMLElement >(
				'select, input, textarea'
			) ?? [];
		elements[ elements.length - 1 ]?.focus();
	};

	const data = useMemo( () => {
		const base: Record< string, unknown > = {};
		for ( const field of feature.settingsFields ) {
			base[ field.id ] = editedRecord?.[ field.id ] ?? field.default;
		}
		return base;
	}, [ feature.settingsFields, editedRecord ] );

	// Built separately from `fields` so the custom controls keep a stable
	// component identity (and their state) while the edited data changes.
	const editComponents = useMemo( () => {
		const map = new Map<
			string,
			ComponentType< DataFormControlProps< FeatureSettings > >
		>();
		for ( const field of feature.settingsFields ) {
			// Own keys only, so prototype names like `constructor` can't resolve.
			const build =
				field.edit &&
				Object.prototype.hasOwnProperty.call(
					FIELD_EDIT_COMPONENTS,
					field.edit
				)
					? FIELD_EDIT_COMPONENTS[ field.edit ]
					: undefined;
			if ( build ) {
				map.set( field.id, build( field, feature.settingsFields ) );
			}
		}
		return map;
	}, [ feature.settingsFields ] );

	const fields = useMemo< Field< FeatureSettings >[] >(
		() =>
			feature.settingsFields.map(
				( {
					default: _default,
					visibleWhen,
					disabledWhen,
					edit: _edit,
					props: _props,
					...fieldProps
				} ) => {
					const field = fieldProps as Field< FeatureSettings >;

					const Edit = editComponents.get( fieldProps.id );
					if ( Edit ) {
						field.Edit = Edit;
					}

					if ( visibleWhen ) {
						field.isVisible = ( item ) =>
							isConditionMet( item, visibleWhen );
					}

					if ( disabledWhen ) {
						field.isDisabled = ( { item } ) =>
							isConditionMet( item, disabledWhen );

						// Fields are rebuilt from the edited data, so the note
						// only shows while the field is disabled.
						if (
							disabledWhen.note &&
							isConditionMet( data, disabledWhen )
						) {
							field.description = disabledWhen.note;
						}
					}

					return field;
				}
			),
		[ feature.settingsFields, editComponents, data ]
	);

	const form = useMemo< Form >(
		() => ( {
			fields: feature.settingsFields.map( ( f ) => f.id ),
		} ),
		[ feature.settingsFields ]
	);

	const handleChange = useCallback(
		( edits: Record< string, unknown > ) => {
			// @ts-expect-error -- core-data types don't expose editEntityRecord for 'root'/'site' args.
			editEntityRecord( 'root', 'site', undefined, edits );
		},
		[ editEntityRecord ]
	);

	const handleSave = useCallback( async () => {
		setIsSaving( true );
		try {
			await saveSpecifiedEdits( 'root', 'site', undefined, fieldIds, {
				throwOnError: true,
			} );
			createSuccessNotice(
				sprintf(
					// translators: %s: Feature label.
					__( '%s settings saved.', 'ai' ),
					feature.label
				),
				{ type: 'snackbar' }
			);

			moveFocusToLastFormElement();
		} catch {
			// Edits remain in the store — user can retry or adjust values.
			createErrorNotice( __( 'Failed to save settings.', 'ai' ), {
				type: 'snackbar',
			} );
		} finally {
			setIsSaving( false );
		}
	}, [
		saveSpecifiedEdits,
		fieldIds,
		createSuccessNotice,
		createErrorNotice,
		feature.label,
	] );

	return (
		<Stack direction="column" gap="md" className="ai-feature-settings-form">
			<div ref={ dataFormRef }>
				<DataForm< Record< string, unknown > >
					data={ data }
					fields={ fields }
					form={ form }
					onChange={ handleChange }
				/>
			</div>
			{ isDirty && (
				<Stack align="flex-end" direction="row">
					<Button
						variant="solid"
						onClick={ handleSave }
						disabled={ isSaving }
						size="compact"
						aria-label={ sprintf(
							// translators: %s: Feature label.
							__( 'Save %s settings', 'ai' ),
							feature.label
						) }
						loadingAnnouncement={
							isSaving ? __( 'Saving settings…', 'ai' ) : ''
						}
						loading={ isSaving }
					>
						{ __( 'Save', 'ai' ) }
					</Button>
				</Stack>
			) }
		</Stack>
	);
}

const FEATURES_BY_SETTING = new Map(
	STABLE_FEATURE_DEFINITIONS.filter(
		( f ) => f.settingsFields.length > 0
	).map( ( f ) => [ f.settingName, f ] as const )
);

function FeatureToggleWithSettings( {
	field,
	data,
	onChange,
}: DataFormControlProps< AISettings > ) {
	const feature = FEATURES_BY_SETTING.get( field.id );
	const checked = !! field.getValue( { item: data } );
	const isDeveloperMode = useDeveloperModeContext();
	const isAccessControlMode = useAccessControlModeContext();
	const { isAdvancedSettingsEnabled } = useAdvancedSettingsContext();
	const isDeveloperLocked = useIsDeveloperLocked( feature?.developerLock );

	return (
		<div className="ai-feature-toggle-with-settings">
			<FeatureToggleControl
				label={ field.label }
				usage={ feature?.usage }
				docsUrl={ feature?.docsUrl }
				help={ field.description }
				checked={ checked }
				onChange={ ( value ) => {
					onChange( { [ field.id ]: value } );
				} }
			/>
			{ checked && isAdvancedSettingsEnabled && feature && (
				<InlineFeatureSettings feature={ feature } />
			) }
			{ checked &&
				feature?.supportsAccessControl &&
				( isAccessControlMode ? (
					<AccessControlSettings featureId={ feature.id } />
				) : (
					<AccessRestrictedNotice featureId={ feature.id } />
				) ) }
			{ checked && isDeveloperMode && feature && (
				<DeveloperSettings
					featureId={ feature.id }
					capability={ feature.capability }
					disabled={ isDeveloperLocked }
					disabledNote={ feature.developerLock?.note }
				/>
			) }
		</div>
	);
}

const VISUAL_CARD_FEATURES = new Map(
	STABLE_FEATURE_DEFINITIONS.filter(
		( f ) => f.stability === 'stable' && f.image !== ''
	).map( ( f ) => [ f.settingName, f ] as const )
);

function VisualCardToggle( {
	field,
	data,
	onChange,
}: DataFormControlProps< AISettings > ) {
	const feature = VISUAL_CARD_FEATURES.get( field.id );
	const checked = !! field.getValue( { item: data } );
	const isDeveloperMode = useDeveloperModeContext();
	const isDeveloperLocked = useIsDeveloperLocked( feature?.developerLock );
	const isAccessControlMode = useAccessControlModeContext();

	return (
		<Card.Root className="ai-showcase-card">
			{ feature?.image && (
				<img
					alt={ feature.label }
					loading="lazy"
					src={ feature.image }
				/>
			) }
			<Card.Content>
				<FeatureToggleControl
					label={ field.label }
					usage={ feature?.usage }
					docsUrl={ feature?.docsUrl }
					checked={ checked }
					onChange={ ( value ) =>
						onChange( { [ field.id ]: value } )
					}
					help={ field.description }
				/>
				{ checked &&
					feature?.supportsAccessControl &&
					( isAccessControlMode ? (
						<AccessControlSettings featureId={ feature.id } />
					) : (
						<AccessRestrictedNotice featureId={ feature.id } />
					) ) }
				{ checked && isDeveloperMode && feature && (
					<DeveloperSettings
						featureId={ feature.id }
						capability={ feature.capability }
						disabled={ isDeveloperLocked }
						disabledNote={ feature.developerLock?.note }
					/>
				) }
			</Card.Content>
		</Card.Root>
	);
}

function AISettingsPage() {
	const { editedRecord, isLoading } = useSelect( ( select ) => {
		const store: any = select( coreStore );
		// Explicitly call getEntityRecord so that @wordpress/data's resolution
		// tracking registers this selector. Without this, invalidateResolution
		// (called after import) would mark the resolution as unfinished but the
		// resolver would never re-run, causing a permanent loading spinner.
		store.getEntityRecord( 'root', 'site' );
		return {
			editedRecord: store.getEditedEntityRecord( 'root', 'site' ) as
				Record< string, unknown > | undefined,
			isLoading: ! store.hasFinishedResolution( 'getEntityRecord', [
				'root',
				'site',
			] ) as boolean,
		};
	}, [] );

	const { editEntityRecord } = useDispatch( coreStore );
	const { __experimentalSaveSpecifiedEntityEdits: saveSpecifiedEdits } =
		useDispatch( coreStore ) as any;
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const registry = useRegistry();
	const { isDeveloperMode, toggleDeveloperMode } = useDeveloperMode();
	const advancedSettings = useAdvancedSettings();

	const {
		fileInputRef,
		pendingImport,
		isImporting,
		handleExport,
		handleImportFileSelect,
		handleImportConfirm,
		handleImportCancel,
	} = useSettingsImportExport();
	const { isAccessControlMode, toggleAccessControlMode } =
		useAccessControlMode();

	const featureDefinitions = useMemo< FeatureData[] >( () => {
		// Return the stable module-level reference when page data is available so
		// that downstream useMemos/useCallbacks don't re-run when unrelated parts
		// of the entity record change (e.g. saving developer settings).
		if ( STABLE_FEATURE_DEFINITIONS.length > 0 ) {
			return STABLE_FEATURE_DEFINITIONS;
		}

		// Fallback: derive from the entity record when page data is absent.
		const seen = new Set< string >();
		return Object.keys( editedRecord ?? {} )
			.filter( ( key ) => FEATURE_SETTING_PATTERN.test( key ) )
			.sort()
			.reduce< FeatureData[] >( ( acc, settingName ) => {
				if ( seen.has( settingName ) ) {
					return acc;
				}
				seen.add( settingName );
				const id = getFeatureIdFromSettingName( settingName );
				acc.push( {
					id,
					settingName,
					label: getDefaultLabel( id ),
					description: '',
					category: 'other',
					settingsFields: [],
					stability: 'experimental',
					image: '',
					capability: 'text_generation',
					developerLock: null,
					usage: null,
					docsUrl: '',
					supportsAccessControl: false,
				} );
				return acc;
			}, [] );
	}, [ editedRecord ] );

	const featureGroups = useMemo< FeatureGroupData[] >(
		() =>
			PAGE_DATA.featureGroups.length > 0
				? PAGE_DATA.featureGroups
				: buildFallbackFeatureGroups( featureDefinitions ),
		[ featureDefinitions ]
	);

	const aiSettingKeys = useMemo( () => {
		const settingKeys = new Set< string >();

		for ( const feature of featureDefinitions ) {
			settingKeys.add( feature.settingName );
		}

		return Array.from( settingKeys );
	}, [ featureDefinitions ] );

	const data: AISettings = useMemo( () => {
		const aiSettings: AISettings = {};
		for ( const key of aiSettingKeys ) {
			aiSettings[ key ] = Boolean( editedRecord?.[ key ] ?? false );
		}
		return aiSettings;
	}, [ aiSettingKeys, editedRecord ] );

	const onboarding = PAGE_DATA.onboarding;
	const guideFeaturesValue = editedRecord?.[ GUIDE_FEATURES_SETTING ];
	const guideFeatureIds = useMemo(
		() =>
			Array.isArray( guideFeaturesValue )
				? toStringList( guideFeaturesValue )
				: ( onboarding?.guideFeatures ?? [] ),
		[ onboarding, guideFeaturesValue ]
	);

	const handleChange = useCallback(
		async (
			changes: Record< string, unknown >,
			options?: { message?: string }
		): Promise< boolean > => {
			// The guide passes its own message, or an empty one to save quietly.
			const message =
				options?.message ??
				buildToggleMessage( changes, featureDefinitions );

			// A tool switched by hand is the owner's choice from then on, so
			// it is saved together with the guide's shorter list of its own.
			const edits = releaseToolsSwitchedByHand(
				changes,
				guideFeatureIds
			);
			const keys = Object.keys( edits );

			// Optimistic update — the UI reflects the new value immediately.
			// @ts-expect-error -- core-data types don't expose editEntityRecord for 'root'/'site' args.
			editEntityRecord( 'root', 'site', undefined, edits );

			try {
				await saveSpecifiedEdits( 'root', 'site', undefined, keys, {
					throwOnError: true,
				} );
				if ( message ) {
					createSuccessNotice( message, { type: 'snackbar' } );
				}
				return true;
			} catch {
				// Revert only the toggled keys to their server-side values.
				const serverRecord = registry
					.select( coreStore )
					.getEntityRecord( 'root', 'site' ) as
					Record< string, unknown > | undefined;
				const revert: Record< string, unknown > = {};
				for ( const key of keys ) {
					revert[ key ] = serverRecord?.[ key ];
				}
				// @ts-expect-error -- core-data types don't expose editEntityRecord for 'root'/'site' args.
				editEntityRecord( 'root', 'site', undefined, revert );
				createErrorNotice( __( 'Failed to save settings.', 'ai' ), {
					type: 'snackbar',
				} );
				return false;
			}
		},
		[
			editEntityRecord,
			saveSpecifiedEdits,
			createSuccessNotice,
			createErrorNotice,
			featureDefinitions,
			guideFeatureIds,
			registry,
		]
	);

	const onboardingSelectedValue = editedRecord?.[ USE_CASES_SETTING ];
	const onboardingSelected = useMemo(
		() =>
			Array.isArray( onboardingSelectedValue )
				? toStringList( onboardingSelectedValue )
				: ( onboarding?.selected ?? [] ),
		[ onboarding, onboardingSelectedValue ]
	);
	// A setting saved as false comes back from the REST API as null, which
	// still means "not finished". The value from PHP only stands in until
	// the site settings have loaded, since it can be out of date after that.
	const onboardingCompletedValue = editedRecord?.[ COMPLETED_SETTING ];
	const onboardingCompleted = Boolean(
		onboardingCompletedValue === undefined
			? onboarding?.completed
			: onboardingCompletedValue
	);
	const enabledFeatureCount = useMemo( () => {
		if ( ! editedRecord ) {
			return onboarding?.enabledCount ?? 0;
		}
		return Object.values( data ).filter( Boolean ).length;
	}, [ data, editedRecord, onboarding ] );

	// A toggle reads as off until the site settings have loaded, and an edit
	// made before then leaves the record holding only that edit. The list
	// from PHP stands in for each setting the record does not have yet, so
	// a use case saved straight away still knows which tools were already
	// on, and the guide's count of them does not drop to nothing.
	const enabledFeatureIds = useMemo( () => {
		const enabledAtLoad = onboarding?.enabledFeatures ?? [];

		return featureDefinitions
			.filter( ( feature ) => {
				const value = editedRecord?.[ feature.settingName ];

				return value === undefined
					? enabledAtLoad.includes( feature.id )
					: Boolean( value );
			} )
			.map( ( feature ) => feature.id );
	}, [ editedRecord, featureDefinitions, onboarding ] );

	const showAllSettings = useCallback( () => {
		const allSettings = document.getElementById( ALL_SETTINGS_ID );
		allSettings?.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		allSettings?.focus( { preventScroll: true } );
	}, [] );

	const fields = useMemo< Field< AISettings >[] >( () => {
		const sectionActionsFields: Field< AISettings >[] = [];
		const groupedFields = new Map< string, string[] >();

		// Group features by category
		for ( const feature of featureDefinitions ) {
			const category = feature.category || 'other';
			const categoryFields = groupedFields.get( category ) ?? [];
			categoryFields.push( feature.settingName );
			groupedFields.set( category, categoryFields );
		}

		// Create section action fields for each group
		for ( const group of featureGroups ) {
			const experimentSettings = groupedFields.get( group.id ) ?? [];
			if ( experimentSettings.length <= 1 ) {
				continue;
			}

			const actionFieldId = `section-actions-${ group.id }`;
			sectionActionsFields.push( {
				id: actionFieldId,
				label: '',
				type: 'text',
				Edit: ( props ) => (
					<SectionActions
						{ ...props }
						experimentSettings={ experimentSettings }
						onBulkChange={ handleChange }
					/>
				),
			} );
		}

		// Create feature toggle fields
		const featureFields = featureDefinitions.map( ( feature ) => {
			const baseField: Field< AISettings > = {
				id: feature.settingName,
				label: feature.label,
				description: feature.description,
				type: 'boolean' as const,
			};

			if ( VISUAL_CARD_FEATURES.has( feature.settingName ) ) {
				baseField.Edit = VisualCardToggle;
			} else if ( feature.settingsFields.length > 0 ) {
				baseField.Edit = FeatureToggleWithSettings;
			} else {
				const featureId = feature.id;
				const featureCapability = feature.capability;
				const featureDeveloperLock = feature.developerLock;
				const featureUsage = feature.usage;
				const featureDocsUrl = feature.docsUrl;
				const featureSupportsAccessControl =
					feature.supportsAccessControl;
				baseField.Edit = ( props ) => (
					<FeatureToggle
						{ ...props }
						featureId={ featureId }
						capability={ featureCapability }
						developerLock={ featureDeveloperLock }
						usage={ featureUsage }
						docsUrl={ featureDocsUrl }
						supportsAccessControl={ featureSupportsAccessControl }
					/>
				);
			}

			return baseField;
		} );

		return [ ...sectionActionsFields, ...featureFields ];
	}, [ featureDefinitions, featureGroups, handleChange ] );

	const form = useMemo< Form >( () => {
		const showcaseChildren: string[] = [];
		const groupedFields = new Map< string, string[] >();
		for ( const feature of featureDefinitions ) {
			if ( VISUAL_CARD_FEATURES.has( feature.settingName ) ) {
				showcaseChildren.push( feature.settingName );
			} else {
				const category = feature.category || 'other';
				const categoryFields = groupedFields.get( category ) ?? [];
				categoryFields.push( feature.settingName );
				groupedFields.set( category, categoryFields );
			}
		}

		const sectionFields: NonNullable< Form[ 'fields' ] > = [];

		// Add showcase section with row layout (2 per row).
		if ( showcaseChildren.length > 0 ) {
			const rows: NonNullable< Form[ 'fields' ] > = [];
			for ( let i = 0; i < showcaseChildren.length; i += 2 ) {
				rows.push( {
					id: `showcase-row-${ i }`,
					layout: { type: 'row' as const },
					children: showcaseChildren.slice( i, i + 2 ),
				} );
			}

			sectionFields.push( {
				id: 'feature-group-showcase',
				layout: {
					type: 'regular',
					labelPosition: 'none',
				},
				children: rows,
			} );
		}

		const seenCategories = new Set< string >();

		for ( const group of featureGroups ) {
			const children = groupedFields.get( group.id ) ?? [];

			if ( children.length === 0 ) {
				continue;
			}

			seenCategories.add( group.id );
			const actionFieldId = `section-actions-${ group.id }`;
			sectionFields.push( {
				id: getSectionId( group.id ),
				label: group.label,
				description: group.description,
				layout: {
					type: 'card',
					withHeader: true,
					isOpened: true,
					isCollapsible: true,
				},
				children:
					children.length > 1
						? [ ...children, actionFieldId ]
						: children,
			} );
		}

		for ( const [ category, children ] of groupedFields.entries() ) {
			if ( children.length === 0 || seenCategories.has( category ) ) {
				continue;
			}

			const actionFieldId = `section-actions-${ category }`;
			sectionFields.push( {
				id: getSectionId( category ),
				label: getDefaultLabel( category ),
				description: '',
				layout: {
					type: 'card',
					withHeader: true,
					isOpened: true,
					isCollapsible: true,
				},
				children:
					children.length > 1
						? [ ...children, actionFieldId ]
						: children,
			} );
		}

		return {
			fields: sectionFields,
		};
	}, [ featureDefinitions, featureGroups ] );

	const providerNotice = ! PAGE_DATA.hasValidCredentials ? (
		<Notice.Root intent={ PAGE_DATA.hasCredentials ? 'warning' : 'error' }>
			<Notice.Description>
				{ ! PAGE_DATA.hasCredentials
					? __(
							'The AI plugin requires a valid AI Connector to function properly. Verify you have one or more AI Connectors configured.',
							'ai'
						)
					: __(
							"Your configured AI Connectors don't support text generation, which most AI features require.",
							'ai'
						) }
			</Notice.Description>
			{ PAGE_DATA.connectorsUrl && (
				<Notice.Actions>
					<Notice.ActionLink href={ PAGE_DATA.connectorsUrl }>
						{ __( 'Manage Connectors', 'ai' ) }
					</Notice.ActionLink>
				</Notice.Actions>
			) }
		</Notice.Root>
	) : null;

	return (
		<AdvancedSettingsContext.Provider value={ advancedSettings }>
			<DeveloperModeContext.Provider value={ isDeveloperMode }>
				<AccessControlModeContext.Provider
					value={ isAccessControlMode }
				>
					<RolesUsersProvider
						roles={ PAGE_DATA.roles }
						defaultRoles={ PAGE_DATA.defaultAccessRoles }
					>
						<Page
							visual={ <AIIcon /> }
							title={ __( 'AI', 'ai' ) }
							subTitle={
								<span className="ai-settings-page__subtitle">
									{ __(
										'Turn on stable Features and early-stage Experiments. Experiments may change or be removed in any release, and some run automatically once enabled, so try them on a staging site first.',
										'ai'
									) }
								</span>
							}
							actions={
								<>
									<Link
										href="https://learn.wordpress.org/course/ai-powered-wordpress/"
										openInNewTab
									>
										{ __( 'Learn', 'ai' ) }
									</Link>
									<Link
										href="https://github.com/WordPress/ai/blob/trunk/docs/GETTING_STARTED.md"
										openInNewTab
									>
										{ __( 'Docs', 'ai' ) }
									</Link>
									<Link
										href="https://github.com/WordPress/ai/blob/develop/CONTRIBUTING.md"
										openInNewTab
									>
										{ __( 'Contribute', 'ai' ) }
									</Link>
									<DropdownMenu
										icon={ toolIcon }
										label={ __( 'Developer Tools', 'ai' ) }
									>
										{ () => (
											<>
												<MenuGroup
													label={ __(
														'Developer Tools',
														'ai'
													) }
												>
													<MenuItem
														role="menuitemcheckbox"
														isSelected={
															isDeveloperMode
														}
														info={ __(
															'Select a specific provider and model per feature',
															'ai'
														) }
														icon={
															isDeveloperMode
																? checkIcon
																: null
														}
														onClick={ () => {
															toggleDeveloperMode();
														} }
													>
														{ __(
															'Model selection',
															'ai'
														) }
													</MenuItem>
													<MenuItem
														role="menuitemcheckbox"
														isSelected={
															advancedSettings.isAdvancedSettingsEnabled
														}
														info={ __(
															'Show advanced feature configuration options',
															'ai'
														) }
														icon={
															advancedSettings.isAdvancedSettingsEnabled
																? checkIcon
																: null
														}
														onClick={
															advancedSettings.toggleAdvancedSettings
														}
													>
														{ __(
															'Advanced settings',
															'ai'
														) }
													</MenuItem>
													<MenuItem
														role="menuitemcheckbox"
														isSelected={
															isAccessControlMode
														}
														info={ __(
															'Select roles and users that can access each feature',
															'ai'
														) }
														icon={
															isAccessControlMode
																? checkIcon
																: null
														}
														onClick={
															toggleAccessControlMode
														}
													>
														{ __(
															'Access controls',
															'ai'
														) }
													</MenuItem>
												</MenuGroup>
												<MenuGroup
													label={ __(
														'Settings',
														'ai'
													) }
												>
													<MenuItem
														icon={ downloadIcon }
														onClick={ () => {
															void handleExport();
														} }
													>
														{ __(
															'Export settings',
															'ai'
														) }
													</MenuItem>
													<MenuItem
														icon={ uploadIcon }
														onClick={ () => {
															fileInputRef.current?.click();
														} }
													>
														{ __(
															'Import settings',
															'ai'
														) }
													</MenuItem>
												</MenuGroup>
											</>
										) }
									</DropdownMenu>
									{ /* Hidden file input for import */ }
									<input
										ref={ fileInputRef }
										type="file"
										accept="application/json,.json"
										style={ { display: 'none' } }
										aria-hidden="true"
										onChange={ handleImportFileSelect }
									/>
									{ pendingImport && (
										<ImportConfirmModal
											onConfirm={ () => {
												void handleImportConfirm();
											} }
											onCancel={ handleImportCancel }
											isImporting={ isImporting }
										/>
									) }
								</>
							}
						>
							<Stack
								className="ai-settings-page"
								direction="column"
								gap="md"
							>
								{ onboarding ? (
									<GetStarted
										onboarding={ onboarding }
										hasCredentials={
											PAGE_DATA.hasCredentials
										}
										hasValidCredentials={
											PAGE_DATA.hasValidCredentials
										}
										connectorsUrl={
											PAGE_DATA.connectorsUrl
										}
										selected={ onboardingSelected }
										completed={ onboardingCompleted }
										enabledCount={ enabledFeatureCount }
										enabledFeatureIds={ enabledFeatureIds }
										guideFeatureIds={ guideFeatureIds }
										onSave={ handleChange }
										onShowAllSettings={ showAllSettings }
										collapsedNotice={ providerNotice }
									/>
								) : (
									providerNotice
								) }
								{ isLoading ? (
									<Stack
										align="center"
										className="ai-settings-page__loading"
										justify="center"
									>
										<Spinner />
									</Stack>
								) : (
									<div
										id={ ALL_SETTINGS_ID }
										className="ai-settings-page__all-settings"
										tabIndex={ -1 }
									>
										<DataForm< AISettings >
											data={ data }
											fields={ fields }
											form={ form }
											onChange={ handleChange }
										/>
									</div>
								) }
							</Stack>
						</Page>
					</RolesUsersProvider>
				</AccessControlModeContext.Provider>
			</DeveloperModeContext.Provider>
		</AdvancedSettingsContext.Provider>
	);
}
export const stage = AISettingsPage;
