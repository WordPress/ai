/**
 * WordPress dependencies
 */
import { Button, Popover } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import {
	DataViews,
	type View,
	type Operator,
	type Filter,
	type ViewTable,
} from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';
import { useCallback, useMemo, useState } from '@wordpress/element';
import { rotateRight } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import type { ProviderMetadata } from '../../types/providers';
import { DEFAULT_VIEW_FIELDS } from '../query';
import { getStatusLabel } from '../status';
import type { FilterOptions, LogEntry, LogsQuery } from '../types';

interface LogsTableProps {
	logs: LogEntry[];
	filterOptions: FilterOptions;
	onViewLog: ( log: LogEntry ) => void;
	loading: boolean;
	totalPages: number;
	total: number;
	query: LogsQuery;
	setQuery: React.Dispatch< React.SetStateAction< LogsQuery > >;
	providerMetadata: Record< string, ProviderMetadata >;
	connectorsUrl: string;
	onRefresh: () => void;
}

/**
 * View-only properties that DataViews manages but are not part of the API
 * query. These are tracked separately to survive the query round-trip.
 */
interface ViewConfig {
	filters: Filter[];
	fields: string[];
	layout: NonNullable< ViewTable[ 'layout' ] >;
}

const formatTimestamp = ( timestamp: string ): string => {
	const { formats } = getSettings();
	return dateI18n( `${ formats.date } ${ formats.time }`, timestamp + 'Z' );
};

const formatDuration = ( ms: number | null ): string => {
	if ( null === ms ) {
		return '-';
	}

	if ( ms < 1000 ) {
		return `${ ms }ms`;
	}

	return `${ ( ms / 1000 ).toFixed( 1 ) }s`;
};

const formatTokens = ( tokens: number | null ): string => {
	if ( null === tokens ) {
		return '-';
	}

	if ( tokens >= 1000 ) {
		return `${ ( tokens / 1000 ).toFixed( 1 ) }K`;
	}

	return tokens.toLocaleString();
};

const formatTokensPerSecond = ( value: number | null ): string => {
	if ( null === value ) {
		return '-';
	}

	if ( value >= 1000 ) {
		return `${ ( value / 1000 ).toFixed( 1 ) }K`;
	}

	return value.toFixed( 1 );
};

const getStatusClass = ( status: string ): string => {
	switch ( status ) {
		case 'success':
			return 'ai-request-logs__status--success';
		case 'error':
			return 'ai-request-logs__status--error';
		case 'timeout':
			return 'ai-request-logs__status--timeout';
		case 'denied':
			return 'ai-request-logs__status--denied';
		default:
			return '';
	}
};

const formatSelectLabel = ( value: string ): string =>
	value
		.split( '_' )
		.map( ( part ) => part.charAt( 0 ).toUpperCase() + part.slice( 1 ) )
		.join( ' ' );

const getRequestKind = ( entry: LogEntry ): string => {
	const raw = entry.context?.request_kind;

	if ( typeof raw === 'string' ) {
		return raw;
	}

	// Agent rows record tool calls and proposal events, not generations.
	return 'agent' === entry.type ? 'agent' : 'text';
};

const getSourceLabel = ( entry: LogEntry ): string | null => {
	const source = entry.context?.source;

	if ( ! source || typeof source !== 'object' ) {
		return null;
	}

	const sourceName =
		'name' in source && typeof source.name === 'string'
			? source.name
			: null;
	const sourceType =
		'type' in source && typeof source.type === 'string'
			? source.type
			: null;

	if ( sourceName && sourceType ) {
		return `${ sourceName } (${ sourceType })`;
	}

	return sourceName ?? sourceType ?? null;
};

/**
 * Builds the initial filters array from a persisted LogsQuery so the
 * DataViews chip UI reflects saved filter state on first render.
 *
 * @param query Persisted logs query.
 */
const buildFiltersFromQuery = ( query: LogsQuery ): Filter[] => {
	const filters: Filter[] = [];

	if ( query.type ) {
		filters.push( {
			field: 'type',
			operator: 'is' as Operator,
			value: query.type,
		} );
	}
	if ( query.status ) {
		filters.push( {
			field: 'status',
			operator: 'is' as Operator,
			value: query.status,
		} );
	}
	if ( query.provider ) {
		filters.push( {
			field: 'provider',
			operator: 'is' as Operator,
			value: query.provider,
		} );
	}
	if ( query.operation.length > 0 ) {
		filters.push( {
			field: 'operation',
			operator: 'isAny' as Operator,
			value: query.operation,
		} );
	}
	if ( query.tokensFilter ) {
		filters.push( {
			field: 'tokensFilter',
			operator: 'is' as Operator,
			value: query.tokensFilter,
		} );
	}
	if ( query.userId ) {
		filters.push( {
			field: 'user_id',
			operator: 'is' as Operator,
			value: query.userId,
		} );
	}

	return filters;
};

/**
 * Extracts a string filter value, returning an empty string when the
 * filter is absent or has no concrete value (e.g. just opened, value
 * is still `undefined`).
 *
 * @param filters Active DataViews filters.
 * @param field   Field id to look up.
 */
const extractStringFilter = ( filters: Filter[], field: string ): string => {
	const f = filters.find( ( item ) => item.field === field );
	return typeof f?.value === 'string' ? f.value : '';
};

/**
 * Translates the DataViews view state into the LogsQuery shape
 * consumed by the parent's REST fetcher.
 *
 * @param view Current DataViews view object.
 */
const viewToQuery = ( view: View ): LogsQuery => {
	const filters = view.filters ?? [];
	const operationFilter = filters.find( ( f ) => f.field === 'operation' );

	let operations: string[];
	if ( operationFilter && Array.isArray( operationFilter.value ) ) {
		operations = operationFilter.value as string[];
	} else if ( operationFilter && typeof operationFilter.value === 'string' ) {
		operations = [ operationFilter.value ];
	} else {
		operations = [];
	}

	const sortField = view.sort?.field ?? 'timestamp';
	const sortDir = view.sort?.direction === 'asc' ? 'asc' : 'desc';

	return {
		page: ( view.page ?? 1 ) || 1,
		perPage: view.perPage ?? 25,
		search: ( view.search ?? '' ) || '',
		type: extractStringFilter( filters, 'type' ),
		status: extractStringFilter( filters, 'status' ),
		provider: extractStringFilter( filters, 'provider' ),
		operation: operations,
		tokensFilter: extractStringFilter( filters, 'tokensFilter' ),
		userId: extractStringFilter( filters, 'user_id' ),
		orderby: typeof sortField === 'string' ? sortField : 'timestamp',
		order: sortDir,
		fields: view.fields ?? [ ...DEFAULT_VIEW_FIELDS ],
	};
};

/**
 * Combines the LogsQuery (API-relevant state) with the ViewConfig
 * (UI-only state) into a complete DataViews View object.
 *
 * @param query      Current API query state.
 * @param viewConfig UI-only view configuration.
 */
const queryToView = ( query: LogsQuery, viewConfig: ViewConfig ): View => {
	const appliedFilters = new Map(
		buildFiltersFromQuery( query ).map( ( filter ) => [
			filter.field,
			filter,
		] )
	);
	// Preserve the order of filter chips and keep newly opened filters visible.
	const filters = viewConfig.filters.flatMap( ( filter ) => {
		const applied = appliedFilters.get( filter.field );
		if ( applied ) {
			appliedFilters.delete( filter.field );
			return [ applied ];
		}

		const isEmpty =
			filter.value === undefined ||
			( Array.isArray( filter.value ) && filter.value.length === 0 );
		return isEmpty ? [ filter ] : [];
	} );

	return {
		type: 'table' as const,
		search: query.search,
		filters: [ ...filters, ...appliedFilters.values() ],
		page: query.page,
		perPage: query.perPage,
		sort: {
			field: query.orderby,
			direction: query.order,
		},
		fields: query.fields,
		layout: viewConfig.layout,
	};
};

interface ProviderCellProps {
	provider: string | null;
	model: string | null;
	metadata: ProviderMetadata | undefined;
	connectorsUrl: string;
}

const renderProviderLogo = ( metadata: ProviderMetadata ): JSX.Element =>
	metadata.logo ? (
		<img
			src={ metadata.logo }
			alt=""
			aria-hidden="true"
			className="ai-provider-logo"
		/>
	) : (
		<span
			aria-hidden="true"
			className="ai-provider-logo ai-provider-logo--initial"
		>
			{ metadata.name.charAt( 0 ).toUpperCase() }
		</span>
	);

const ProviderCell: React.FC< ProviderCellProps > = ( {
	provider,
	model,
	metadata,
	connectorsUrl,
} ) => {
	const [ isPopoverVisible, setIsPopoverVisible ] = useState( false );
	const popoverId = useInstanceId(
		ProviderCell,
		'ai-request-logs-provider-popover'
	);

	if ( ! provider && ! model ) {
		return <span className="ai-request-logs__cell-muted">-</span>;
	}

	if ( ! metadata ) {
		return (
			<div className="ai-request-logs__provider-cell">
				<div className="ai-request-logs__provider-row">
					{ provider && (
						<span className="ai-request-logs__provider-name">
							{ provider }
						</span>
					) }
				</div>
				{ model && (
					<div className="ai-request-logs__model-row">{ model }</div>
				) }
			</div>
		);
	}

	return (
		<button
			type="button"
			className="ai-request-logs__provider-cell ai-request-logs__provider-trigger"
			onClick={ () => setIsPopoverVisible( ( prev ) => ! prev ) }
			aria-haspopup="dialog"
			aria-expanded={ isPopoverVisible }
			aria-controls={ popoverId }
		>
			<span className="ai-request-logs__provider-row">
				<span className="ai-request-logs__provider-icon">
					{ renderProviderLogo( metadata ) }
				</span>
				<span className="ai-request-logs__provider-name">
					{ metadata.name }
				</span>
			</span>
			{ model && (
				<span className="ai-request-logs__model-row">{ model }</span>
			) }
			{ isPopoverVisible && (
				<Popover
					id={ popoverId }
					role="dialog"
					aria-label={ sprintf(
						/* translators: %s: AI provider name. */
						__( '%s connection details', 'ai' ),
						metadata.name
					) }
					placement="bottom-start"
					noArrow={ false }
					offset={ 8 }
					className="ai-request-logs__provider-popover"
					onClose={ () => setIsPopoverVisible( false ) }
				>
					<div className="ai-request-logs__popover-content">
						<div className="ai-request-logs__popover-header">
							<span className="ai-request-logs__popover-icon">
								{ renderProviderLogo( metadata ) }
							</span>
							<span className="ai-request-logs__popover-title">
								{ metadata.name }
							</span>
							<span className="ai-request-logs__popover-badge">
								{ metadata.type === 'client'
									? __( 'Local', 'ai' )
									: __( 'Cloud', 'ai' ) }
							</span>
						</div>
						{ model && (
							<div className="ai-request-logs__popover-model">
								{ model }
							</div>
						) }
						<div className="ai-request-logs__popover-links">
							{ metadata.url && (
								<a
									href={ metadata.url }
									target="_blank"
									rel="noopener noreferrer"
									className="ai-request-logs__popover-link"
								>
									{ __( 'API Key Settings', 'ai' ) }
								</a>
							) }
							<a
								href={ connectorsUrl }
								className="ai-request-logs__popover-link"
							>
								{ __( 'Manage Connectors', 'ai' ) }
							</a>
						</div>
					</div>
				</Popover>
			) }
		</button>
	);
};

const LogsTable: React.FC< LogsTableProps > = ( {
	logs,
	filterOptions,
	onViewLog,
	loading,
	totalPages,
	total,
	query,
	setQuery,
	providerMetadata,
	connectorsUrl,
	onRefresh,
} ) => {
	const [ viewConfig, setViewConfig ] = useState< ViewConfig >( () => ( {
		filters: buildFiltersFromQuery( query ),
		fields: [ ...DEFAULT_VIEW_FIELDS ],
		layout: {},
	} ) );

	const view = useMemo(
		() => queryToView( query, viewConfig ),
		[ query, viewConfig ]
	);

	const onChangeView = useCallback(
		( nextView: View ) => {
			const nextLayout =
				( 'layout' in nextView && nextView.layout ) || {};

			setViewConfig( {
				filters: nextView.filters ?? [],
				fields: nextView.fields ?? [ ...DEFAULT_VIEW_FIELDS ],
				layout: nextLayout,
			} );

			setQuery( viewToQuery( nextView ) );
		},
		[ setQuery ]
	);

	const fields = useMemo(
		() => [
			{
				id: 'timestamp',
				label: __( 'Time', 'ai' ),
				enableSorting: true,
				enableHiding: false,
				render: ( { item }: { item: LogEntry } ) => (
					<span className="ai-request-logs__cell--time">
						{ formatTimestamp( item.timestamp ) }
					</span>
				),
			},
			{
				id: 'operation',
				label: __( 'Operation', 'ai' ),
				enableSorting: true,
				elements: ( filterOptions.operations ?? [] ).map(
					( value ) => ( {
						label: value,
						value,
					} )
				),
				filterBy: {
					operators: [ 'isAny' as const ],
				},
				render: ( { item }: { item: LogEntry } ) => {
					const sourceLabel = getSourceLabel( item );
					return (
						<div className="ai-request-logs__operation">
							<div className="ai-request-logs__operation-primary">
								<code>{ item.operation }</code>
								<span
									className={ `ai-request-logs__kind ai-request-logs__kind--${ getRequestKind(
										item
									) }` }
								>
									{ formatSelectLabel(
										getRequestKind( item )
									) }
								</span>
							</div>
							{ ( sourceLabel || item.error_message ) && (
								<div className="ai-request-logs__operation-secondary">
									{ sourceLabel && (
										<span className="ai-request-logs__source-preview">
											{ sourceLabel }
										</span>
									) }
									{ item.error_message && (
										<span className="ai-request-logs__error-preview">
											{ item.error_message.substring(
												0,
												80
											) }
											{ item.error_message.length > 80
												? '…'
												: '' }
										</span>
									) }
								</div>
							) }
						</div>
					);
				},
			},
			{
				id: 'type',
				label: __( 'Type', 'ai' ),
				enableSorting: true,
				enableHiding: false,
				elements: filterOptions.types.map( ( value ) => ( {
					label: formatSelectLabel( value ),
					value,
				} ) ),
				filterBy: {
					operators: [ 'is' as const ],
				},
				render: ( { item }: { item: LogEntry } ) => (
					<span>{ formatSelectLabel( item.type ) }</span>
				),
			},
			{
				id: 'provider',
				label: __( 'Provider / Model', 'ai' ),
				enableSorting: false,
				elements: filterOptions.providers.map( ( value ) => ( {
					label: value,
					value,
				} ) ),
				filterBy: {
					operators: [ 'is' as const ],
				},
				getValue: ( { item }: { item: LogEntry } ) =>
					item.provider ?? '',
				render: ( { item }: { item: LogEntry } ) => (
					<ProviderCell
						provider={ item.provider }
						model={ item.model }
						metadata={
							item.provider
								? providerMetadata[ item.provider ]
								: undefined
						}
						connectorsUrl={ connectorsUrl }
					/>
				),
			},
			{
				id: 'tokens_total',
				label: __( 'Tokens', 'ai' ),
				enableSorting: true,
				getValue: ( { item }: { item: LogEntry } ) =>
					item.tokens_total ?? 0,
				render: ( { item }: { item: LogEntry } ) => (
					<div className="ai-request-logs__metric">
						<span>{ formatTokens( item.tokens_total ) }</span>
						<span className="ai-request-logs__metric-secondary">
							{ sprintf(
								/* translators: %s: tokens per second. */
								__( '%s/s', 'ai' ),
								formatTokensPerSecond( item.tokens_per_second )
							) }
						</span>
					</div>
				),
			},
			{
				id: 'tokensFilter',
				label: __( 'Token Range', 'ai' ),
				enableSorting: false,
				enableHiding: false,
				elements: [
					{
						label: __( 'Has Tokens (> 0)', 'ai' ),
						value: 'gt:0',
					},
					{
						label: __( '< 100 tokens', 'ai' ),
						value: 'lt:100',
					},
					{
						label: __( '< 500 tokens', 'ai' ),
						value: 'lt:500',
					},
					{
						label: __( '< 1K tokens', 'ai' ),
						value: 'lt:1000',
					},
					{
						label: __( '< 5K tokens', 'ai' ),
						value: 'lt:5000',
					},
					{
						label: __( '> 1K tokens', 'ai' ),
						value: 'gt:1000',
					},
					{
						label: __( '> 5K tokens', 'ai' ),
						value: 'gt:5000',
					},
					{
						label: __( '> 10K tokens', 'ai' ),
						value: 'gt:10000',
					},
					{
						label: __( 'No Tokens', 'ai' ),
						value: 'none',
					},
				],
				filterBy: {
					operators: [ 'is' as const ],
				},
				render: () => null,
			},
			{
				id: 'duration_ms',
				label: __( 'Duration', 'ai' ),
				enableSorting: true,
				getValue: ( { item }: { item: LogEntry } ) =>
					item.duration_ms ?? 0,
				render: ( { item }: { item: LogEntry } ) => (
					<span>{ formatDuration( item.duration_ms ) }</span>
				),
			},
			{
				id: 'status',
				label: __( 'Status', 'ai' ),
				enableSorting: true,
				elements: Array.from(
					new Set( [ ...filterOptions.statuses, 'failed' ] )
				).map( ( value ) => ( {
					label: getStatusLabel( value ),
					value,
				} ) ),
				filterBy: {
					operators: [ 'is' as const ],
				},
				render: ( { item }: { item: LogEntry } ) => (
					<span
						className={ `ai-request-logs__status ${ getStatusClass(
							item.status
						) }` }
					>
						{ getStatusLabel( item.status ) }
					</span>
				),
			},
			{
				id: 'user_id',
				label: __( 'User', 'ai' ),
				enableSorting: false,
				enableHiding: false,
				elements: filterOptions.users ?? [],
				filterBy: {
					operators: [ 'is' as const ],
				},
				render: () => null,
			},
		],
		[ filterOptions, providerMetadata, connectorsUrl ]
	);

	const actions = useMemo(
		() => [
			{
				id: 'view-detail',
				label: __( 'View details', 'ai' ),
				isPrimary: true,
				callback: ( items: LogEntry[] ) => {
					if ( items[ 0 ] ) {
						onViewLog( items[ 0 ] );
					}
				},
			},
		],
		[ onViewLog ]
	);

	const paginationInfo = useMemo(
		() => ( {
			totalItems: total,
			totalPages,
		} ),
		[ total, totalPages ]
	);

	const defaultLayouts = useMemo(
		() => ( {
			table: {},
		} ),
		[]
	);

	return (
		<div className="ai-request-logs__dataviews-wrap">
			<DataViews
				data={ logs }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				actions={ actions }
				header={
					<Button
						className="ai-request-logs__refresh-button"
						icon={ rotateRight }
						label={ __( 'Refresh', 'ai' ) }
						showTooltip
						size="compact"
						onClick={ onRefresh }
						disabled={ loading }
					/>
				}
				paginationInfo={ paginationInfo }
				getItemId={ ( item: LogEntry ) => item.id }
				isLoading={ loading }
				defaultLayouts={ defaultLayouts }
			/>
		</div>
	);
};

export default LogsTable;
