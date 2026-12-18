/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	TextControl,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Meter } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { formatNumber } from '../../ai-request-logs/components/SummaryCards';
import {
	getLimitStateLabel,
	LIMIT_STATE_TONES,
} from '../../ai-request-logs/status';
import { evaluateLimit } from '../evaluate';
import type { SiteLimit } from '../types';

interface SiteLimitCardProps {
	siteLimit: SiteLimit;
	/** Formatted date the monthly usage resets. */
	resetsOn: string;
	onSave: ( limit: number, threshold: number ) => Promise< boolean >;
}

/**
 * Parses a whole number typed into a field.
 *
 * @param value Field value.
 * @return The number, or NaN when the field does not hold a whole number.
 */
const parseWholeNumber = ( value: string ): number =>
	/^\d+$/.test( value.trim() ) ? parseInt( value, 10 ) : NaN;

/**
 * Shows this month's usage against the site-wide token limit, with a form to change the limit and alert threshold.
 *
 * @param {SiteLimitCardProps} props Component props.
 */
const SiteLimitCard: React.FC< SiteLimitCardProps > = ( {
	siteLimit,
	resetsOn,
	onSave,
} ) => {
	const id = useInstanceId( SiteLimitCard, 'ai-usage-limits-site' );
	const [ limit, setLimit ] = useState( String( siteLimit.limit ) );
	const [ threshold, setThreshold ] = useState(
		String( siteLimit.threshold )
	);
	const [ saving, setSaving ] = useState( false );

	const parsedLimit = parseWholeNumber( limit );
	const parsedThreshold = parseWholeNumber( threshold );
	const isValid =
		Number.isFinite( parsedLimit ) &&
		parsedThreshold >= 1 &&
		parsedThreshold <= 100;
	const isChanged =
		parsedLimit !== siteLimit.limit ||
		parsedThreshold !== siteLimit.threshold;

	const { used, percent, state } = evaluateLimit(
		siteLimit.used,
		siteLimit.limit,
		siteLimit.threshold
	);
	const hasLimit = siteLimit.limit > 0;

	return (
		<Card
			className={ `ai-request-logs__card ai-request-logs__usage-limit is-${ state }` }
		>
			<CardHeader>
				<h2 id={ `${ id }-heading` }>
					{ __( 'Site-wide monthly token limit', 'ai' ) }
				</h2>
				{ hasLimit && (
					<span
						className={ `ai-request-logs__limit-state is-${ state }` }
					>
						{ getLimitStateLabel( state ) }
					</span>
				) }
			</CardHeader>
			<CardBody>
				<p className="ai-request-logs__source-description">
					{ __(
						'Administrators get a notice and an email when AI requests on the whole site reach the alert threshold, and again when they exceed the limit. Requests are not blocked by default; to block a single plugin or theme, give it its own limit below. The limit counts the input and output tokens of every request, not the number of requests.',
						'ai'
					) }
				</p>
				{ hasLimit && (
					<Meter.Root
						className="ai-request-logs__usage-limit-meter"
						aria-label={ __( 'Tokens used this month', 'ai' ) }
						value={ Math.min( used, siteLimit.limit ) }
						max={ siteLimit.limit }
						getAriaValueText={ () =>
							sprintf(
								/* translators: %s: Percentage used. */
								__(
									'%s%% of the monthly token limit used',
									'ai'
								),
								percent.toLocaleString()
							)
						}
					>
						<Meter.Track>
							<Meter.Indicator
								tone={ LIMIT_STATE_TONES[ state ] }
							/>
							<span
								className="ai-request-logs__usage-limit-marker"
								style={ { left: `${ siteLimit.threshold }%` } }
							/>
						</Meter.Track>
					</Meter.Root>
				) }
				<p className="ai-request-logs__usage-limit-text">
					{ hasLimit
						? sprintf(
								/* translators: 1: Tokens used. 2: Monthly token limit. 3: Percentage used. 4: Date usage resets. */
								__(
									'%1$s of %2$s tokens used this month (%3$s%%). Resets on %4$s.',
									'ai'
								),
								formatNumber( used ),
								formatNumber( siteLimit.limit ),
								percent.toLocaleString(),
								resetsOn
							)
						: sprintf(
								/* translators: 1: Tokens used. 2: Date usage resets. */
								__(
									'%1$s tokens used this month. No site-wide limit is set. Resets on %2$s.',
									'ai'
								),
								formatNumber( used ),
								resetsOn
							) }
				</p>
				<form
					className="ai-usage-limits__form"
					aria-labelledby={ `${ id }-heading` }
					onSubmit={ async ( event ) => {
						event.preventDefault();
						if ( ! isValid || ! isChanged ) {
							return;
						}
						setSaving( true );
						await onSave( parsedLimit, parsedThreshold );
						setSaving( false );
					} }
				>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="number"
						min={ 0 }
						step={ 1 }
						label={ __( 'Monthly token limit', 'ai' ) }
						help={ __(
							'Tokens per calendar month for the whole site. 0 turns the limit off.',
							'ai'
						) }
						value={ limit }
						onChange={ setLimit }
						disabled={ saving }
					/>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="number"
						min={ 1 }
						max={ 100 }
						step={ 1 }
						label={ __(
							'Alert threshold (% of the token limit)',
							'ai'
						) }
						help={ __(
							'Warn when usage reaches this percentage of the site-wide limit, or of a plugin or theme’s own limit. For example, 80 warns at 80,000 tokens when the limit is 100,000.',
							'ai'
						) }
						value={ threshold }
						onChange={ setThreshold }
						disabled={ saving }
					/>
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ saving }
						disabled={ saving || ! isValid || ! isChanged }
						accessibleWhenDisabled
					>
						{ __( 'Save', 'ai' ) }
					</Button>
				</form>
			</CardBody>
		</Card>
	);
};

export default SiteLimitCard;
