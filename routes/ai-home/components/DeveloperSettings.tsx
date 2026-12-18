/**
 * WordPress dependencies
 */
import { Button, Spinner } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { DataForm } from '@wordpress/dataviews/wp';
import type { Field, Form } from '@wordpress/dataviews/wp';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { useDeveloperFeatureSettings } from '../hooks/use-developer-feature-settings';
import { useProviders } from '../hooks/use-providers';

interface DeveloperSettingsProps {
	featureId: string;
	capability: string;
	disabled?: boolean;
	disabledNote?: string | undefined;
	textModelSetting?: boolean;
}

interface ModelOverrideFieldsProps {
	featureId: string;
	capability: string;
	field: string;
	disabled?: boolean;
	disabledNote?: string | undefined;
}

export interface DeveloperLock {
	field: string;
	equals: string;
	note: string;
}

interface DeveloperSelection {
	provider: string;
	model: string;
}

/**
 * DeveloperSettings component.
 *
 * Renders provider and model selectors for developer mode, allowing per-feature
 * AI provider and model overrides. Features whose main capability isn't text
 * generation but that also make text requests get a second pair of selectors
 * for the text model.
 *
 * @param {DeveloperSettingsProps} props                  The component props.
 * @param {string}                 props.featureId        The feature ID.
 * @param {string}                 props.capability       The AI capability type for filtering models.
 * @param {boolean}                props.disabled         Whether the selects are disabled. The saved selection is kept.
 * @param {string}                 props.disabledNote     Note shown under the selects while disabled.
 * @param {boolean}                props.textModelSetting Whether to also show the separate text model selectors.
 * @return {React.JSX.Element} The component.
 */
export function DeveloperSettings( {
	featureId,
	capability,
	disabled = false,
	disabledNote,
	textModelSetting = false,
}: DeveloperSettingsProps ): React.JSX.Element {
	const mainFields = (
		<ModelOverrideFields
			featureId={ featureId }
			capability={ capability }
			field="developer"
			disabled={ disabled }
			disabledNote={ disabledNote }
		/>
	);

	if ( ! textModelSetting || capability === 'none' ) {
		return mainFields;
	}

	return (
		<Stack direction="column" gap="lg">
			{ mainFields }
			<Stack
				className="ai-developer-mode-text-model"
				direction="column"
				gap="xs"
			>
				<h4 className="ai-developer-mode-text-model__heading">
					{ __( 'Text model', 'ai' ) }
				</h4>
				<p className="ai-developer-mode-text-model__description">
					{ __(
						'Used for the text requests this feature makes, such as writing the image prompt from your post content.',
						'ai'
					) }
				</p>
				<ModelOverrideFields
					featureId={ featureId }
					capability="text_generation"
					field="developer_text"
				/>
			</Stack>
		</Stack>
	);
}

/**
 * Provider and model selectors for one developer-mode setting.
 *
 * @param {ModelOverrideFieldsProps} props              The component props.
 * @param {string}                   props.featureId    The feature ID.
 * @param {string}                   props.capability   The AI capability type for filtering models.
 * @param {string}                   props.field        The developer field the selection is saved to.
 * @param {boolean}                  props.disabled     Whether the selects are disabled. The saved selection is kept.
 * @param {string}                   props.disabledNote Note shown under the selects while disabled.
 * @return {React.JSX.Element} The component.
 */
function ModelOverrideFields( {
	featureId,
	capability,
	field,
	disabled = false,
	disabledNote,
}: ModelOverrideFieldsProps ): React.JSX.Element {
	const { providers, isLoading, fetchError } = useProviders( capability );

	const formWrapperRef = useRef< HTMLDivElement >( null );

	const { settings, update, clear, isSaving } = useDeveloperFeatureSettings(
		featureId,
		field
	);

	const [ draftSettings, setDraftSettings ] =
		useState< DeveloperSelection | null >( null );
	const [ isSavingThis, setIsSavingThis ] = useState( false );

	const focusResetButtonRef = useRef( false );

	const moveFocusToResetButton = ( node: HTMLButtonElement | null ) => {
		if (
			focusResetButtonRef.current &&
			node &&
			! isSavingThis &&
			! hasUnsavedChanges
		) {
			node.focus();
			focusResetButtonRef.current = false;
		}
	};

	useEffect( () => {
		if ( ! isSaving ) {
			setIsSavingThis( false );
		}
	}, [ isSaving ] );

	useEffect( () => {
		setDraftSettings( null );
	}, [ settings.provider, settings.model ] );

	const currentSettings = draftSettings ?? settings;

	const getModelElements = useCallback( () => {
		const provider = providers.find(
			( p ) => p.id === currentSettings.provider
		);
		if ( ! provider ) {
			return Promise.resolve( [] );
		}
		return Promise.resolve( [
			{ value: '', label: __( '— Default —', 'ai' ) },
			...provider.models.map( ( m ) => ( {
				value: m.id,
				label: m.name,
			} ) ),
		] );
	}, [ currentSettings.provider, providers ] );

	const fields = useMemo< Field< DeveloperSelection >[] >(
		() => [
			{
				id: 'provider',
				type: 'text' as const,
				label: __( 'Provider', 'ai' ),
				elements: [
					{ value: '', label: __( '— Default —', 'ai' ) },
					...providers.map( ( p ) => ( {
						value: p.id,
						label: p.name,
					} ) ),
				],
				Edit: 'select',
				isDisabled: disabled,
			},
			{
				id: 'model',
				type: 'text' as const,
				label: __( 'Model', 'ai' ),
				isVisible: ( data: DeveloperSelection ) =>
					!! data.provider &&
					!! providers.find( ( p ) => p.id === data.provider ),
				getElements: getModelElements,
				Edit: 'select',
				isDisabled: disabled,
			},
		],
		[ providers, getModelElements, disabled ]
	);

	const form = useMemo< Form >(
		() => ( { fields: [ 'provider', 'model' ] } ),
		[]
	);

	const handleChange = useCallback(
		( changes: Partial< DeveloperSelection > ) => {
			if ( 'provider' in changes ) {
				setDraftSettings( {
					provider: changes.provider ?? '',
					model: '',
				} );
			} else {
				setDraftSettings( { ...currentSettings, ...changes } );
			}
		},
		[ currentSettings ]
	);

	const handleSave = useCallback( () => {
		if ( draftSettings ) {
			setIsSavingThis( true );
			void update( draftSettings );
		}
	}, [ draftSettings, update ] );

	const hasSavedSelection = settings.provider !== '' || settings.model !== '';
	const hasUnsavedChanges =
		draftSettings !== null &&
		( draftSettings.provider !== settings.provider ||
			draftSettings.model !== settings.model );

	const hasStaleProvider =
		!! currentSettings.provider &&
		! providers.find( ( p ) => p.id === currentSettings.provider );

	if ( capability === 'none' ) {
		return (
			<Stack
				className="ai-developer-mode-fields ai-feature-settings-form"
				direction="column"
				gap="md"
			>
				<p>
					{ __(
						'This feature does not require an AI provider or model.',
						'ai'
					) }
				</p>
			</Stack>
		);
	}

	return (
		<Stack
			className="ai-developer-mode-fields ai-feature-settings-form"
			direction="column"
			gap="md"
		>
			{ isLoading && (
				<Stack direction="column" gap="xs">
					<span className="ai-developer-mode-fields__loading-provider-label">
						{ __( 'Provider', 'ai' ) }
					</span>
					<Spinner />
				</Stack>
			) }
			{ ! isLoading && fetchError && (
				<p className="ai-developer-mode-field__error">{ fetchError }</p>
			) }
			{ ! isLoading && ! fetchError && (
				<Stack direction="column" gap="md">
					{ hasStaleProvider && (
						<Notice.Root intent="warning">
							<Notice.Description>
								{ __(
									'The previously selected provider is no longer available. This feature will not function as expected until a valid provider is selected or the selection is reset to default.',
									'ai'
								) }
							</Notice.Description>
						</Notice.Root>
					) }
					<div ref={ formWrapperRef }>
						<DataForm< DeveloperSelection >
							data={ currentSettings }
							fields={ fields }
							form={ form }
							onChange={ handleChange }
						/>
					</div>
					{ disabled && disabledNote && (
						<p className="ai-developer-mode-fields__disabled-note">
							{ disabledNote }
						</p>
					) }
					<Stack
						align="center"
						className="ai-developer-mode-fields__actions"
						direction="row"
						gap="lg"
					>
						{ ( hasUnsavedChanges || isSavingThis ) && (
							<Button
								variant="primary"
								onClick={ () => {
									handleSave();
									focusResetButtonRef.current = true;
								} }
								disabled={
									disabled ||
									isSavingThis ||
									! hasUnsavedChanges
								}
								isBusy={ isSavingThis }
								accessibleWhenDisabled
								__next40pxDefaultSize
							>
								{ __( 'Save', 'ai' ) }
							</Button>
						) }
						{ hasSavedSelection && (
							<Button
								variant="link"
								className="ai-developer-mode-fields__reset-button"
								onClick={ () => {
									formWrapperRef.current
										?.querySelector< HTMLSelectElement >(
											'select'
										)
										?.focus();
									setDraftSettings( null );
									void clear();
								} }
								disabled={ disabled || isSavingThis }
								accessibleWhenDisabled
								ref={ moveFocusToResetButton }
							>
								{ __( 'Reset to default', 'ai' ) }
							</Button>
						) }
					</Stack>
				</Stack>
			) }
		</Stack>
	);
}

/**
 * Checks whether a feature's developer lock applies to the edited settings.
 *
 * @param {DeveloperLock|null|undefined} lock The feature's developer lock.
 * @return {boolean} True when the developer selects should be disabled.
 */
export function useIsDeveloperLocked(
	lock: DeveloperLock | null | undefined
): boolean {
	return useSelect(
		( select ) => {
			if ( ! lock ) {
				return false;
			}
			const record = ( select( coreStore ) as any ).getEditedEntityRecord(
				'root',
				'site'
			) as Record< string, unknown > | undefined;
			return record?.[ lock.field ] === lock.equals;
		},
		[ lock ]
	);
}
