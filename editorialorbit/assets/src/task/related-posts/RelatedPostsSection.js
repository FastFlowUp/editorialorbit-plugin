/**
 * Details › **Related posts** (EO-CORE-023, M9-T06): the editor's picks for the task's post,
 * shown first under the article, then what the ranking adds. Search published posts, add,
 * reorder (Move up, Move down) and remove; each change saves at once with
 * `PUT /posts/{post_id}/related`. Registered as a Details section (extra-slots.js); hidden
 * while the task has no post.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Combobox,
	Fold,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconClose,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import {
	MAX_PICKS,
	addPick,
	movePick,
	pickIds,
	removePick,
	searchOptions,
} from '../../common/related-posts';
import './related-posts.scss';

/**
 * @param {Object}   props
 * @param {Object}   props.task Task (`post_id`, `can.edit_post`).
 * @param {Function} props.api  Client.
 */
export function RelatedPostsSection( { task, api } ) {
	const toast = useToast();
	const postId = Number( task?.post_id ) || 0;
	const canEdit = Boolean( task?.can?.edit_post );
	const [ state, setState ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ picked, setPicked ] = useState( '' );
	const found = useRef( new Map() );
	const [ announce, setAnnounce ] = useState( '' );

	const load = useCallback( async () => {
		if ( ! postId || ! canEdit ) {
			setState( null );
			return;
		}
		try {
			setState( await api( `/posts/${ postId }/related` ) );
		} catch {
			setState( null );
		}
	}, [ api, postId, canEdit ] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( ! state ) {
		return null;
	}

	const picks = state.picks || [];
	const max = Number( state.max_picks ) || MAX_PICKS;

	const save = async ( next, message ) => {
		const before = state;
		setState( { ...state, picks: next } );
		setSaving( true );
		try {
			setState(
				await api( `/posts/${ postId }/related`, {
					method: 'PUT',
					data: { picks: pickIds( next ) },
				} )
			);
			setAnnounce( message );
		} catch ( failure ) {
			setState( before );
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t save the related posts.', 'editorialorbit' )
				),
			} );
		} finally {
			setSaving( false );
		}
	};

	const loadOptions = async ( query, signal ) => {
		const results = await api(
			`/related-posts/search?post_id=${ postId }&search=${ encodeURIComponent(
				query
			) }`,
			{ signal }
		);
		( Array.isArray( results ) ? results : [] ).forEach( ( ref ) =>
			found.current.set( String( ref.id ), ref )
		);
		return searchOptions( results, picks, postId );
	};

	const shown = ( state.shown || [] ).filter(
		( ref ) => ! picks.some( ( pick ) => pick.id === ref.id )
	);
	const summary = picks.length
		? sprintf(
				/* translators: %d: number of picked related posts. */
				__( '%d picked', 'editorialorbit' ),
				picks.length
		  )
		: __( 'Automatic', 'editorialorbit' );

	return (
		<Fold
			title={ __( 'Related posts', 'editorialorbit' ) }
			summary={ summary }
			headingLevel={ 2 }
			persistKey="task-details-related-posts"
			className="eo-details__fold eo-related-posts"
		>
			<p className="eo-related-posts__help">
				{ __(
					'Readers see these at the end of the article. Your picks come first; the rest share categories and tags.',
					'editorialorbit'
				) }
			</p>
			{ picks.length > 0 && (
				<ol
					className="eo-related-posts__picks"
					aria-label={ __(
						'Picked related posts',
						'editorialorbit'
					) }
				>
					{ picks.map( ( pick, index ) => (
						<li key={ pick.id } className="eo-related-posts__pick">
							<span className="eo-related-posts__title">
								{ pick.title }
							</span>
							{ pick.public === false && (
								<Badge tone="warn">
									{ __(
										'Not published, hidden',
										'editorialorbit'
									) }
								</Badge>
							) }
							<span className="eo-related-posts__actions">
								<IconButton
									icon={ IconChevronUp }
									size="sm"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Move %s up', 'editorialorbit' ),
										pick.title
									) }
									disabled={ saving || index === 0 }
									onClick={ () =>
										save(
											movePick( picks, index, -1 ),
											__( 'Moved up', 'editorialorbit' )
										)
									}
								/>
								<IconButton
									icon={ IconChevronDown }
									size="sm"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Move %s down', 'editorialorbit' ),
										pick.title
									) }
									disabled={
										saving || index === picks.length - 1
									}
									onClick={ () =>
										save(
											movePick( picks, index, 1 ),
											__( 'Moved down', 'editorialorbit' )
										)
									}
								/>
								<IconButton
									icon={ IconClose }
									size="sm"
									label={ sprintf(
										/* translators: %s: post title. */
										__( 'Remove %s', 'editorialorbit' ),
										pick.title
									) }
									disabled={ saving }
									onClick={ () =>
										save(
											removePick( picks, pick.id ),
											__( 'Removed', 'editorialorbit' )
										)
									}
								/>
							</span>
						</li>
					) ) }
				</ol>
			) }
			{ picks.length < max ? (
				<Combobox
					aria-label={ __( 'Add a related post', 'editorialorbit' ) }
					placeholder={ __(
						'Type to find a published post',
						'editorialorbit'
					) }
					options={ loadOptions }
					value={ picked }
					disabled={ saving }
					onChange={ ( value ) => {
						const ref = found.current.get( String( value ) );
						setPicked( '' );
						if ( ref ) {
							save(
								addPick( picks, ref, postId, max ),
								sprintf(
									/* translators: %s: post title. */
									__( 'Added %s', 'editorialorbit' ),
									ref.title
								)
							);
						}
					} }
				/>
			) : (
				<p className="eo-related-posts__help">
					{ sprintf(
						/* translators: %d: most related posts you can pick. */
						__( 'You can pick up to %d posts.', 'editorialorbit' ),
						max
					) }
				</p>
			) }
			{ shown.length > 0 && (
				<div className="eo-related-posts__auto">
					<h3 className="eo-related-posts__subhead">
						{ __( 'Added automatically', 'editorialorbit' ) }
					</h3>
					<ul>
						{ shown.map( ( ref ) => (
							<li key={ ref.id }>{ ref.title }</li>
						) ) }
					</ul>
				</div>
			) }
			<div className="eo-visually-hidden" aria-live="polite">
				{ announce }
			</div>
		</Fold>
	);
}
