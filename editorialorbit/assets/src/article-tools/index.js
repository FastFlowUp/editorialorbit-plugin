/**
 * Related posts and the Meaningful update switch in WordPress's block editor (EO-CORE-023,
 * EO-CORE-024), for posts edited there (detached ones included). Enqueued by
 * `Core/Articles/ArticlesEditor` with `window.editorialOrbitArticleTools` (`{postId,
 * maxPicks}`).
 *
 * - **Related posts** (document panel): search published posts, add, reorder and remove the
 *   picks shown first; saved at once with `PUT /editorialorbit/v1/posts/{id}/related`.
 * - **Meaningful update** (status panel, published posts only): when on, the next Update sends
 *   `eorb_meaningful_update: true`, which stamps `_eorb_updated_at`; it turns itself off after.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	ComboboxControl,
	ToggleControl,
	Notice,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginPostStatusInfo,
	store as editorStore,
} from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { dateI18n, getSettings } from '@wordpress/date';
import {
	MAX_PICKS,
	addPick,
	movePick,
	pickIds,
	removePick,
	searchOptions,
} from '../common/related-posts';
import './article-tools.scss';

const config = window.editorialOrbitArticleTools || {};
const POST_ID = Number( config.postId ) || 0;
const MAX = Number( config.maxPicks ) || MAX_PICKS;

/**
 * The Related posts panel.
 */
function RelatedPanel() {
	const [ picks, setPicks ] = useState( null );
	const [ options, setOptions ] = useState( [] );
	const [ results, setResults ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		apiFetch( { path: `/editorialorbit/v1/posts/${ POST_ID }/related` } )
			.then( ( data ) => setPicks( data?.picks || [] ) )
			.catch( () => setPicks( [] ) );
	}, [] );

	const search = ( text ) => {
		apiFetch( {
			path: `/editorialorbit/v1/related-posts/search?post_id=${ POST_ID }&search=${ encodeURIComponent(
				text || ''
			) }`,
		} )
			.then( ( data ) => {
				setResults( Array.isArray( data ) ? data : [] );
				setOptions( searchOptions( data, picks || [], POST_ID ) );
			} )
			.catch( () => setOptions( [] ) );
	};

	const save = async ( next ) => {
		const before = picks;
		setPicks( next );
		setSaving( true );
		setError( '' );
		try {
			const data = await apiFetch( {
				path: `/editorialorbit/v1/posts/${ POST_ID }/related`,
				method: 'PUT',
				data: { picks: pickIds( next ) },
			} );
			setPicks( data?.picks || next );
		} catch ( e ) {
			setPicks( before );
			setError(
				e?.message ||
					__( 'Couldn’t save the related posts.', 'editorialorbit' )
			);
		} finally {
			setSaving( false );
		}
	};

	if ( null === picks ) {
		return null;
	}

	return (
		<PluginDocumentSettingPanel
			name="eorb-related-posts"
			title={ __( 'Related posts', 'editorialorbit' ) }
			className="eorb-article-tools"
		>
			<p className="eorb-article-tools__help">
				{ __(
					'Your picks show first. The rest come from shared categories and tags.',
					'editorialorbit'
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ picks.length > 0 && (
				<ol className="eorb-article-tools__picks">
					{ picks.map( ( pick, index ) => (
						<li key={ pick.id }>
							<span className="eorb-article-tools__title">
								{ pick.title }
								{ pick.public === false && (
									<em>
										{ ' ' }
										{ __(
											'(not published, hidden)',
											'editorialorbit'
										) }
									</em>
								) }
							</span>
							<span className="eorb-article-tools__actions">
								<Button
									size="small"
									icon="arrow-up-alt2"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Move %s up', 'editorialorbit' ),
										pick.title
									) }
									disabled={ saving || index === 0 }
									onClick={ () =>
										save( movePick( picks, index, -1 ) )
									}
								/>
								<Button
									size="small"
									icon="arrow-down-alt2"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Move %s down', 'editorialorbit' ),
										pick.title
									) }
									disabled={
										saving || index === picks.length - 1
									}
									onClick={ () =>
										save( movePick( picks, index, 1 ) )
									}
								/>
								<Button
									size="small"
									icon="no-alt"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Remove %s', 'editorialorbit' ),
										pick.title
									) }
									disabled={ saving }
									onClick={ () =>
										save( removePick( picks, pick.id ) )
									}
								/>
							</span>
						</li>
					) ) }
				</ol>
			) }
			{ picks.length < MAX ? (
				<ComboboxControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Add a related post', 'editorialorbit' ) }
					placeholder={ __(
						'Type to find a published post',
						'editorialorbit'
					) }
					value={ null }
					options={ options }
					onFilterValueChange={ search }
					onChange={ ( value ) => {
						const ref = results.find(
							( item ) => String( item.id ) === String( value )
						);
						if ( ref ) {
							save( addPick( picks, ref, POST_ID, MAX ) );
						}
					} }
				/>
			) : (
				<p className="eorb-article-tools__help">
					{ sprintf(
						/* translators: %d: most related posts you can pick. */
						__( 'You can pick up to %d posts.', 'editorialorbit' ),
						MAX
					) }
				</p>
			) }
		</PluginDocumentSettingPanel>
	);
}

/**
 * The Meaningful update switch, on published posts.
 */
function MeaningfulUpdate() {
	const { published, pending, updatedAt } = useSelect( ( select ) => {
		const editor = select( editorStore );
		return {
			published: editor.getCurrentPostAttribute( 'status' ) === 'publish',
			pending: Boolean(
				editor.getEditedPostAttribute( 'eorb_meaningful_update' )
			),
			updatedAt: editor.getCurrentPostAttribute( 'eorb_updated_at' ),
		};
	}, [] );
	const { editPost } = useDispatch( editorStore );

	if ( ! published ) {
		return null;
	}

	const format = getSettings()?.formats?.date || 'F j, Y';
	let help = __(
		'Turn on for a real change, then Update. Readers see the new date. Leave off for typo fixes.',
		'editorialorbit'
	);
	if ( updatedAt ) {
		help = sprintf(
			/* translators: %s: date of the last meaningful update. */
			__(
				'Last marked %s. Turn on for a real change, then Update. Leave off for typo fixes.',
				'editorialorbit'
			),
			dateI18n( format, updatedAt )
		);
	}

	return (
		<PluginPostStatusInfo className="eorb-article-tools__meaningful">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Meaningful update', 'editorialorbit' ) }
				help={ help }
				checked={ pending }
				onChange={ ( on ) =>
					editPost( { eorb_meaningful_update: Boolean( on ) } )
				}
			/>
		</PluginPostStatusInfo>
	);
}

if ( POST_ID ) {
	registerPlugin( 'eorb-article-tools', {
		render: () => (
			<>
				<RelatedPanel />
				<MeaningfulUpdate />
			</>
		),
	} );
}
