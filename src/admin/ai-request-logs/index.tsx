/**
 * Internal dependencies
 */
import './index.scss';

/**
 * WordPress dependencies
 */
import { Page } from '@wordpress/admin-ui';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { dispatch } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';
import { SnackbarNotices, store as noticesStore } from '@wordpress/notices';
import {
	createRoot,
	useCallback,
	useDeferredValue,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';

/**
 * Internal dependencies
 */
import AiIcon from '../../../routes/ai-home/ai-icon';
import { getErrorMessage } from '../../utils/errors';
import HeaderPeriodSelector from './components/HeaderPeriodSelector';
import LogDetailModal from './components/LogDetailModal';
import LogsTable from './components/LogsTable';
import {
	getDefaultLogsQuery,
	normalizeLogsQuery,
	serializeOperationSelection,
} from './query';
import SettingsPanel from './components/SettingsPanel';
import SourceUsage from './components/SourceUsage';
import SummaryCards from './components/SummaryCards';
import UsageLimitCard from './components/UsageLimitCard';
import type {
	FilterOptions,
	LocalizedSettings,
	LogEntry,
	LogSummary,
	LogsQuery,
	SourceUsage as SourceUsageEntry,
	SummaryPeriod,
} from './types';

const settings: LocalizedSettings =
	window.aiRequestLogsSettings ??
	( () => {
		throw new Error( 'aiRequestLogsSettings is not defined.' );
	} )();

const providerMetadata = settings.providerMetadata ?? {};
const connectorsUrl = settings.connectorsUrl;
const LOGS_QUERY_STORAGE_KEY = 'ai.requestLogs.query';
const INITIAL_FILTERS: FilterOptions = {
	...settings.initialState.filters,
	operations: settings.initialState.filters.operations ?? [],
};

apiFetch.use( apiFetch.createNonceMiddleware( settings.rest.nonce ) );
apiFetch.use( apiFetch.createRootURLMiddleware( settings.rest.root ) );

// Keeps this page's snackbars apart from global notices other scripts create.
const NOTICES_CONTEXT = 'ai-request-logs';

const adminNotices = document.getElementById( 'ai-request-logs-admin-notices' );
const attachAdminNotices = ( container: HTMLDivElement | null ) => {
	if ( container && adminNotices ) {
		container.appendChild( adminNotices );
	}
};

const showNotice = (
	status: 'success' | 'error' | 'warning',
	message: string
) =>
	dispatch( noticesStore ).createNotice( status, message, {
		type: 'snackbar',
		context: NOTICES_CONTEXT,
	} );

const PERIOD_OFFSETS_MS: Record< Exclude< SummaryPeriod, 'all' >, number > = {
	minute: 60 * 1000,
	hour: 60 * 60 * 1000,
	day: 24 * 60 * 60 * 1000,
	week: 7 * 24 * 60 * 60 * 1000,
	month: 30 * 24 * 60 * 60 * 1000,
};

/**
 * Resolves the GMT MySQL datetime that bounds the start of the selected period.
 * Returns null for 'all' (no time-based filter).
 */
const periodToDateFrom = ( period: SummaryPeriod ): string | null => {
	if ( period === 'all' ) {
		return null;
	}

	const since = new Date( Date.now() - PERIOD_OFFSETS_MS[ period ] );
	return since.toISOString().slice( 0, 19 ).replace( 'T', ' ' );
};

const getInitialLogsQuery = (): LogsQuery => {
	try {
		const persisted = window.localStorage.getItem( LOGS_QUERY_STORAGE_KEY );

		if ( ! persisted ) {
			return getDefaultLogsQuery();
		}

		return normalizeLogsQuery(
			JSON.parse( persisted ),
			INITIAL_FILTERS.operations
		);
	} catch {
		return getDefaultLogsQuery();
	}
};

const App: React.FC = () => {
	const [ summary, setSummary ] = useState< LogSummary >(
		settings.initialState.summary
	);
	const [ summaryPeriod, setSummaryPeriod ] =
		useState< SummaryPeriod >( 'day' );
	const [ summaryLoading, setSummaryLoading ] = useState( false );

	const [ logs, setLogs ] = useState< LogEntry[] >( [] );
	const [ logsLoading, setLogsLoading ] = useState( true );
	const [ totalPages, setTotalPages ] = useState( 1 );
	const [ total, setTotal ] = useState( 0 );
	const [ logsQuery, setLogsQuery ] =
		useState< LogsQuery >( getInitialLogsQuery );
	const [ sourceFilter, setSourceFilter ] =
		useState< SourceUsageEntry | null >( null );
	// Whether the source panel's failed count set the status filter.
	const [ sourceFailed, setSourceFailed ] = useState( false );
	const sourceKey = sourceFilter
		? ( sourceFilter.source ?? 'unattributed' )
		: '';
	const sourceName = sourceFilter?.name || __( 'Unattributed', 'ai' );
	const logsRequest = useRef< AbortController | null >( null );
	const logsSection = useRef< HTMLDivElement | null >( null );
	const serializedOperationSelection = serializeOperationSelection(
		logsQuery.operation
	);
	const hasOperationSelection = logsQuery.operation.length > 0;
	const deferredSearch = useDeferredValue( logsQuery.search );

	const [ filterOptions, setFilterOptions ] =
		useState< FilterOptions >( INITIAL_FILTERS );

	const [ selectedLog, setSelectedLog ] = useState< LogEntry | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ purging, setPurging ] = useState( false );

	useEffect( () => {
		// Like the source filter, the failed filter set from the source panel is not kept across page loads.
		const persistedQuery =
			sourceFailed && logsQuery.status === 'failed'
				? { ...logsQuery, status: '' }
				: logsQuery;

		try {
			window.localStorage.setItem(
				LOGS_QUERY_STORAGE_KEY,
				JSON.stringify( persistedQuery )
			);
		} catch {
			// Ignore localStorage persistence failures.
		}
	}, [ logsQuery, sourceFailed ] );

	const fetchSummary = useCallback( async ( period: SummaryPeriod ) => {
		setSummaryLoading( true );
		try {
			const response = await apiFetch< LogSummary >( {
				path: `${ settings.rest.routes.summary }?period=${ period }`,
			} );
			setSummary( response );
		} catch {
			showNotice( 'error', __( 'Unable to load summary data.', 'ai' ) );
		} finally {
			setSummaryLoading( false );
		}
	}, [] );

	const fetchLogs = useCallback( async () => {
		logsRequest.current?.abort();
		const controller = new AbortController();
		logsRequest.current = controller;
		setLogsLoading( true );

		try {
			const params = new URLSearchParams( {
				page: String( logsQuery.page ),
				per_page: String( logsQuery.perPage ),
			} );

			if ( logsQuery.type ) {
				params.append( 'type', logsQuery.type );
			}
			if ( sourceKey ) {
				params.append( 'source', sourceKey );
			}
			if ( logsQuery.status ) {
				params.append( 'status', logsQuery.status );
			}
			if ( logsQuery.provider ) {
				params.append( 'provider', logsQuery.provider );
			}
			if ( hasOperationSelection ) {
				params.append( 'operation', serializedOperationSelection );
			}
			if ( logsQuery.tokensFilter ) {
				params.append( 'tokens_filter', logsQuery.tokensFilter );
			}
			if ( logsQuery.userId ) {
				params.append( 'user_id', logsQuery.userId );
			}
			if ( deferredSearch ) {
				params.append( 'search', deferredSearch );
			}

			const dateFrom = periodToDateFrom( summaryPeriod );
			if ( dateFrom ) {
				params.append( 'date_from', dateFrom );
			}

			params.append( 'orderby', logsQuery.orderby );
			params.append( 'order', logsQuery.order.toUpperCase() );

			const response = await apiFetch< LogEntry[], false >( {
				path: `${ settings.rest.routes.logs }?${ params.toString() }`,
				parse: false,
				signal: controller.signal,
			} );

			const data = ( await response.json() ) as LogEntry[];

			if ( controller.signal.aborted ) {
				return;
			}

			setLogs( data );
			setTotal(
				parseInt( response.headers.get( 'X-WP-Total' ) || '0', 10 )
			);
			setTotalPages(
				parseInt( response.headers.get( 'X-WP-TotalPages' ) || '1', 10 )
			);
			setError( null );
		} catch ( apiError ) {
			if ( ! controller.signal.aborted ) {
				setError( getErrorMessage( apiError ) );
			}
		} finally {
			if ( ! controller.signal.aborted ) {
				setLogsLoading( false );
			}
		}
	}, [
		deferredSearch,
		logsQuery.page,
		logsQuery.perPage,
		logsQuery.provider,
		logsQuery.status,
		logsQuery.tokensFilter,
		logsQuery.type,
		logsQuery.userId,
		logsQuery.orderby,
		logsQuery.order,
		summaryPeriod,
		sourceKey,
		hasOperationSelection,
		serializedOperationSelection,
	] );

	const fetchFilters = useCallback( async () => {
		try {
			const response = await apiFetch< FilterOptions >( {
				path: settings.rest.routes.filters,
			} );

			const nextFilters = {
				...response,
				operations: response.operations ?? [],
			};

			setFilterOptions( nextFilters );
			setLogsQuery( ( previous ) =>
				normalizeLogsQuery( previous, nextFilters.operations )
			);
		} catch {
			showNotice(
				'error',
				__( 'Unable to load filter metadata.', 'ai' )
			);
		}
	}, [] );

	useEffect( () => {
		fetchFilters();
	}, [ fetchFilters ] );

	useEffect( () => {
		fetchLogs();
	}, [ fetchLogs ] );

	const handleSelectSource = (
		source: SourceUsageEntry,
		failed: boolean
	) => {
		setSourceFilter( source );
		setSourceFailed( failed );
		setLogsQuery( ( previous ) => ( {
			...getDefaultLogsQuery(),
			perPage: previous.perPage,
			orderby: previous.orderby,
			order: previous.order,
			fields: previous.fields,
			status: failed ? 'failed' : '',
		} ) );
		logsSection.current?.focus();
	};

	const handleClearSource = () => {
		setSourceFilter( null );
		setSourceFailed( false );
		setLogsQuery( ( previous ) => ( {
			...previous,
			page: 1,
			status: previous.status === 'failed' ? '' : previous.status,
		} ) );
		logsSection.current?.focus();
	};

	const handlePeriodChange = ( period: SummaryPeriod ) => {
		setSummaryPeriod( period );
		fetchSummary( period );
		// Reset to page 1 — a narrower period probably has fewer pages.
		setLogsQuery( ( previous ) => ( { ...previous, page: 1 } ) );
	};

	const handleDeleteLogs = async ( days: number ) => {
		setPurging( true );

		try {
			const response = await apiFetch< { deleted: number } >( {
				path: `${ settings.rest.routes.logs }?before_days=${ days }`,
				method: 'DELETE',
			} );
			const deleted = Number( response?.deleted ?? 0 );

			if ( days > 0 ) {
				// Reload the table so it shows the logs that remain. Going back to
				// the first page triggers a reload on its own.
				if ( logsQuery.page === 1 ) {
					fetchLogs();
				} else {
					setLogsQuery( ( previous ) => ( {
						...previous,
						page: 1,
					} ) );
				}

				showNotice(
					'success',
					deleted > 0
						? sprintf(
								/* translators: %s: Number of deleted log entries. */
								_n(
									'%s log entry has been deleted.',
									'%s log entries have been deleted.',
									deleted,
									'ai'
								),
								deleted.toLocaleString()
							)
						: __(
								'No logs older than the selected age were found.',
								'ai'
							)
				);
			} else {
				setLogs( [] );
				setTotal( 0 );
				setTotalPages( 1 );
				setLogsQuery( ( previous ) => ( {
					...previous,
					page: 1,
				} ) );

				showNotice(
					'success',
					__( 'All logs have been deleted.', 'ai' )
				);
			}

			fetchSummary( summaryPeriod );
			fetchFilters();
		} catch ( apiError ) {
			showNotice( 'error', getErrorMessage( apiError ) );
		} finally {
			setPurging( false );
		}
	};

	return (
		<Page
			className="ai-request-logs__page"
			visual={ <AiIcon /> }
			title={ __( 'AI Request Logs', 'ai' ) }
			subTitle={ __(
				'Detailed logs of every AI request made by the WordPress AI plugin.',
				'ai'
			) }
			actions={
				<HeaderPeriodSelector
					period={ summaryPeriod }
					onPeriodChange={ handlePeriodChange }
					loading={ summaryLoading }
				/>
			}
		>
			<div ref={ attachAdminNotices } />
			<div className="ai-request-logs__app">
				{ error && (
					<Notice status="error" onRemove={ () => setError( null ) }>
						{ error }
					</Notice>
				) }

				{ settings.usageLimit && (
					<UsageLimitCard usageLimit={ settings.usageLimit } />
				) }

				<SummaryCards summary={ summary } loading={ summaryLoading } />

				<SourceUsage
					sources={ summary.by_source ?? [] }
					onSelectSource={ handleSelectSource }
				/>

				<div className="ai-request-logs__main">
					<div
						ref={ logsSection }
						tabIndex={ -1 }
						role="region"
						aria-label={ __( 'Request logs', 'ai' ) }
						className="ai-request-logs__results"
					>
						{ sourceFilter && (
							<div className="ai-request-logs__source-filter">
								<span>
									{ logsQuery.status === 'failed'
										? sprintf(
												/* translators: %s: Request source name. */
												__(
													'Failed requests from %s',
													'ai'
												),
												sourceName
											)
										: sprintf(
												/* translators: %s: Request source name. */
												__( 'Source: %s', 'ai' ),
												sourceName
											) }
								</span>
								<Button
									variant="secondary"
									size="compact"
									onClick={ handleClearSource }
								>
									{ __( 'Clear source filter', 'ai' ) }
								</Button>
							</div>
						) }
						<LogsTable
							logs={ logs }
							filterOptions={ filterOptions }
							onViewLog={ setSelectedLog }
							loading={ logsLoading }
							totalPages={ totalPages }
							total={ total }
							query={ logsQuery }
							setQuery={ setLogsQuery }
							providerMetadata={ providerMetadata }
							connectorsUrl={ connectorsUrl }
							onRefresh={ () => {
								fetchLogs();
								fetchSummary( summaryPeriod );
							} }
						/>
					</div>

					<SettingsPanel
						// The table only counts the selected period, so also check
						// the filter options, which cover every stored log.
						hasLogs={ total > 0 || filterOptions.types.length > 0 }
						onDeleteLogs={ handleDeleteLogs }
						purging={ purging }
					/>
				</div>

				{ selectedLog && (
					<LogDetailModal
						log={ selectedLog }
						onClose={ () => setSelectedLog( null ) }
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

const mountNode = document.getElementById( 'ai-request-logs-root' );

if ( mountNode ) {
	const root = createRoot( mountNode );
	root.render( <App /> );
}
