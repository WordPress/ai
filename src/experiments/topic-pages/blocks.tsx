/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Disabled,
	PanelBody,
	Placeholder,
	Spinner,
	Button,
	Notice,
} from '@wordpress/components';
import { RawHTML } from '@wordpress/element';
import { page } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import TopicControls from './controls';
import { useTopic } from './use-topic';
import { requestTopic, type Section } from './store';
import './index.scss';

type TopicSection = Section | 'timeline';
const sections: Array< { name: TopicSection; title: string } > = [
	{ name: 'summary', title: __( 'Topic Summary', 'ai' ) },
	{ name: 'overview', title: __( 'Topic Overview', 'ai' ) },
	{ name: 'timeline', title: __( 'Topic Timeline', 'ai' ) },
];
const labels = {
	summary: __( 'Summary', 'ai' ),
	overview: __( 'Narrative overview', 'ai' ),
	timeline: __( 'Timeline', 'ai' ),
};

function TopicBlockEdit( {
	section,
	title,
}: {
	section: TopicSection;
	title: string;
} ) {
	const { category, entry, loading } = useTopic();
	const blockProps = useBlockProps( {
		className: `wpai-topic-block wpai-topic-${ section }`,
	} );
	const state = entry?.data;
	const version = section === 'timeline' ? null : state?.sections[ section ];
	const content =
		section === 'timeline'
			? state?.timeline
			: ( version?.draft ?? version?.approved )?.preview_html;
	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody title={ __( 'Topic content', 'ai' ) }>
					{ category && section !== 'timeline' && (
						<TopicControls
							key={ `${ category.id }-${ section }` }
							section={ section }
						/>
					) }
					{ section === 'timeline' && (
						<p>
							{ __(
								'The timeline uses real posts. It does not need AI generation.',
								'ai'
							) }
						</p>
					) }
					{ ! category && (
						<p>
							{ __(
								'Open or create a template for a specific category to generate its topic content.',
								'ai'
							) }
						</p>
					) }
				</PanelBody>
			</InspectorControls>
			{ loading || entry?.busy ? <Spinner /> : null }
			{ content ? (
				<>
					{ version?.draft && (
						<p className="wpai-topic-note">
							{ __( 'Private preview', 'ai' ) }
						</p>
					) }
					<header className="wpai-topic-header">
						<h2 className="wpai-topic-title">
							{ labels[ section ] }
						</h2>
					</header>
					<Disabled>
						<RawHTML className="wpai-topic-content">
							{ content }
						</RawHTML>
					</Disabled>
				</>
			) : (
				<Placeholder
					icon="book-alt"
					label={ title }
					instructions={
						category
							? __(
									'Select this block and use Topic content in the settings sidebar.',
									'ai'
							  )
							: __(
									'Use a template for a specific category to preview and generate its guide.',
									'ai'
							  )
					}
				>
					{ category && <p>{ category.name }</p> }
					{ entry?.error && (
						<>
							<Notice status="error" isDismissible={ false }>
								{ entry.error }
							</Notice>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								disabled={ !! entry.busy }
								onClick={ () =>
									void requestTopic( category!.id )
								}
							>
								{ __( 'Try again', 'ai' ) }
							</Button>
						</>
					) }
				</Placeholder>
			) }
		</div>
	);
}

for ( const section of sections ) {
	registerBlockType( `ai/topic-${ section.name }`, {
		apiVersion: 3,
		title: section.title,
		category: 'widgets',
		icon: { src: page },
		description: __(
			'Displays a category guide. Generate and publish its content in the Site Editor.',
			'ai'
		),
		attributes: {},
		supports: {
			html: false,
			align: [ 'wide', 'full' ],
			color: { background: true, text: true },
			spacing: { margin: true, padding: true },
			typography: { fontSize: true, lineHeight: true },
		},
		edit: () => (
			<TopicBlockEdit section={ section.name } title={ section.title } />
		),
		save: () => null,
	} );
}
