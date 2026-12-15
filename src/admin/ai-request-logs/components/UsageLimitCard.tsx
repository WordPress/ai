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
import type { UsageLimitStatus } from '../types';

interface UsageLimitCardProps {
	usageLimit: UsageLimitStatus;
}

const STATE_LABELS: Record< UsageLimitStatus[ 'state' ], string > = {
	ok: __( 'Within limit', 'ai' ),
	warning: __( 'Approaching limit', 'ai' ),
	exceeded: __( 'Limit exceeded', 'ai' ),
};

const STATE_TONES = {
	ok: 'success',
	warning: 'warning',
	exceeded: 'error',
} as const;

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
					<span className="ai-request-logs__usage-limit-state">
						{ blocking
							? __( 'Requests paused', 'ai' )
							: STATE_LABELS[ state ] }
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
							__( '%1$s%% used', 'ai' ),
							percent.toLocaleString()
						)
					}
				>
					<Meter.Track>
						<Meter.Indicator tone={ STATE_TONES[ state ] } />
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
					<a href={ usageLimit.settings_url }>
						{ __( 'Change limit', 'ai' ) }
					</a>
				</p>
			</CardBody>
		</Card>
	);
};

export default UsageLimitCard;
