/**
 * The blocks `editorialorbit/related-posts` and `editorialorbit/updated-date` in the block
 * editor (EO-CORE-023, EO-CORE-024). Both render on the server (`ArticlesFrontEnd`); the
 * editor shows the server's output with the theme's styles, and the options sit in the block
 * sidebar. block.json lives in the plugin's `blocks/` folder; this script is its
 * `editorScript` (`editorialorbit-article-blocks`, registered by PHP with
 * `window.editorialOrbitArticles` = `{heading, count, layout}` from Settings).
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	Placeholder,
	RangeControl,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';
import related from '../../../blocks/related-posts/block.json';
import updated from '../../../blocks/updated-date/block.json';

const defaults = window.editorialOrbitArticles || {};

/**
 * Shown when the server renders nothing.
 *
 * @param {Object} props
 * @param {string} props.label   Block name.
 * @param {string} props.message What the reader will see, and when.
 */
function Empty( { label, message } ) {
	return <Placeholder label={ label } instructions={ message } />;
}

/**
 * Related posts: options and a live preview.
 *
 * @param {Object}   props
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Change attributes.
 * @param {Object}   props.context       `postId` inside a Query Loop.
 */
function RelatedEdit( { attributes, setAttributes, context } ) {
	const blockProps = useBlockProps();
	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'editorialorbit' ) }>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Heading', 'editorialorbit' ) }
						help={ __(
							'Leave empty to use the heading from Settings.',
							'editorialorbit'
						) }
						placeholder={
							defaults.heading ||
							__( 'Related posts', 'editorialorbit' )
						}
						value={ attributes.heading || '' }
						onChange={ ( heading ) =>
							setAttributes( { heading: heading || undefined } )
						}
					/>
					<RangeControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Number of posts', 'editorialorbit' ) }
						min={ 1 }
						max={ 12 }
						value={ attributes.count }
						onChange={ ( count ) =>
							setAttributes( { count: Number( count ) || 3 } )
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Layout', 'editorialorbit' ) }
						value={ attributes.layout }
						options={ [
							{
								value: 'grid',
								label: __( 'Grid', 'editorialorbit' ),
							},
							{
								value: 'list',
								label: __( 'List', 'editorialorbit' ),
							},
						] }
						onChange={ ( layout ) => setAttributes( { layout } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show image', 'editorialorbit' ) }
						checked={ Boolean( attributes.showImage ) }
						onChange={ ( showImage ) =>
							setAttributes( { showImage } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show date', 'editorialorbit' ) }
						checked={ Boolean( attributes.showDate ) }
						onChange={ ( showDate ) =>
							setAttributes( { showDate } )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Show excerpt', 'editorialorbit' ) }
						checked={ Boolean( attributes.showExcerpt ) }
						onChange={ ( showExcerpt ) =>
							setAttributes( { showExcerpt } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<ServerSideRender
				block={ related.name }
				attributes={ attributes }
				urlQueryArgs={
					context?.postId ? { post_id: context.postId } : undefined
				}
				EmptyResponsePlaceholder={ () => (
					<Empty
						label={ __( 'Related posts', 'editorialorbit' ) }
						message={ __(
							'Related posts show here once other published posts share this post’s categories or tags, or you pick some in the Related posts panel.',
							'editorialorbit'
						) }
					/>
				) }
			/>
		</div>
	);
}

/**
 * Updated date: a live preview.
 *
 * @param {Object} props
 * @param {Object} props.attributes Block attributes.
 * @param {Object} props.context    `postId` inside a Query Loop.
 */
function UpdatedEdit( { attributes, context } ) {
	const blockProps = useBlockProps();
	return (
		<div { ...blockProps }>
			<ServerSideRender
				block={ updated.name }
				attributes={ attributes }
				urlQueryArgs={
					context?.postId ? { post_id: context.postId } : undefined
				}
				EmptyResponsePlaceholder={ () => (
					<Empty
						label={ __( 'Updated date', 'editorialorbit' ) }
						message={ __(
							'“Updated” and the date show here after a meaningful update, when it is later than the publish date.',
							'editorialorbit'
						) }
					/>
				) }
			/>
		</div>
	);
}

registerBlockType( related, {
	icon: 'screenoptions',
	edit: RelatedEdit,
	save: () => null,
} );

registerBlockType( updated, {
	icon: 'update',
	edit: UpdatedEdit,
	save: () => null,
} );
