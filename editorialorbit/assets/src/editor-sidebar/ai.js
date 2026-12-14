/**
 * The ✦ AI panel in the block editor for posts moved to WordPress (M3-T24, EO-AI-002,
 * EO-AI-004, EO-AI-006, EO-AI-009). Managed posts never open in the block editor (EO-WF-030),
 * so this is the only place AI helps a detached post. It is the Write tab's panel
 * (`editor-ai/AiPanel`) over the block editor:
 *
 * - The draft is the edited post content; nothing is read from the EditorialOrbit editor.
 * - **Apply** (a heading or brand fix) changes the first block holding the quoted text with
 *   `updateBlockAttributes`, one step the block editor's Undo takes back. Nothing is saved or
 *   published until the person updates the post (EO-AI-009).
 * - Search title and search description ideas are **copied** for the SEO plugin's own fields:
 *   the block editor has no EditorialOrbit SEO fields to fill.
 * - Accepted and dismissed suggestions are logged (`POST /ai/decisions`) and an accepted one
 *   becomes a provenance record on the task (EO-AI-015). The block editor's text carries no AI
 *   mark, so a detached post's AI share isn't measured.
 *
 * Enqueued by `Modules/Ai/AiServiceProvider::enqueue_block_editor` with
 * `window.editorialOrbitEditorAi = {postId, taskId}` and `window.eorbAi`.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	select as globalSelect,
	dispatch as globalDispatch,
	useSelect,
} from '@wordpress/data';
import { Suspense, lazy, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SkeletonText } from '@editorialorbit/ui';
import '../editor-ai/editor-ai.scss';

const AiPanel = lazy( () =>
	import(
		/* webpackChunkName: "editor-sidebar-ai" */ '../editor-ai/AiPanelChunk'
	)
);

/** Block attributes that hold rich text. */
const TEXT_ATTRIBUTES = [ 'content', 'value', 'citation' ];

/**
 * HTML-escape plain text the way rich text stores it.
 *
 * @param {string} text Text.
 * @return {string} HTML.
 */
export function escapeText( text ) {
	return String( text )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

/**
 * Every block, depth first.
 *
 * @param {Array} blocks Blocks.
 * @return {Array} Flat list.
 */
export function flattenBlocks( blocks ) {
	const out = [];
	( blocks || [] ).forEach( ( block ) => {
		out.push( block );
		out.push( ...flattenBlocks( block.innerBlocks ) );
	} );
	return out;
}

/**
 * The first block attribute that holds a quote: `{clientId, key, html}` or null.
 *
 * @param {Array}  blocks Blocks.
 * @param {string} quote  Plain text.
 * @return {Object|null} Match.
 */
export function findQuote( blocks, quote ) {
	const needle = escapeText( String( quote || '' ).trim() );
	if ( ! needle ) {
		return null;
	}
	for ( const block of flattenBlocks( blocks ) ) {
		for ( const key of TEXT_ATTRIBUTES ) {
			const value = block.attributes?.[ key ];
			const html =
				value === null || value === undefined ? '' : String( value );
			if ( html && html.includes( needle ) ) {
				return { clientId: block.clientId, key, html, needle };
			}
		}
	}
	return null;
}

/**
 * Plain text of HTML.
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
function plain( html ) {
	return String( html || '' )
		.replace( /<[^>]+>/g, '' )
		.replace( /&nbsp;/g, ' ' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&quot;/g, '"' )
		.replace( /&#039;/g, "'" )
		.replace( /&amp;/g, '&' );
}

/**
 * The editor API the AI panel uses (text-tools.js names), over the block editor stores.
 *
 * @param {Object}   [stores]          Data `select` and `dispatch` (tests pass fakes).
 * @param {Function} [stores.select]   `select`.
 * @param {Function} [stores.dispatch] `dispatch`.
 * @return {Object} `{revealText, replaceText, getSelectionText}`.
 */
export function blockEditorTools( {
	select = globalSelect,
	dispatch = globalDispatch,
} = {} ) {
	const blocks = () => select( 'core/block-editor' ).getBlocks();
	return {
		revealText( quote ) {
			const found = findQuote( blocks(), quote );
			if ( ! found ) {
				return false;
			}
			dispatch( 'core/block-editor' ).selectBlock( found.clientId );
			return true;
		},
		replaceText( quote, text ) {
			const found = findQuote( blocks(), quote );
			if ( ! found ) {
				return false;
			}
			dispatch( 'core/block-editor' ).updateBlockAttributes(
				found.clientId,
				{
					[ found.key ]: found.html.replace(
						found.needle,
						escapeText( text )
					),
				}
			);
			dispatch( 'core/block-editor' ).selectBlock( found.clientId );
			return true;
		},
		getSelectionText() {
			const editor = select( 'core/block-editor' );
			const ids = editor.getMultiSelectedBlockClientIds?.() || [];
			if ( ids.length > 1 ) {
				return ids
					.map( ( id ) => {
						const block = editor.getBlock( id );
						return TEXT_ATTRIBUTES.map( ( key ) =>
							plain( block?.attributes?.[ key ] ?? '' )
						)
							.filter( Boolean )
							.join( '\n' );
					} )
					.filter( Boolean )
					.join( '\n' );
			}
			const start = editor.getSelectionStart?.() || {};
			const end = editor.getSelectionEnd?.() || {};
			if (
				! start.clientId ||
				start.clientId !== end.clientId ||
				start.attributeKey !== end.attributeKey ||
				typeof start.offset !== 'number' ||
				typeof end.offset !== 'number' ||
				start.offset === end.offset
			) {
				return '';
			}
			const block = editor.getBlock( start.clientId );
			const text = plain(
				block?.attributes?.[ start.attributeKey ] ?? ''
			);
			return text.slice(
				Math.min( start.offset, end.offset ),
				Math.max( start.offset, end.offset )
			);
		},
	};
}

/**
 * The REST client the panel expects: `api( path, {method, data} )` below `editorialorbit/v1`.
 *
 * @param {string} path             Path.
 * @param {Object} [options]        Options.
 * @param {string} [options.method] Method.
 * @param {Object} [options.data]   Body.
 * @return {Promise} Answer.
 */
export function sidebarApi( path, { method = 'GET', data } = {} ) {
	return apiFetch( { path: `/editorialorbit/v1${ path }`, method, data } );
}

/**
 * Copy a search title or description for the SEO plugin's own field.
 *
 * @param {string} field `title` or `description`.
 * @param {string} text  Text.
 * @param {Object} [nav] Navigator.
 * @return {Promise<string>} The toast message.
 */
export async function copyField( field, text, nav = window.navigator ) {
	await nav.clipboard.writeText( text );
	return field === 'description'
		? __(
				'Search description copied. Paste it into your SEO plugin’s description field.',
				'editorialorbit'
		  )
		: __(
				'Search title copied. Paste it into your SEO plugin’s title field.',
				'editorialorbit'
		  );
}

/**
 * The panel's body.
 *
 * @param {Object} props
 * @param {number} props.postId Post.
 * @param {number} props.taskId Task.
 */
export function SidebarAi( { postId, taskId } ) {
	const { title, html, editable } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			title: editor?.getEditedPostAttribute?.( 'title' ) || '',
			html: editor?.getEditedPostContent?.() || '',
			editable: ! editor?.isEditedPostLocked?.(),
		};
	}, [] );
	const tools = useMemo( () => blockEditorTools(), [] );
	const fieldAction = useMemo(
		() => ( { label: __( 'Copy', 'editorialorbit' ), apply: copyField } ),
		[]
	);
	return (
		<Suspense
			fallback={
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading AI', 'editorialorbit' ) }
				/>
			}
		>
			<AiPanel
				task={ { id: taskId, post_id: postId, title } }
				html={ html }
				editor={ tools }
				api={ sidebarApi }
				editable={ editable }
				fields={ {} }
				onFieldsChange={ () => {} }
				fieldAction={ fieldAction }
			/>
		</Suspense>
	);
}
