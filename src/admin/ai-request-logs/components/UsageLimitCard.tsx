/**
 * WordPress dependencies
 */
import { Card, CardBody } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';
import { Meter } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { getLimitStateLabel, LIMIT_STATE_TONES } from '../status';
import type { UsageLimitStatus } from '../types';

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
		<Card
			className={ `ai-request-logs__usage-limit is-${ state }` }
			size="small"
		>
			<CardBody>
				<div className="ai-request-logs__usage-limit-header">
					<h2>{ __( 'Monthly token limit', 'ai' ) }</h2>
					<span
						className={ `ai-request-logs__limit-state is-${ state }` }
					>
						{ blocking
							? __( 'Requests paused', 'ai' )
							: getLimitStateLabel( state ) }
					</span>
				</div>
				<Meter.Root
					className="ai-request-logs__usage-limit-meter"
					aria-label={ __( 'Tokens used this month', 'ai' ) }
					value={ Math.min( used, limit ) }
					max={ limit }
					getAriaValueText={ () =>
						sprintf(
							/* translators: 1: Percentage used. */
							__(
								'%1$s%% of the monthly token limit used',
								'ai'
							),
							percent.toLocaleString()
						)
					}
				>
					<Meter.Track>
						<Meter.Indicator tone={ LIMIT_STATE_TONES[ state ] } />
						<span
							className="ai-request-logs__usage-limit-marker"
							style={ { left: `${ threshold }%` } }
						/>
					</Meter.Track>
				</Meter.Root>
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
			</CardBody>
		</Card>
	);
};

export default UsageLimitCard;
