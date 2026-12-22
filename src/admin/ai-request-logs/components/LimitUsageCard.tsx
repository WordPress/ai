/**
 * WordPress dependencies
 */
import { Card, CardBody } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Meter } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { LIMIT_STATE_TONES } from '../status';
import type { LimitState } from '../status';

interface LimitUsageCardProps {
	/** Card heading. */
	title: string;
	/** Id for the heading, so a form in the card can be labelled by it. */
	headingId?: string;
	/** Status label shown next to the heading; nothing is shown when empty. */
	stateLabel?: string;
	/** Tokens used this month. */
	used: number;
	/** Monthly token limit; 0 means none, and hides the meter. */
	limit: number;
	/** Percentage of the limit at which administrators are warned. */
	threshold: number;
	/** Percentage of the limit used. */
	percent: number;
	state: LimitState;
	size?: 'small' | 'medium';
	/** Text between the heading and the meter. */
	description?: React.ReactNode;
	/** Content under the meter, such as the usage text or a form. */
	children: React.ReactNode;
}

/**
 * Card showing this month's token usage against a monthly limit, with a meter that marks the alert threshold.
 *
 * Shared by the usage card on AI Request Logs and the site-wide limit on AI Usage Limits.
 *
 * @param {LimitUsageCardProps} props Component props.
 */
const LimitUsageCard: React.FC< LimitUsageCardProps > = ( {
	title,
	headingId,
	stateLabel,
	used,
	limit,
	threshold,
	percent,
	state,
	size = 'medium',
	description,
	children,
} ) => (
	<Card
		className={ `ai-request-logs__usage-limit is-${ state }` }
		size={ size }
	>
		<CardBody>
			<div className="ai-request-logs__usage-limit-header">
				<h2 id={ headingId }>{ title }</h2>
				{ stateLabel && (
					<span
						className={ `ai-request-logs__limit-state is-${ state }` }
					>
						{ stateLabel }
					</span>
				) }
			</div>
			{ description }
			{ limit > 0 && (
				<Meter.Root
					className="ai-request-logs__usage-limit-meter"
					aria-label={ __( 'Tokens used this month', 'ai' ) }
					value={ Math.min( used, limit ) }
					max={ limit }
					getAriaValueText={ () =>
						sprintf(
							/* translators: %s: Percentage used. */
							__( '%s%% of the monthly token limit used', 'ai' ),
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
			) }
			{ children }
		</CardBody>
	</Card>
);

export default LimitUsageCard;
