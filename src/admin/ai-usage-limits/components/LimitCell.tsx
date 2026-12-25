/**
 * WordPress dependencies
 */
import { Button, TextControl } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatNumber } from '../../ai-request-logs/components/SummaryCards';
import { getLimitStateLabel } from '../../ai-request-logs/status';
import type { LimitState } from '../../ai-request-logs/status';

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
	/** This month's usage against the limit. Left out when the limit isn't for a single total, such as a role's. */
	usage?: LimitUsage;
	/** Help text under the input. */
	help: string;
	/** Whether code sets this limit, so it can't be changed here. */
	setInCode?: boolean;
	onSaveLimit: ( key: string, limit: number ) => Promise< boolean >;
}

/**
 * Shows a monthly token limit, with an inline form to set, change, or remove it.
 *
 * A limit set in code with the `wpai_source_token_limits` filter is shown without the form.
 *
 * @param {LimitCellProps} props Component props.
 */
const LimitCell: React.FC< LimitCellProps > = ( {
	limitKey,
	name,
	limit,
	usage,
	help,
	setInCode = false,
	onSaveLimit,
} ) => {
	const [ editing, setEditing ] = useState( false );
	const [ value, setValue ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const moveFocusRef = useRef< boolean >( false );

	// Opening or closing the form removes the focused button, so focus moves to what replaces it.
	const toggleEditing = ( isEditing: boolean ) => {
		moveFocusRef.current = true;
		setEditing( isEditing );
	};

	const focusOnMount = (
		node: HTMLInputElement | HTMLButtonElement | null
	) => {
		if ( moveFocusRef.current && node ) {
			node.focus();
			moveFocusRef.current = false;
		}
	};

	const startEditing = () => {
		setValue( limit > 0 ? String( limit ) : '' );
		toggleEditing( true );
	};

	const save = async ( newLimit: number ) => {
		setSaving( true );
		const saved = await onSaveLimit( limitKey, newLimit );
		setSaving( false );

		if ( saved ) {
			toggleEditing( false );
		}
	};

	if ( editing ) {
		const parsed = /^\d+$/.test( value.trim() )
			? parseInt( value, 10 )
			: NaN;
		const isValid = parsed >= 1;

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
					type="number"
					min={ 1 }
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
					readOnly={ saving }
					ref={ focusOnMount }
				/>
				<Button
					variant="primary"
					size="compact"
					type="submit"
					isBusy={ saving }
					disabled={ saving || ! isValid }
					accessibleWhenDisabled
				>
					{ __( 'Save', 'ai' ) }
				</Button>
				{ limit > 0 && (
					<Button
						variant="secondary"
						size="compact"
						isDestructive
						onClick={ () => save( 0 ) }
						disabled={ saving }
						accessibleWhenDisabled
						aria-label={ sprintf(
							/* translators: %s: Plugin, theme, core, or role name. */
							__( 'Remove the monthly token limit for %s', 'ai' ),
							name
						) }
					>
						{ __( 'Remove limit', 'ai' ) }
					</Button>
				) }
				<Button
					variant="tertiary"
					size="compact"
					onClick={ () => toggleEditing( false ) }
					disabled={ saving }
					accessibleWhenDisabled
				>
					{ __( 'Cancel', 'ai' ) }
				</Button>
			</form>
		);
	}

	const setInCodeNote = setInCode && (
		<span className="ai-request-logs__source-limit-note">
			{ __( 'Set in code', 'ai' ) }
		</span>
	);

	if ( limit <= 0 ) {
		if ( setInCode ) {
			return setInCodeNote;
		}

		return (
			<Button
				variant="link"
				ref={ focusOnMount }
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
			{ setInCodeNote || (
				<Button
					variant="link"
					ref={ focusOnMount }
					onClick={ startEditing }
					aria-label={ sprintf(
						/* translators: %s: Plugin, theme, core, or role name. */
						__( 'Edit the monthly token limit for %s', 'ai' ),
						name
					) }
				>
					{ __( 'Edit', 'ai' ) }
				</Button>
			) }
		</div>
	);
};

export default LimitCell;
