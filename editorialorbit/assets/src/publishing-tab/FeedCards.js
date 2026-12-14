/**
 * Feed cards under "Where to publish" (SCR-WF-10, M4-T33, EO-FEED-007): "Feed · <name>" with
 * Included, Scheduled ("Scheduled · after approval" while the task isn't approved, R44),
 * Removed or "Included by rule" (no Remove: change the feed's rule instead), View feed, and
 * Remove with a confirm. "Add a feed" picks from the site's feeds.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	Dialog,
	EmptyState,
	Radio,
	RadioGroup,
	SkeletonRows,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { feedChoices, feedPill, feedTitle } from './feed-model';

/**
 * One feed card.
 *
 * @param {Object}   props
 * @param {Object}   props.target   Feed target.
 * @param {boolean}  props.canEdit  The person may edit the task.
 * @param {Function} props.onRemove Ask to remove it.
 */
export function FeedCard( { target, canEdit, onRemove } ) {
	const pill = feedPill( target.display_status );
	const byRule = target.included_by === 'rule';
	return (
		<Card
			as="section"
			padding="sm"
			className="eo-publish-card eo-feed-card"
			data-state={ target.display_status }
			aria-label={ sprintf(
				/* translators: 1: card title, 2: status. */
				__( '%1$s, %2$s', 'editorialorbit' ),
				feedTitle( target ),
				pill.label
			) }
		>
			<div className="eo-publish-card__head">
				<span
					className="eo-publish-card__icon eo-feed-card__icon"
					aria-hidden="true"
				>
					{ __( 'F', 'editorialorbit' ) }
				</span>
				<div className="eo-publish-card__name">
					<h3 className="eo-publish-card__title">
						{ feedTitle( target ) }
					</h3>
					<span className="eo-publish-card__sub">
						{ byRule
							? __(
									'Its rule matches this task. Change the rule to leave it out.',
									'editorialorbit'
							  )
							: __(
									'Goes out with the feed when the post is published.',
									'editorialorbit'
							  ) }
					</span>
				</div>
				<StatusPill
					status={ pill.status }
					flag={ pill.flag }
					label={ pill.label }
					className={
						pill.afterApproval
							? 'eo-publish-card__pill--after-approval'
							: undefined
					}
				/>
			</div>
			<div className="eo-publish-card__line">
				<span className="eo-publish-card__where">
					{ target.feed?.deleted && (
						<span className="eo-publish-card__when">
							{ __( 'This feed was deleted.', 'editorialorbit' ) }
						</span>
					) }
				</span>
				<span className="eo-publish-card__actions">
					{ target.view_url && (
						<Button
							variant="tertiary"
							size="sm"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ target.view_url }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'View feed', 'editorialorbit' ) }
						</Button>
					) }
					{ canEdit && target.removable && (
						<Button
							variant="tertiary"
							size="sm"
							onClick={ () => onRemove( target ) }
						>
							{ __( 'Remove', 'editorialorbit' ) }
						</Button>
					) }
				</span>
			</div>
		</Card>
	);
}

/**
 * "Add a feed": one feed at a time.
 *
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {Object}   props.task    Task.
 * @param {boolean}  props.open    Open.
 * @param {Array}    props.added   The task's feed targets.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onAdded After saving.
 */
export function AddFeedDialog( { api, task, open, added, onClose, onAdded } ) {
	const toast = useToast();
	const [ choices, setChoices ] = useState( null );
	const [ picked, setPicked ] = useState( '' );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setChoices( null );
		setPicked( '' );
		api( '/feeds' )
			.then( ( feeds ) => setChoices( feedChoices( feeds, added ) ) )
			.catch( () => setChoices( [] ) );
	}, [ api, open, added ] );

	const save = async () => {
		try {
			await api( `/tasks/${ task.id }/targets`, {
				method: 'PUT',
				data: {
					targets: [
						{ target_type: 'feed', feed_id: Number( picked ) },
					],
				},
			} );
			const name =
				( choices || [] ).find( ( c ) => String( c.id ) === picked )
					?.name || '';
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %s: feed name. */
					__( 'Added %s', 'editorialorbit' ),
					name
				),
			} );
			onAdded();
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Add a feed', 'editorialorbit' ) }
			description={ __(
				'The post goes out with the feed once it’s published.',
				'editorialorbit'
			) }
			size="sm"
			primaryAction={ {
				label: __( 'Add', 'editorialorbit' ),
				onAction: save,
				disabledReason: picked
					? undefined
					: __( 'Choose a feed first', 'editorialorbit' ),
			} }
		>
			{ choices === null && (
				<SkeletonRows
					rows={ 2 }
					label={ __( 'Loading feeds', 'editorialorbit' ) }
				/>
			) }
			{ choices && ! choices.length && (
				<EmptyState
					size="inline"
					message={ __(
						'No feeds yet. Add one in Settings › Sites & feeds.',
						'editorialorbit'
					) }
				/>
			) }
			{ choices && choices.length > 0 && (
				<RadioGroup
					label={ __( 'Feed', 'editorialorbit' ) }
					value={ picked }
					onChange={ setPicked }
				>
					{ choices.map( ( feed ) => (
						<Radio
							key={ feed.id }
							value={ String( feed.id ) }
							label={ feed.name }
							disabled={ feed.added }
							description={
								feed.added
									? __( 'Already added', 'editorialorbit' )
									: undefined
							}
						/>
					) ) }
				</RadioGroup>
			) }
			<p className="eo-add-sites__manage">
				<a href="admin.php?page=eorb-settings&tab=sites">
					{ __( 'Manage sites & feeds', 'editorialorbit' ) }
				</a>
			</p>
		</Dialog>
	);
}

/**
 * The Remove confirm of a feed card.
 *
 * @param {Object}   props
 * @param {Object}   props.target   Target to remove (null closes).
 * @param {Function} props.onClose  Close.
 * @param {Function} props.onRemove Remove it.
 */
export function RemoveFeedDialog( { target, onClose, onRemove } ) {
	return (
		<Dialog
			open={ Boolean( target ) }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ target ? feedTitle( target ) : '' }
			description={ __(
				'The post leaves this feed the next time readers check it. The task’s History records it.',
				'editorialorbit'
			) }
			size="sm"
			primaryAction={ {
				label: __( 'Remove from feed', 'editorialorbit' ),
				tone: 'danger',
				onAction: onRemove,
			} }
		/>
	);
}
