/**
 * Table caption generation integration with the block editor.
 */

/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import CaptionControls from './components/CaptionControls';
import { getSettings } from './settings';
import './index.scss';

interface BlockEditProps {
	clientId: string;
	name: string;
	isSelected: boolean;
}

/** Keeps each Table's caption state mounted in the enabled experiment. */
const withTableCaption = createHigherOrderComponent( ( BlockEdit ) => {
	return ( props: BlockEditProps ) => (
		<>
			<BlockEdit { ...props } />
			{ props.name === 'core/table' && getSettings().enabled && (
				<CaptionControls
					key={ props.clientId }
					clientId={ props.clientId }
					isSelected={ props.isSelected }
				/>
			) }
		</>
	);
}, 'withTableCaption' );

addFilter(
	'editor.BlockEdit',
	'ai/table-caption-generation',
	withTableCaption
);
