/**
 * WordPress dependencies
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getLimitStateLabel } from '../status';
import type { UsageLimitStatus } from '../types';
import LimitUsageCard from './LimitUsageCard';

interface UsageLimitCardProps {
	usageLimit: UsageLimitStatus;
}

/**
 * Shows this month's token usage against the monthly limit.
 *
 * @param {UsageLimitCardProps} props            Component props.
 * @param {UsageLimitStatus}    props.usageLimit Usage status from the server.
 */
const UsageLimitCard: React.FC< UsageLimitCardProps > = ( { usageLimit } ) => {
	const {
		limit,
		used,
		percent,
		threshold,
		state,
		resets_at: resetsAt,
		blocking,
	} = usageLimit;
	const resetsOn = dateI18n( getSettings().formats.date, resetsAt );

	return (
		<LimitUsageCard
			title={ __( 'Monthly token limit', 'ai' ) }
			stateLabel={
				blocking
					? __( 'Requests paused', 'ai' )
					: getLimitStateLabel( state )
			}
			used={ used }
			limit={ limit }
			threshold={ threshold }
			percent={ percent }
			state={ state }
			size="small"
		>
			<p className="ai-request-logs__usage-limit-text">
				{ sprintf(
					/* translators: 1: Tokens used. 2: Monthly token limit. 3: Percentage used. 4: Date usage resets. */
					__(
						'%1$s of %2$s tokens used (%3$s%%). Resets on %4$s.',
						'ai'
					),
					used.toLocaleString(),
					limit.toLocaleString(),
					percent.toLocaleString(),
					resetsOn
				) }{ ' ' }
				{ blocking &&
					sprintf(
						/* translators: %s: Date usage resets. */
						__( 'AI requests are paused until %s.', 'ai' ),
						resetsOn
					) }{ ' ' }
				{ __(
					'Counts the input and output tokens of every AI request, not the number of requests.',
					'ai'
				) }{ ' ' }
				<a href={ usageLimit.settings_url }>
					{ __( 'Change token limit', 'ai' ) }
				</a>
			</p>
		</LimitUsageCard>
	);
};

export default UsageLimitCard;
