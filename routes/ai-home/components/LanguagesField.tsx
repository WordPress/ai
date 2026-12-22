/**
 * WordPress dependencies
 */
import {
	Button,
	Draggable,
	TextControl,
	__experimentalItemGroup as ItemGroup, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalItem as Item, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { __experimentalUseDropZone as useDropZone } from '@wordpress/compose'; // eslint-disable-line @wordpress/no-unsafe-wp-apis
import type { DataFormControlProps } from '@wordpress/dataviews/wp';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronUp, dragHandle, trash } from '@wordpress/icons';
import { Badge, Icon, IconButton, Notice, Stack, Text } from '@wordpress/ui';

type Settings = Record< string, unknown >;

export interface Language {
	code: string;
	name: string;
}

type LanguagesFieldProps = DataFormControlProps< Settings > & {
	defaultLanguages: Language[];
	maxLanguages: number;
};

/**
 * Normalizes a stored languages option into a list of code/name pairs.
 *
 * @param {unknown} value The raw option value.
 *
 * @return {Language[]} The languages.
 */
export function normalizeLanguages( value: unknown ): Language[] {
	if ( ! Array.isArray( value ) ) {
		return [];
	}

	return value.filter(
		( language ): language is Language =>
			typeof language?.code === 'string' &&
			typeof language?.name === 'string'
	);
}

/**
 * Returns a copy of a list with one entry moved to a new index.
 *
 * @param {Language[]} list The list.
 * @param {number}     from The index to move from.
 * @param {number}     to   The index to move to.
 *
 * @return {Language[]} The reordered list.
 */
function move( list: Language[], from: number, to: number ): Language[] {
	const next = [ ...list ];
	const [ item ] = next.splice( from, 1 );
	next.splice( to, 0, item as Language );
	return next;
}

/**
 * Lets admins add, remove and reorder the translation languages.
 *
 * @param {LanguagesFieldProps}       props                  The component props.
 * @param {Settings}                  props.data             The edited settings.
 * @param {Object}                    props.field            The field being edited.
 * @param {(value: Settings) => void} props.onChange         The change handler.
 * @param {Language[]}                props.defaultLanguages The built-in languages, for resetting.
 * @param {number}                    props.maxLanguages     Maximum number of languages.
 *
 * @return {React.JSX.Element} The component.
 */
export function LanguagesField( {
	data,
	field,
	onChange,
	defaultLanguages,
	maxLanguages,
}: LanguagesFieldProps ): React.JSX.Element {
	const [ name, setName ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ dragIndex, setDragIndex ] = useState< number | null >( null );
	const [ dropIndex, setDropIndex ] = useState< number | null >( null );

	const nameInputRef = useRef< HTMLInputElement >( null );
	const focusRemoveIndexRef = useRef< number | null >( null );

	const moveFocusToRemoveButton = (
		node: HTMLButtonElement | null,
		index: number
	) => {
		if ( node && focusRemoveIndexRef.current === index ) {
			node.focus();
			focusRemoveIndexRef.current = null;
		}
	};

	const stored = normalizeLanguages( field.getValue( { item: data } ) );
	// An empty list falls back to the defaults on the server too.
	const languages = stored.length ? stored : defaultLanguages;

	const isDefault =
		JSON.stringify( languages ) === JSON.stringify( defaultLanguages );

	const update = ( next: Language[] ) => {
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
					/* translators: %d: maximum number of languages. */
					__( 'You can add up to %d languages.', 'ai' ),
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

	const endDrag = () => {
		setDragIndex( null );
		setDropIndex( null );
	};

	const dropZoneRef = useDropZone( {
		onDragOver( event: DragEvent ) {
			if ( dragIndex === null ) {
				return;
			}
			const rows = Array.from(
				( event.currentTarget as HTMLElement ).querySelectorAll(
					'[data-language-index]'
				)
			);
			const row = rows.find(
				( element ) =>
					event.clientY <= element.getBoundingClientRect().bottom
			);
			setDropIndex(
				row
					? Number( row.getAttribute( 'data-language-index' ) )
					: rows.length - 1
			);
		},
		onDragLeave() {
			setDropIndex( null );
		},
		onDrop() {
			if (
				dragIndex !== null &&
				dropIndex !== null &&
				dragIndex !== dropIndex
			) {
				update( move( languages, dragIndex, dropIndex ) );
			}
			endDrag();
		},
	} );

	return (
		<Stack
			render={ <fieldset /> }
			className="ai-languages-field"
			direction="column"
			gap="md"
		>
			<legend className="ai-embedding-field__label">
				{ field.label }
			</legend>

			<div ref={ dropZoneRef }>
				<ItemGroup isBordered isSeparated>
					{ languages.map( ( language, index ) => {
						const rowId = `${ field.id }-language-${ language.code }`;

						return (
							<Draggable
								key={ language.code }
								elementId={ rowId }
								transferData={ { code: language.code } }
								__experimentalTransferDataType="wpai-language"
								cloneClassname="ai-languages-field__drag-clone"
								appendToOwnerDocument
								onDragStart={ () => setDragIndex( index ) }
								onDragEnd={ endDrag }
							>
								{ ( { onDraggableStart, onDraggableEnd } ) => (
									<Item
										id={ rowId }
										data-language-index={ index }
										className={ [
											'ai-languages-field__item',
											dragIndex === index &&
												'is-dragging',
											dropIndex === index &&
												dragIndex !== null &&
												dragIndex !== index &&
												( dragIndex < index
													? 'is-drop-after'
													: 'is-drop-before' ),
										]
											.filter( Boolean )
											.join( ' ' ) }
										draggable
										onDragStart={ onDraggableStart }
										onDragEnd={ onDraggableEnd }
									>
										<Stack
											direction="row"
											gap="sm"
											align="center"
										>
											<Icon
												icon={ dragHandle }
												className="ai-languages-field__handle"
											/>
											<Stack
												direction="row"
												gap="sm"
												align="center"
												className="ai-languages-field__label"
											>
												<Text>{ language.name }</Text>
												<Badge intent="none">
													{ language.code }
												</Badge>
											</Stack>
											<IconButton
												icon={ chevronUp }
												label={ sprintf(
													/* translators: %s: language name. */
													__( 'Move %s up', 'ai' ),
													language.name
												) }
												variant="minimal"
												tone="neutral"
												size="compact"
												disabled={ index === 0 }
												focusableWhenDisabled
												onClick={ () =>
													update(
														move(
															languages,
															index,
															index - 1
														)
													)
												}
											/>
											<IconButton
												icon={ chevronDown }
												label={ sprintf(
													/* translators: %s: language name. */
													__( 'Move %s down', 'ai' ),
													language.name
												) }
												variant="minimal"
												tone="neutral"
												size="compact"
												disabled={
													index ===
													languages.length - 1
												}
												focusableWhenDisabled
												onClick={ () =>
													update(
														move(
															languages,
															index,
															index + 1
														)
													)
												}
											/>
											<Button
												icon={ trash }
												label={ sprintf(
													/* translators: %s: language name. */
													__( 'Remove %s', 'ai' ),
													language.name
												) }
												isDestructive
												size="compact"
												disabled={
													languages.length === 1
												}
												accessibleWhenDisabled
												ref={ (
													node: HTMLButtonElement | null
												) =>
													moveFocusToRemoveButton(
														node,
														index
													)
												}
												onClick={ () => {
													// The next row, or the previous one when removing the last.
													focusRemoveIndexRef.current =
														Math.min(
															index,
															languages.length - 2
														);
													update(
														languages.filter(
															( {
																code: languageCode,
															} ) =>
																languageCode !==
																language.code
														)
													);
												} }
											/>
										</Stack>
									</Item>
								) }
							</Draggable>
						);
					} ) }
				</ItemGroup>
			</div>

			{ error && (
				<Notice.Root intent="error">
					<Notice.Description>{ error }</Notice.Description>
				</Notice.Root>
			) }

			<Stack
				className="ai-languages-field__add"
				direction="row"
				gap="sm"
				align="flex-end"
			>
				<TextControl
					ref={ nameInputRef }
					id={ `${ field.id }-name` }
					className="ai-languages-field__name"
					label={ __( 'Language name', 'ai' ) }
					value={ name }
					onChange={ setName }
					placeholder={ __( 'Greek', 'ai' ) }
					__next40pxDefaultSize
				/>
				<TextControl
					id={ `${ field.id }-code` }
					className="ai-languages-field__code"
					label={ __( 'Language code', 'ai' ) }
					value={ code }
					onChange={ setCode }
					placeholder="el"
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

			{ ! isDefault && (
				<div>
					<Button
						variant="link"
						onClick={ () => {
							nameInputRef.current?.focus();
							update( [] );
							setError( '' );
						} }
					>
						{ __( 'Reset to default languages', 'ai' ) }
					</Button>
				</div>
			) }
		</Stack>
	);
}
