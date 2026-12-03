/**
 * WordPress dependencies
 */
import { Button, Card, CardBody } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatNumber } from './SummaryCards';
import type { SourceUsage as SourceUsageEntry } from '../types';

interface SourceUsageProps {
	sources: SourceUsageEntry[];
	onSelectSource: ( source: SourceUsageEntry, failed: boolean ) => void;
}

const getTypeLabel = ( type: string ): string => {
	switch ( type ) {
		case 'plugin':
			return __( 'Plugin', 'ai' );
		case 'mu-plugin':
			return __( 'Must-use plugin', 'ai' );
		case 'theme':
			return __( 'Theme', 'ai' );
		case 'core':
			return __( 'Core', 'ai' );
		default:
			return '—';
	}
};

const SourceUsage: React.FC< SourceUsageProps > = ( {
	sources,
	onSelectSource,
} ) => {
	const headingId = useInstanceId(
		SourceUsage,
		'ai-request-logs-source-usage'
	);

	if ( sources.length === 0 ) {
		return null;
	}

	return (
		<Card className="ai-request-logs__card ai-request-logs__source-usage">
			<details>
				<summary className="ai-request-logs__source-toggle">
					<h2 id={ `${ headingId }-heading` }>
						{ __( 'Usage by source', 'ai' ) }
					</h2>
				</summary>
				<CardBody>
					<p
						id={ `${ headingId }-description` }
						className="ai-request-logs__source-description"
					>
						{ __(
							'Top 20 plugins, themes, and other sources by tokens used in the selected period. Requests without a detected source, including those logged before source tracking was added, are listed as Unattributed.',
							'ai'
						) }
					</p>
					<table
						className="ai-request-logs__source-table"
						aria-labelledby={ `${ headingId }-heading` }
						aria-describedby={ `${ headingId }-description` }
					>
						<thead>
							<tr>
								<th scope="col">{ __( 'Source', 'ai' ) }</th>
								<th scope="col">{ __( 'Type', 'ai' ) }</th>
								<th scope="col">{ __( 'Requests', 'ai' ) }</th>
								<th scope="col">{ __( 'Tokens', 'ai' ) }</th>
								<th scope="col">{ __( 'Failed', 'ai' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ sources.map( ( source ) => {
								const sourceName =
									source.name || __( 'Unattributed', 'ai' );
								const requests = formatNumber(
									source.requests
								);
								const failed = formatNumber( source.errors );
								const selectSource = () =>
									onSelectSource( source, false );

								return (
									<tr key={ source.source ?? 'unattributed' }>
										<th scope="row">
											<Button
												variant="link"
												onClick={ selectSource }
											>
												{ sourceName }
											</Button>
										</th>
										<td>{ getTypeLabel( source.type ) }</td>
										<td>
											<Button
												variant="link"
												onClick={ selectSource }
												aria-label={ sprintf(
													/* translators: 1: Number of requests, 2: Source name. */
													_n(
														'%1$s request from %2$s',
														'%1$s requests from %2$s',
														source.requests,
														'ai'
													),
													requests,
													sourceName
												) }
											>
												{ requests }
											</Button>
										</td>
										<td>
											{ formatNumber( source.tokens ) }
										</td>
										<td>
											<Button
												variant="link"
												onClick={ () =>
													onSelectSource(
														source,
														true
													)
												}
												aria-label={ sprintf(
													/* translators: 1: Number of failed requests, 2: Source name. */
													_n(
														'%1$s failed request from %2$s',
														'%1$s failed requests from %2$s',
														source.errors,
														'ai'
													),
													failed,
													sourceName
												) }
											>
												{ failed }
											</Button>
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				</CardBody>
			</details>
		</Card>
	);
};

export default SourceUsage;
