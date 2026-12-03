/**
 * WordPress dependencies
 */
import { Button, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getLimitStateLabel } from '../status';
import { formatNumber } from './SummaryCards';
import type { LimitState } from '../status';

export interface LimitUsage {
	used: number;
	percent: number;
	state: LimitState;
}

interface LimitCellProps {
	/** Key the limit is saved under, such as a source key or a role slug. */
	limitKey: string;
	/** Name read out in labels, such as a plugin or role name. */
	name: string;
	/** Current monthly token limit; 0 means none. */
	limit: number;
	/** This month's usage against the limit, when it is tracked for this row. */
	usage?: LimitUsage | undefined;
	/** Help text under the input. */
	help: string;
	onSaveLimit: ( key: string, limit: number ) => Promise< boolean >;
}

/**
 * Shows a monthly token limit, with an inline form to set, change, or remove it.
 *
 * @param {LimitCellProps} props Component props.
 */
const LimitCell: React.FC< LimitCellProps > = ( {
	limitKey,
	name,
	limit,
	usage,
	help,
	onSaveLimit,
} ) => {
	const [ editing, setEditing ] = useState( false );
	const [ value, setValue ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	const startEditing = () => {
		setValue( limit > 0 ? String( limit ) : '' );
		setEditing( true );
	};

	const save = async ( newLimit: number ) => {
		setSaving( true );
		const saved = await onSaveLimit( limitKey, newLimit );
		setSaving( false );

		if ( saved ) {
			setEditing( false );
		}
	};

	if ( editing ) {
		const parsed = parseInt( value, 10 );
		const isValid = Number.isFinite( parsed ) && parsed >= 0;

		return (
			<form
				className="ai-request-logs__source-limit-form"
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( isValid ) {
						save( parsed );
					}
				} }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="number"
					min={ 0 }
					step={ 1 }
					label={ sprintf(
						/* translators: %s: Plugin, theme, core, or role name. */
						__( 'Monthly token limit for %s', 'ai' ),
						name
					) }
					hideLabelFromVision
					help={ help }
					value={ value }
					onChange={ setValue }
					disabled={ saving }
				/>
				<Button
					variant="primary"
					size="compact"
					type="submit"
					isBusy={ saving }
					disabled={ saving || ! isValid }
				>
					{ __( 'Save', 'ai' ) }
				</Button>
				<Button
					variant="tertiary"
					size="compact"
					onClick={ () => setEditing( false ) }
					disabled={ saving }
				>
					{ __( 'Cancel', 'ai' ) }
				</Button>
			</form>
		);
	}

	if ( limit <= 0 ) {
		return (
			<Button
				variant="link"
				onClick={ startEditing }
				aria-label={ sprintf(
					/* translators: %s: Plugin, theme, core, or role name. */
					__( 'Set a monthly token limit for %s', 'ai' ),
					name
				) }
			>
				{ __( 'Set token limit', 'ai' ) }
			</Button>
		);
	}

	return (
		<div className="ai-request-logs__source-limit">
			<span className="ai-request-logs__source-limit-usage">
				{ usage
					? sprintf(
							/* translators: 1: Tokens used this month. 2: Monthly token limit. 3: Percentage of the token limit used. */
							__( '%1$s / %2$s tokens (%3$s%%)', 'ai' ),
							formatNumber( usage.used ),
							formatNumber( limit ),
							usage.percent.toLocaleString()
						)
					: sprintf(
							/* translators: %s: Monthly token limit. */
							__( '%s tokens', 'ai' ),
							formatNumber( limit )
						) }
			</span>
			{ usage && (
				<span
					className={ `ai-request-logs__limit-state is-${ usage.state }` }
				>
					{ getLimitStateLabel( usage.state ) }
				</span>
			) }
			<Button
				variant="link"
				onClick={ startEditing }
				aria-label={ sprintf(
					/* translators: %s: Plugin, theme, core, or role name. */
					__( 'Edit the monthly token limit for %s', 'ai' ),
					name
				) }
			>
				{ __( 'Edit', 'ai' ) }
			</Button>
		</div>
	);
};

export default LimitCell;
