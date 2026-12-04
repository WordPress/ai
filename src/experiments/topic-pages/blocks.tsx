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
import { getTopicError, requestTopic, type Section } from './store';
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
	const topic = useTopic();
	const { category, entry, loading } = topic;
	const blockProps = useBlockProps( {
		className: `wpai-topic-block wpai-topic-${ section }`,
	} );
	const state = entry?.data;
	const item = section === 'timeline' ? null : state?.sections[ section ];
	const invalidDraft = !! item?.draft && ! item.can_publish;
	const content =
		section === 'timeline'
			? state?.timeline
			: ( item?.can_publish ? item.draft : item?.approved )?.preview_html;
	const error = getTopicError( entry, section );
	let instructions: string =
		section === 'timeline'
			? __(
					'The public archive shows posts for its current category. Open a template for one category to preview its timeline.',
					'ai'
				)
			: __(
					'Open or create a template for a specific category to generate its topic content.',
					'ai'
				);
	if ( loading || ( entry?.busy && ! state ) ) {
		instructions = __( 'Loading topic content…', 'ai' );
	} else if ( entry?.permissionDenied ) {
		instructions = __(
			'You need permission to manage this category to preview or generate topic content.',
			'ai'
		);
	} else if ( category ) {
		instructions =
			state?.generationError ||
			item?.publish_error ||
			( section === 'timeline'
				? __( 'No public posts are available for this timeline.', 'ai' )
				: __(
						'Select this block and use Topic content in the settings sidebar.',
						'ai'
					) );
	}
	const timelineNote = category ? state?.generationError : instructions;
	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody title={ __( 'Topic content', 'ai' ) }>
					{ category && section !== 'timeline' && (
						<TopicControls
							key={ `${ category.id }-${ section }` }
							section={ section }
							topic={ topic }
						/>
					) }
					{ section === 'timeline' && ! entry?.permissionDenied && (
						<p>
							{ __(
								'The timeline uses real posts. It does not need AI generation.',
								'ai'
							) }
						</p>
					) }
					{ ! category && ! loading && section !== 'timeline' && (
						<p>
							{ __(
								'Open or create a template for a specific category to generate its topic content.',
								'ai'
							) }
						</p>
					) }
					{ section === 'timeline' &&
						( category || ! loading ) &&
						timelineNote && <p>{ timelineNote }</p> }
					{ entry?.permissionDenied && (
						<Notice status="warning" isDismissible={ false }>
							{ instructions }
						</Notice>
					) }
					{ error &&
						( ! state || section === 'timeline' ) &&
						! entry?.permissionDenied && (
							<>
								<Notice status="error" isDismissible={ false }>
									{ error }
								</Notice>
								{ section === 'timeline' &&
									category &&
									state && (
										<Button
											__next40pxDefaultSize
											variant="secondary"
											disabled={ !! entry?.busy }
											onClick={ () =>
												void requestTopic( category.id )
											}
										>
											{ __(
												'Load latest version',
												'ai'
											) }
										</Button>
									) }
							</>
						) }
				</PanelBody>
			</InspectorControls>
			{ loading || entry?.busy ? <Spinner /> : null }
			{ content ? (
				<>
					{ item?.draft && ! invalidDraft && (
						<p className="wpai-topic-note">
							{ __( 'Private preview', 'ai' ) }
						</p>
					) }
					{ invalidDraft && (
						<>
							<Notice status="warning" isDismissible={ false }>
								{ item?.publish_error }
							</Notice>
							<p className="wpai-topic-note">
								{ __( 'Showing the published version.', 'ai' ) }
							</p>
						</>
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
					{ section === 'overview' && (
						<p className="wpai-topic-note">
							{ __(
								'Based on selected article excerpts.',
								'ai'
							) }
						</p>
					) }
				</>
			) : (
				<Placeholder
					icon="book-alt"
					label={ title }
					instructions={ instructions }
				>
					{ category && <p>{ category.name }</p> }
					{ error && ! state && ! entry?.permissionDenied && (
						<>
							<Notice status="error" isDismissible={ false }>
								{ error }
							</Notice>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								disabled={ !! entry?.busy }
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
		description:
			section.name === 'timeline'
				? __(
						'Displays public posts in date order. No AI generation is needed.',
						'ai'
					)
				: __(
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
