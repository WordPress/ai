/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Spinner } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import type { DataFormControlProps } from '@wordpress/dataviews/wp';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { useDeveloperModeContext } from '../hooks/use-developer-mode';
import { useAccessControlModeContext } from '../hooks/use-access-control-mode';
import {
	AccessControlSettings,
	AccessRestrictedNotice,
} from './AccessControlSettings';
import { DeveloperSettings, useIsDeveloperLocked } from './DeveloperSettings';
import type { DeveloperLock } from './DeveloperSettings';
import { ConnectorApprovalNotice } from './ConnectorApprovalNotice';
import { FeatureToggleControl } from './FeatureToggleText';
import type { FeatureUsage } from './FeatureToggleText';

type AISettings = Record< string, boolean >;

type FeatureToggleProps = DataFormControlProps< AISettings > & {
	featureId?: string;
	capability?: string;
	developerLock?: DeveloperLock | null;
	usage?: FeatureUsage | null;
	docsUrl?: string;
	supportsAccessControl?: boolean;
	textModelSetting?: boolean;
};

interface ConnectorApprovalState {
	connectors: { id: string; name: string }[];
	approvals: Record< string, Record< string, boolean > >;
}

const FEATURE_SETTING_PATTERN = /^wpai_feature_(.+)_enabled$/;
const CONNECTOR_APPROVAL_FEATURE_ID = 'connector-approval';
const AI_PLUGIN = 'ai/ai.php';

/**
 * FeatureToggle component.
 *
 * @param {FeatureToggleProps}             props                       The component props.
 * @param {FeatureToggleProps['field']}    props.field                 The field to display.
 * @param {AISettings}                     props.data                  The data to display.
 * @param {FeatureToggleProps['onChange']} props.onChange              The function to call when the value changes.
 * @param {string}                         props.featureId             The feature ID.
 * @param {string}                         props.capability            The AI capability type for model filtering.
 * @param {FeatureUsage}                   props.usage                 When the feature runs, what it sends, and how many requests it makes.
 * @param {string}                         props.docsUrl               URL of the feature's documentation.
 * @param {boolean}                        props.supportsAccessControl Whether access control applies.
 * @param {DeveloperLock}                  props.developerLock         When set, the condition that disables the developer model selects.
 * @param {boolean}                        props.textModelSetting      Whether the feature has a separate developer text model setting.
 * @return {React.JSX.Element} The component.
 */
export function FeatureToggle( {
	field,
	data,
	onChange,
	featureId,
	capability = 'text_generation',
	developerLock = null,
	usage,
	docsUrl,
	supportsAccessControl = false,
	textModelSetting = false,
}: FeatureToggleProps ): React.JSX.Element {
	const checked = !! field.getValue( { item: data } );
	const isDeveloperMode = useDeveloperModeContext();
	const isDeveloperLocked = useIsDeveloperLocked( developerLock );
	const isAccessControlMode = useAccessControlModeContext();
	const { createErrorNotice } = useDispatch( noticesStore );

	const [ approvalState, setApprovalState ] =
		useState< ConnectorApprovalState | null >( null );
	const [ isCheckingApprovals, setIsCheckingApprovals ] = useState( false );

	const resolvedFeatureId =
		featureId ??
		FEATURE_SETTING_PATTERN.exec( field.id )?.[ 1 ] ??
		field.id;

	const hasApprovedConnector =
		approvalState?.approvals[ AI_PLUGIN ] &&
		Object.entries( approvalState.approvals[ AI_PLUGIN ] ).some(
			( [ connectorId, approved ] ) =>
				approved &&
				approvalState.connectors.some(
					( connector ) => connector.id === connectorId
				)
		);

	const checkConnectorApprovals = useCallback( () => {
		setIsCheckingApprovals( true );
		apiFetch< ConnectorApprovalState >( {
			path: '/ai/v1/connector-approvals',
		} )
			.then( setApprovalState )
			.catch( () => {
				createErrorNotice(
					__( 'Failed to load connector approval status.', 'ai' ),
					{ type: 'snackbar' }
				);
			} )
			.finally( () => setIsCheckingApprovals( false ) );
	}, [ createErrorNotice ] );

	useEffect( () => {
		if ( resolvedFeatureId === CONNECTOR_APPROVAL_FEATURE_ID && checked ) {
			checkConnectorApprovals();
		}
		// Intentionally mount-only: toggling during the session is handled by
		// the FeatureToggleControl's onChange below, so re-running this on every
		// `checked`/`resolvedFeatureId` change would double-fetch.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	return (
		<>
			<FeatureToggleControl
				label={ field.label }
				usage={ usage }
				docsUrl={ docsUrl }
				help={ field.description }
				checked={ checked }
				onChange={ ( value ) => {
					// `onChange` is typed as `void` but the DataForm's actual
					// handler (see stage.tsx's handleChange) is async and only
					// resolves once the setting has been persisted. Wait for
					// it before checking approval state, otherwise the check
					// can reach the server before the feature is enabled.
					const saved = onChange( { [ field.id ]: value } );

					if ( resolvedFeatureId === CONNECTOR_APPROVAL_FEATURE_ID ) {
						if ( value ) {
							Promise.resolve( saved ).then(
								checkConnectorApprovals
							);
						} else {
							setApprovalState( null );
						}
					}
				} }
			/>
			{ checked &&
				supportsAccessControl &&
				( isAccessControlMode ? (
					<AccessControlSettings featureId={ resolvedFeatureId } />
				) : (
					<AccessRestrictedNotice featureId={ resolvedFeatureId } />
				) ) }
			{ checked && isDeveloperMode && (
				<DeveloperSettings
					featureId={ resolvedFeatureId }
					capability={ capability }
					disabled={ isDeveloperLocked }
					disabledNote={ developerLock?.note }
					textModelSetting={ textModelSetting }
				/>
			) }
			{ checked &&
				resolvedFeatureId === CONNECTOR_APPROVAL_FEATURE_ID && (
					<>
						<Stack
							className="ai-developer-mode-fields ai-feature-settings-form"
							direction="column"
							gap="md"
						>
							<Stack direction="column" gap="md">
								{ isCheckingApprovals && <Spinner /> }
								{ ! isCheckingApprovals &&
									approvalState &&
									! hasApprovedConnector && (
										<ConnectorApprovalNotice />
									) }
							</Stack>
						</Stack>
					</>
				) }
		</>
	);
}
