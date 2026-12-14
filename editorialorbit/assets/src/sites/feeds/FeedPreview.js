/**
 * Sites & feeds › a feed › Preview (SCR-HUB-07, M4-T31, M4-T44; EO-FEED-005, EO-FEED-006,
 * EO-WF-043): what readers get right now, as a reader shows it: each post with its thumbnail,
 * title, date, how it got in (a task that added the feed, or the rule) and its task reference.
 * The addresses per format are under "Feed addresses".
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Breadcrumb,
	Button,
	Card,
	EmptyState,
	Fold,
	FormField,
	Input,
	SkeletonRows,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { feedUrl, formatName } from './feeds-model';

/**
 * A date as the reader shows it.
 *
 * @param {string|null} iso ISO date.
 * @return {string} Text.
 */
export function readerDate( iso ) {
	if ( ! iso ) {
		return '';
	}
	const date = new Date( iso );
	return Number.isNaN( date.getTime() )
		? ''
		: date.toLocaleDateString( undefined, {
				day: 'numeric',
				month: 'short',
				year: 'numeric',
		  } );
}

/**
 * @param {Object}   props
 * @param {Function} props.api    REST client.
 * @param {number}   props.feedId Feed.
 * @param {Function} props.goFeed `( feed, preview? ) => void`.
 */
export function FeedPreview( { api, feedId, goFeed } ) {
	const [ feed, setFeed ] = useState( null );
	const [ items, setItems ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		setError( '' );
		setItems( null );
		Promise.all( [
			api( `/feeds/${ feedId }` ),
			api( `/feeds/${ feedId }/items` ),
		] )
			.then( ( [ loaded, list ] ) => {
				setFeed( loaded );
				setItems( Array.isArray( list ) ? list : [] );
			} )
			.catch( ( failed ) => {
				setItems( [] );
				setError(
					errorMessage(
						failed,
						__( 'Couldn’t load the feed.', 'editorialorbit' )
					)
				);
			} );
	}, [ api, feedId, attempt ] );

	const name = feed?.name || '';

	return (
		<div className="eo-feed-preview">
			<div className="eo-feed-form__header">
				<Breadcrumb
					items={ [
						{
							label: __( 'Sites & feeds', 'editorialorbit' ),
							href: feedUrl( window.location.href, 0 ),
						},
						{
							label: name,
							href: feedUrl( window.location.href, feedId ),
						},
						{ label: __( 'Preview', 'editorialorbit' ) },
					] }
				/>
				<Button variant="secondary" onClick={ () => goFeed( feedId ) }>
					{ __( 'Edit feed', 'editorialorbit' ) }
				</Button>
			</div>

			{ error && (
				<Banner
					kind="error"
					actions={
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => setAttempt( attempt + 1 ) }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ error }
				</Banner>
			) }

			{ items === null && (
				<SkeletonRows
					rows={ 4 }
					label={ __( 'Loading posts', 'editorialorbit' ) }
				/>
			) }

			{ items !== null && ! error && (
				<Card as="section" padding="sm">
					<p className="eo-feed-preview__intro">
						{ sprintf(
							/* translators: %d: number of posts. */
							_n(
								'What readers see right now. %d post.',
								'What readers see right now. %d posts.',
								items.length,
								'editorialorbit'
							),
							items.length
						) }
					</p>
					{ items.length === 0 ? (
						<EmptyState
							size="inline"
							message={ __(
								'No posts yet. Published tasks that add this feed or match its rule appear here.',
								'editorialorbit'
							) }
						/>
					) : (
						<ul
							className="eo-feed-preview__list"
							role="feed"
							aria-busy="false"
						>
							{ items.map( ( item ) => (
								<li key={ item.post_id }>
									<article
										className="eo-feed-preview__item"
										aria-label={ item.title }
									>
										{ item.thumbnail_url ? (
											<img
												className="eo-feed-preview__thumb"
												src={ item.thumbnail_url }
												alt=""
												width="64"
												height="64"
											/>
										) : (
											<span
												className="eo-feed-preview__thumb eo-feed-preview__thumb--none"
												aria-hidden="true"
											/>
										) }
										<div className="eo-feed-preview__text">
											<a
												className="eo-feed-preview__title"
												href={ item.url }
												target="_blank"
												rel="noopener noreferrer"
											>
												{ item.title }
											</a>
											<span className="eo-feed-preview__meta">
												{ readerDate(
													item.published_at
												) }
												{ item.ref && (
													<>
														{ ' · ' }
														{ item.ref }
													</>
												) }
											</span>
										</div>
										<Badge
											variant="tag"
											size="sm"
											tone={
												item.included_by === 'rule'
													? 'neutral'
													: 'accent'
											}
										>
											{ item.included_by === 'rule'
												? __(
														'By rule',
														'editorialorbit'
												  )
												: __(
														'Added on the task',
														'editorialorbit'
												  ) }
										</Badge>
									</article>
								</li>
							) ) }
						</ul>
					) }
				</Card>
			) }

			{ feed && (
				<Fold
					title={ __( 'Feed addresses', 'editorialorbit' ) }
					variant="boxed"
				>
					{ Object.entries( feed.urls || {} ).map(
						( [ format, url ] ) => (
							<FormField
								key={ format }
								label={ formatName( format ) }
								help={
									feed.visibility === 'private'
										? __(
												'Readers need the private link with its key.',
												'editorialorbit'
										  )
										: undefined
								}
							>
								<Input
									variant="readonly"
									width="full"
									value={ url }
									readOnly
									copyable
								/>
							</FormField>
						)
					) }
				</Fold>
			) }
		</div>
	);
}

export default FeedPreview;
