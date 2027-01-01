/**
 * WordPress dependencies
 */
import {
	Button,
	ExternalLink,
	Modal,
	Notice,
	ToggleControl,
} from '@wordpress/components';
import {
	createInterpolateElement,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { SearchableSelectControl, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { getSettings } from '../utils';

type TranslationModalProps = {
	canTranslateContent: boolean;
	canTranslateTitle: boolean;
	minContentLength: number;
	closeModal: () => void;
	translate: (
		languageCode: string,
		options?: { translateTitle?: boolean }
	) => Promise< void >;
};

/**
 * TranslationModal component.
 *
 * @param props                     Component props.
 * @param props.canTranslateContent Whether content translation can be started.
 * @param props.canTranslateTitle   Whether title translation can be started.
 * @param props.minContentLength    Minimum number of characters required for translation.
 * @param props.closeModal          Callback to close the modal.
 * @param props.translate           Callback to translate content.
 */
export default function TranslationModal( {
	canTranslateContent,
	canTranslateTitle,
	minContentLength,
	closeModal,
	translate,
}: TranslationModalProps ) {
	const items = useMemo(
		() =>
			getSettings().languages.map( ( language ) => ( {
				label: language.name,
				value: language.code,
			} ) ),
		[]
	);

	const { settingsUrl } = getSettings();

	const [ translateTitle, setTranslateTitle ] = useState( false );
	const [ selectedLanguage, setSelectedLanguage ] = useState(
		items?.[ 0 ]?.value || ''
	);

	return (
		<Modal
			onRequestClose={ closeModal }
			title={ __( 'Generate Translation', 'ai' ) }
			focusOnMount="firstContentElement"
			size="medium"
		>
			<Stack direction="column" gap="xl">
				<SearchableSelectControl
					label={ __( 'Translate to', 'ai' ) }
					items={ items }
					value={
						items.find(
							( item ) => item.value === selectedLanguage
						) ?? null
					}
					onValueChange={ ( item ) =>
						item && setSelectedLanguage( item.value )
					}
					details={
						settingsUrl
							? createInterpolateElement(
									__(
										'To change the available languages, turn on Advanced settings in <a>Settings → AI</a> and open Content Translation.',
										'ai'
									),
									{
										a: (
											// @ts-expect-error createInterpolateElement provides the children.
											<ExternalLink
												href={ settingsUrl }
											/>
										),
									}
								)
							: undefined
					}
				/>

				<Stack direction="column" gap="md">
					{ ! canTranslateTitle && (
						<Notice isDismissible={ false } status="info">
							{ sprintf(
								/* translators: %d: minimum number of characters required for translation. */
								__(
									'Title translation will be available when the title has at least %d characters.',
									'ai'
								),
								minContentLength
							) }
						</Notice>
					) }

					<ToggleControl
						label={ __( 'Also translate the title', 'ai' ) }
						help={ __(
							'Translates the title along with the post content.',
							'ai'
						) }
						onChange={ ( value ) => setTranslateTitle( value ) }
						checked={ translateTitle }
						disabled={ ! canTranslateTitle }
					/>
				</Stack>

				<Stack direction="row" gap="sm" justify="flex-end">
					<Button
						variant="primary"
						__next40pxDefaultSize
						onClick={ () => {
							closeModal();
							void translate( selectedLanguage, {
								translateTitle:
									translateTitle && canTranslateTitle,
							} );
						} }
						disabled={ ! canTranslateContent || ! selectedLanguage }
					>
						{ __( 'Translate', 'ai' ) }
					</Button>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						onClick={ closeModal }
					>
						{ __( 'Cancel', 'ai' ) }
					</Button>
				</Stack>
			</Stack>
		</Modal>
	);
}
