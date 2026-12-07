/**
 * WordPress dependencies
 */
import { Button, TextControl } from '@wordpress/components';
import type { DataFormControlProps } from '@wordpress/dataviews/wp';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';

type Settings = Record< string, unknown >;

export interface CustomLanguage {
	code: string;
	name: string;
}

type CustomLanguagesFieldProps = DataFormControlProps< Settings > & {
	defaultLanguages: string[];
	maxLanguages: number;
};

/**
 * Normalizes a stored custom languages option into a list of code/name pairs.
 *
 * @param {unknown} value The raw option value.
 * @return {CustomLanguage[]} The custom languages.
 */
export function normalizeCustomLanguages( value: unknown ): CustomLanguage[] {
	if ( ! Array.isArray( value ) ) {
		return [];
	}

	return value.filter(
		( language ): language is CustomLanguage =>
			typeof language?.code === 'string' &&
			typeof language?.name === 'string'
	);
}

/**
 * Lets admins add and remove translation languages; default languages are locked.
 *
 * @param {CustomLanguagesFieldProps} props                  The component props.
 * @param {Settings}                  props.data             The edited settings.
 * @param {Object}                    props.field            The field being edited.
 * @param {(value: Settings) => void} props.onChange         The change handler.
 * @param {string[]}                  props.defaultLanguages Codes of the locked default languages.
 * @param {number}                    props.maxLanguages     Maximum number of custom languages.
 * @return {React.JSX.Element} The component.
 */
export function CustomLanguagesField( {
	data,
	field,
	onChange,
	defaultLanguages,
	maxLanguages,
}: CustomLanguagesFieldProps ): React.JSX.Element {
	const [ name, setName ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ error, setError ] = useState( '' );

	const languages = normalizeCustomLanguages(
		field.getValue( { item: data } )
	);

	const update = ( next: CustomLanguage[] ) => {
		onChange( { [ field.id ]: next } );
	};

	const addLanguage = () => {
		const trimmedName = name.trim();
		const normalizedCode = code.trim().toLowerCase();

		if ( ! trimmedName || ! normalizedCode ) {
			setError( __( 'Enter both a language name and a code.', 'ai' ) );
			return;
		}

		if ( ! /^[a-z0-9_-]+$/.test( normalizedCode ) ) {
			setError(
				__(
					'Language codes can only contain letters, numbers, hyphens and underscores.',
					'ai'
				)
			);
			return;
		}

		if (
			defaultLanguages.includes( normalizedCode ) ||
			languages.some( ( language ) => language.code === normalizedCode )
		) {
			setError(
				sprintf(
					/* translators: %s: language code. */
					__( 'The language code "%s" is already in use.', 'ai' ),
					normalizedCode
				)
			);
			return;
		}

		if ( languages.length >= maxLanguages ) {
			setError(
				sprintf(
					/* translators: %d: maximum number of custom languages. */
					__( 'You can add up to %d custom languages.', 'ai' ),
					maxLanguages
				)
			);
			return;
		}

		update( [ ...languages, { code: normalizedCode, name: trimmedName } ] );
		setName( '' );
		setCode( '' );
		setError( '' );
	};

	return (
		<Stack
			render={ <fieldset /> }
			className="ai-custom-languages-field"
			direction="column"
			gap="md"
		>
			<legend className="ai-embedding-field__label">
				{ field.label }
			</legend>

			<p className="ai-custom-languages-field__description">
				{ __(
					'Add languages your AI provider supports that are not in the default list. Default languages cannot be changed.',
					'ai'
				) }
			</p>

			{ languages.length > 0 && (
				<ul className="ai-custom-languages-field__list">
					{ languages.map( ( language ) => (
						<li
							key={ language.code }
							className="ai-custom-languages-field__item"
						>
							<span>
								{ sprintf(
									/* translators: 1: language name, 2: language code. */
									__( '%1$s (%2$s)', 'ai' ),
									language.name,
									language.code
								) }
							</span>
							<Button
								variant="tertiary"
								isDestructive
								size="compact"
								label={ sprintf(
									/* translators: %s: language name. */
									__( 'Remove %s', 'ai' ),
									language.name
								) }
								showTooltip={ false }
								onClick={ () =>
									update(
										languages.filter(
											( { code: languageCode } ) =>
												languageCode !== language.code
										)
									)
								}
							>
								{ __( 'Remove', 'ai' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }

			{ error && (
				<Notice.Root intent="error">
					<Notice.Description>{ error }</Notice.Description>
				</Notice.Root>
			) }

			<Stack direction="row" gap="sm" align="flex-end" wrap="wrap">
				<TextControl
					// Explicit IDs: DataForm's own controls use a separate
					// instance counter, so generated IDs can collide.
					id={ `${ field.id }-name` }
					label={ __( 'Language name', 'ai' ) }
					value={ name }
					onChange={ setName }
					placeholder={ __( 'Marathi', 'ai' ) }
					__next40pxDefaultSize
				/>
				<TextControl
					id={ `${ field.id }-code` }
					label={ __( 'Language code', 'ai' ) }
					value={ code }
					onChange={ setCode }
					placeholder="mr"
					__next40pxDefaultSize
				/>
				<Button
					variant="secondary"
					onClick={ addLanguage }
					__next40pxDefaultSize
				>
					{ __( 'Add language', 'ai' ) }
				</Button>
			</Stack>
		</Stack>
	);
}
