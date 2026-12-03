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
import { formatNumber } from '../../ai-request-logs/components/SummaryCards';
import { getLimitStateLabel } from '../../ai-request-logs/status';
import { evaluateLimit } from '../evaluate';
import type { RoleLimitsData, UserLimitStatus } from '../types';

interface RoleLimitsProps {
	limits: RoleLimitsData;
	/** Percentage of a limit at which to warn. */
	threshold: number;
	/** Formatted date the monthly usage resets. */
	resetsOn: string;
	onSaveLimit: ( role: string, limit: number ) => Promise< boolean >;
}

/**
 * Shows one user's monthly token limit and how much of it they used.
 *
 * @param {Object}          props           Component props.
 * @param {UserLimitStatus} props.user      User row.
 * @param {number}          props.threshold Percentage of a limit at which to warn.
 */
const UserLimit = ( {
	user,
	threshold,
}: {
	user: UserLimitStatus;
	threshold: number;
} ) => {
	if ( user.limit <= 0 ) {
		return <>{ __( 'No limit', 'ai' ) }</>;
	}

	const { percent, state } = evaluateLimit(
		user.used,
		user.limit,
		threshold
	);

	return (
		<div className="ai-request-logs__source-limit">
			<span>
				{ sprintf(
					/* translators: 1: Monthly token limit. 2: Percentage of the token limit used. */
					__( '%1$s tokens (%2$s%% used)', 'ai' ),
					formatNumber( user.limit ),
					percent.toLocaleString()
				) }
			</span>
			<span className={ `ai-request-logs__limit-state is-${ state }` }>
				{ getLimitStateLabel( state ) }
			</span>
		</div>
	);
};

/**
 * Sets a monthly token limit for each role, and lists the users who used the most tokens this month.
 *
 * @param {RoleLimitsProps} props Component props.
 */
const RoleLimits: React.FC< RoleLimitsProps > = ( {
	limits,
	threshold,
	resetsOn,
	onSaveLimit,
} ) => {
	const id = useInstanceId( RoleLimits, 'ai-usage-limits-roles' );

	return (
		<Card className="ai-request-logs__card ai-request-logs__source-usage ai-request-logs__role-limits">
			<CardHeader>
				<h2 id={ `${ id }-heading` }>
					{ __( 'Monthly token limits by role', 'ai' ) }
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
							'Each user in a role can use this many tokens (input and output) a month before their AI requests are blocked. The limit is per user, not shared by the role. Users with several roles get the highest limit, or none if any of their roles has none. Requests without a logged-in user, such as cron jobs, are not affected. Limits reset on %s.',
							'ai'
						),
						resetsOn
					) }
				</p>
				<table
					className="ai-request-logs__source-table"
					aria-labelledby={ `${ id }-heading` }
					aria-describedby={ `${ id }-description` }
				>
					<thead>
						<tr>
							<th scope="col">{ __( 'Role', 'ai' ) }</th>
							<th scope="col">
								{ __( 'Monthly token limit per user', 'ai' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ limits.roles.map( ( role ) => (
							<tr key={ role.role }>
								<th scope="row">{ role.name }</th>
								<td>
									<LimitCell
										limitKey={ role.role }
										name={ role.name }
										limit={ role.limit }
										help={ __(
											'Tokens per user per calendar month, counting input and output tokens. 0 removes the limit.',
											'ai'
										) }
										onSaveLimit={ onSaveLimit }
									/>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>

				<h3 id={ `${ id }-users-heading` }>
					{ __( 'Top users this month', 'ai' ) }
				</h3>
				{ limits.users.length === 0 ? (
					<p>
						{ __(
							'No logged-in user has made an AI request this month.',
							'ai'
						) }
					</p>
				) : (
					<table
						className="ai-request-logs__source-table"
						aria-labelledby={ `${ id }-users-heading` }
					>
						<thead>
							<tr>
								<th scope="col">{ __( 'User', 'ai' ) }</th>
								<th scope="col">{ __( 'Roles', 'ai' ) }</th>
								<th scope="col">
									{ __( 'Tokens this month', 'ai' ) }
								</th>
								<th scope="col">
									{ __( 'Monthly token limit', 'ai' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ limits.users.map( ( user ) => (
								<tr key={ user.user_id }>
									<th scope="row">{ user.name }</th>
									<td>{ user.roles.join( ', ' ) || '—' }</td>
									<td>{ formatNumber( user.used ) }</td>
									<td>
										<UserLimit
											user={ user }
											threshold={ threshold }
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</CardBody>
		</Card>
	);
};

export default RoleLimits;
