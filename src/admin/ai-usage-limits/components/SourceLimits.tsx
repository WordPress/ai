/**
 * WordPress dependencies
 */
import { Card, CardBody, CardHeader } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import LimitCell from '../../ai-request-logs/components/LimitCell';
import { getTypeLabel } from '../../ai-request-logs/components/SourceUsage';
import { formatNumber } from '../../ai-request-logs/components/SummaryCards';
import { evaluateLimit } from '../evaluate';
import type { SourceLimitStatus, SourceMonthlyUsage } from '../types';

interface SourceLimitsProps {
	/** Sources that used tokens this month. */
	sources: SourceMonthlyUsage[];
	/** Sources with a limit. */
	limits: SourceLimitStatus[];
	/** Sources whose limit is set in code, so it can't be changed here. */
	sourcesSetInCode: string[];
	/** Percentage of a limit at which to warn. */
	threshold: number;
	/** Formatted date the monthly usage resets. */
	resetsOn: string;
	connectorApprovalUrl: string | null;
	onSaveLimit: ( source: string, limit: number ) => Promise< boolean >;
}

/**
 * Lists this month's sources and sources with a limit, each with a monthly token limit.
 *
 * @param {SourceLimitsProps} props Component props.
 */
const SourceLimits: React.FC< SourceLimitsProps > = ( {
	sources,
	limits,
	sourcesSetInCode,
	threshold,
	resetsOn,
	connectorApprovalUrl,
	onSaveLimit,
} ) => {
	const id = useInstanceId( SourceLimits, 'ai-usage-limits-sources' );

	const limitBySource = new Map(
		limits.map( ( status ) => [ status.source, status ] )
	);
	const listed = new Set( sources.map( ( source ) => source.source ) );
	const rows: SourceMonthlyUsage[] = [
		...sources,
		...limits.filter( ( status ) => ! listed.has( status.source ) ),
	];

	return (
		<Card className="ai-request-logs__card ai-request-logs__source-usage">
			<CardHeader>
				<h2 id={ `${ id }-heading` }>
					{ __( 'Monthly token limits by plugin or theme', 'ai' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<p
					id={ `${ id }-description` }
					className="ai-request-logs__source-description"
				>
					{ sprintf(
						/* translators: %s: Date the monthly limits reset. */
						__(
							'A plugin, theme, or core with a monthly token limit has its AI requests blocked once its requests use that many tokens (input and output) this month. Other sources are not affected. Lists every source that made AI requests this month, and every source with a limit. Limits reset on %s.',
							'ai'
						),
						resetsOn
					) }
					{ connectorApprovalUrl && (
						<>
							{ ' ' }
							<a href={ connectorApprovalUrl }>
								{ __(
									'Manage which plugins can use AI connectors',
									'ai'
								) }
							</a>
						</>
					) }
				</p>
				{ rows.length === 0 ? (
					<p>
						{ __(
							'No plugin or theme has made an AI request this month. Sources appear here after their first request.',
							'ai'
						) }
					</p>
				) : (
					<table
						className="ai-request-logs__source-table"
						aria-labelledby={ `${ id }-heading` }
						aria-describedby={ `${ id }-description` }
					>
						<thead>
							<tr>
								<th scope="col">{ __( 'Source', 'ai' ) }</th>
								<th scope="col">{ __( 'Type', 'ai' ) }</th>
								<th scope="col">
									{ __( 'Tokens this month', 'ai' ) }
								</th>
								<th scope="col">
									{ __( 'Monthly token limit', 'ai' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( source ) => {
								const limit =
									limitBySource.get( source.source )?.limit ??
									0;
								const name = source.name || source.source;

								return (
									<tr key={ source.source }>
										<th scope="row">{ name }</th>
										<td>{ getTypeLabel( source.type ) }</td>
										<td>{ formatNumber( source.used ) }</td>
										<td>
											<LimitCell
												limitKey={ source.source }
												name={ name }
												limit={ limit }
												usage={ evaluateLimit(
													source.used,
													limit,
													threshold
												) }
												help={ __(
													'Tokens per calendar month, counting input and output tokens.',
													'ai'
												) }
												setInCode={ sourcesSetInCode.includes(
													source.source
												) }
												onSaveLimit={ onSaveLimit }
											/>
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				) }
			</CardBody>
		</Card>
	);
};

export default SourceLimits;
