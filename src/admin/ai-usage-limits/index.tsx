/**
 * Internal dependencies
 */
import './index.scss';

/**
 * WordPress dependencies
 */
import { Page } from '@wordpress/admin-ui';
import apiFetch from '@wordpress/api-fetch';
import { Button } from '@wordpress/components';
import { dispatch } from '@wordpress/data';
import { dateI18n, getSettings } from '@wordpress/date';
import { createRoot, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SnackbarNotices, store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import AiIcon from '../../../routes/ai-home/ai-icon';
import { getErrorMessage } from '../../utils/errors';
import SiteLimitCard from './components/SiteLimitCard';
import RoleLimits from './components/RoleLimits';
import SourceLimits from './components/SourceLimits';
import type {
	RoleLimitsData,
	SiteLimit,
	SourceLimitStatus,
	UsageLimitsSettings,
} from './types';

const settings: UsageLimitsSettings =
	window.aiUsageLimitsSettings ??
	( () => {
		throw new Error( 'aiUsageLimitsSettings is not defined.' );
	} )();

apiFetch.use( apiFetch.createNonceMiddleware( settings.rest.nonce ) );
apiFetch.use( apiFetch.createRootURLMiddleware( settings.rest.root ) );

// Keeps this page's snackbars apart from global notices other scripts create.
const NOTICES_CONTEXT = 'ai-usage-limits';

const adminNotices = document.getElementById( 'ai-usage-limits-admin-notices' );
const attachAdminNotices = ( container: HTMLDivElement | null ) => {
	if ( container && adminNotices ) {
		container.appendChild( adminNotices );
	}
};

const showNotice = ( status: 'success' | 'error', message: string ) =>
	dispatch( noticesStore ).createNotice( status, message, {
		type: 'snackbar',
		context: NOTICES_CONTEXT,
	} );

const resetsOn = dateI18n( getSettings().formats.date, settings.resetsAt );

const App: React.FC = () => {
	const [ siteLimit, setSiteLimit ] = useState< SiteLimit >(
		settings.siteLimit
	);
	const [ sourceLimits, setSourceLimits ] = useState< SourceLimitStatus[] >(
		settings.sourceLimits
	);
	const [ roleLimits, setRoleLimits ] = useState< RoleLimitsData | null >(
		settings.roleLimits
	);

	const handleSaveSiteLimit = async (
		limit: number,
		threshold: number
	): Promise< boolean > => {
		const { settings: names, setInCode } = siteLimit;

		try {
			const response = await apiFetch< Record< string, unknown > >( {
				path: settings.rest.routes.settings,
				method: 'POST',
				data: {
					// A limit set in code is left out, so it is not saved as the site's own.
					...( setInCode ? {} : { [ names.limit ]: limit } ),
					[ names.threshold ]: threshold,
				},
			} );
			setSiteLimit( ( previous ) => ( {
				...previous,
				limit: setInCode
					? previous.limit
					: Number( response[ names.limit ] ?? limit ),
				threshold: Number( response[ names.threshold ] ?? threshold ),
			} ) );

			let message: string = __( 'Site-wide token limit saved.', 'ai' );
			if ( setInCode ) {
				message = __( 'Alert threshold saved.', 'ai' );
			} else if ( 0 === limit && siteLimit.limit > 0 ) {
				message = __( 'Site-wide token limit removed.', 'ai' );
			}
			showNotice( 'success', message );

			return true;
		} catch ( apiError ) {
			showNotice( 'error', getErrorMessage( apiError ) );

			return false;
		}
	};

	/**
	 * Saves a source or role limit, applies the response, and reports the result.
	 *
	 * @param path  REST route to post to.
	 * @param data  Request body.
	 * @param apply Applies the response to the page state.
	 * @param limit The saved limit; 0 removes it.
	 * @return Whether the limit was saved.
	 */
	const saveLimit = async < T, >(
		path: string,
		data: Record< string, string | number >,
		apply: ( response: T ) => void,
		limit: number
	): Promise< boolean > => {
		try {
			apply( await apiFetch< T >( { path, method: 'POST', data } ) );
			showNotice(
				'success',
				limit > 0
					? __( 'Monthly token limit saved.', 'ai' )
					: __( 'Monthly token limit removed.', 'ai' )
			);

			return true;
		} catch ( apiError ) {
			showNotice( 'error', getErrorMessage( apiError ) );

			return false;
		}
	};

	const handleSaveSourceLimit = ( source: string, limit: number ) =>
		saveLimit< SourceLimitStatus[] >(
			settings.rest.routes.sourceLimits,
			{ source, limit },
			setSourceLimits,
			limit
		);

	const handleSaveRoleLimit = ( role: string, limit: number ) =>
		saveLimit< RoleLimitsData >(
			settings.rest.routes.roleLimits,
			{ role, limit },
			setRoleLimits,
			limit
		);

	return (
		<Page
			className="ai-usage-limits__page"
			visual={ <AiIcon /> }
			title={ __( 'AI Usage Limits', 'ai' ) }
			subTitle={ __(
				'Set how many tokens AI requests can use each calendar month. Usage is counted from the AI request logs.',
				'ai'
			) }
			actions={
				<Button
					__next40pxDefaultSize
					variant="secondary"
					href={ settings.logsUrl }
				>
					{ __( 'View AI request logs', 'ai' ) }
				</Button>
			}
		>
			<div ref={ attachAdminNotices } />
			<div className="ai-usage-limits__app">
				<SiteLimitCard
					siteLimit={ siteLimit }
					resetsOn={ resetsOn }
					onSave={ handleSaveSiteLimit }
				/>

				<SourceLimits
					sources={ settings.sources }
					limits={ sourceLimits }
					sourcesSetInCode={ settings.sourcesSetInCode }
					threshold={ siteLimit.threshold }
					resetsOn={ resetsOn }
					connectorApprovalUrl={ settings.connectorApprovalUrl }
					onSaveLimit={ handleSaveSourceLimit }
				/>

				{ roleLimits && (
					<RoleLimits
						limits={ roleLimits }
						threshold={ siteLimit.threshold }
						resetsOn={ resetsOn }
						onSaveLimit={ handleSaveRoleLimit }
					/>
				) }

				<SnackbarNotices
					className="ai-request-logs__snackbars"
					context={ NOTICES_CONTEXT }
				/>
			</div>
		</Page>
	);
};

const mountNode = document.getElementById( 'ai-usage-limits-root' );

if ( mountNode ) {
	createRoot( mountNode ).render( <App /> );
}
