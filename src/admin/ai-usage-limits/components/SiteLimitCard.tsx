/**
 * WordPress dependencies
 */
import { Button, TextControl } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import LimitUsageCard from '../../ai-request-logs/components/LimitUsageCard';
import { formatNumber } from '../../ai-request-logs/components/SummaryCards';
import { getLimitStateLabel } from '../../ai-request-logs/status';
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
	// An empty field means no limit, so there is no "0 turns it off" to explain.
	const [ limit, setLimit ] = useState(
		siteLimit.limit > 0 ? String( siteLimit.limit ) : ''
	);
	const [ threshold, setThreshold ] = useState(
		String( siteLimit.threshold )
	);
	const [ saving, setSaving ] = useState( false );
	const limitInputRef = useRef< HTMLInputElement >( null );

	const hasLimit = siteLimit.limit > 0;
	const parsedLimit = '' === limit.trim() ? 0 : parseWholeNumber( limit );
	const parsedThreshold = parseWholeNumber( threshold );
	// A typed limit must be at least 1; only an empty field means no limit.
	const isValid =
		( '' === limit.trim() || parsedLimit >= 1 ) &&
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

	const save = async ( newLimit: number, newThreshold: number ) => {
		setSaving( true );
		const saved = await onSave( newLimit, newThreshold );
		if ( saved ) {
			setLimit( newLimit > 0 ? String( newLimit ) : '' );
		}
		setSaving( false );

		return saved;
	};

	const removeLimit = async () => {
		// The button goes away with the limit, so focus moves to the empty field.
		if ( await save( 0, siteLimit.threshold ) ) {
			limitInputRef.current?.focus();
		}
	};

	return (
		<LimitUsageCard
			title={ __( 'Site-wide monthly token limit', 'ai' ) }
			headingId={ `${ id }-heading` }
			stateLabel={ hasLimit ? getLimitStateLabel( state ) : '' }
			used={ used }
			limit={ siteLimit.limit }
			threshold={ siteLimit.threshold }
			percent={ percent }
			state={ state }
			description={
				<p className="ai-request-logs__source-description">
					{ __(
						'Administrators get a notice and an email when AI requests on the whole site reach the alert threshold, and again when they exceed the limit. Requests are not blocked by default; to block a single plugin or theme, give it its own limit below. The limit counts the input and output tokens of every request, not the number of requests.',
						'ai'
					) }
				</p>
			}
		>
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
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( isValid && isChanged ) {
						save( parsedLimit, parsedThreshold );
					}
				} }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="number"
					min={ 1 }
					step={ 1 }
					label={ __( 'Monthly token limit', 'ai' ) }
					placeholder={ __( 'No limit', 'ai' ) }
					help={
						siteLimit.setInCode
							? __(
									'This limit is set in code with the wpai_monthly_token_limit filter, so it can’t be changed here.',
									'ai'
								)
							: __(
									'Tokens per calendar month for the whole site. Leave empty for no limit.',
									'ai'
								)
					}
					value={ limit }
					onChange={ setLimit }
					readOnly={ saving || siteLimit.setInCode }
					ref={ limitInputRef }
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
					readOnly={ saving }
				/>
				<div className="ai-usage-limits__form-actions">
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
					{ hasLimit && ! siteLimit.setInCode && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							isDestructive
							onClick={ removeLimit }
							disabled={ saving }
							accessibleWhenDisabled
						>
							{ __( 'Remove limit', 'ai' ) }
						</Button>
					) }
				</div>
			</form>
		</LimitUsageCard>
	);
};

export default SiteLimitCard;
