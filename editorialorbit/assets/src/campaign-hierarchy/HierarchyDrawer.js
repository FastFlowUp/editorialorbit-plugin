/**
 * The hierarchy drawer on the campaign page (SCR-PLAN-08 "Campaign tree", EO-PLAN-026,
 * M1-T103): the campaign's tree from its top-level ancestor down
 * (`GET /campaigns/{id}?include[]=tree`), every level open, this campaign highlighted
 * (`aria-current`), each row with its number of sub-campaigns, health chip and done vs late
 * bar (rolled up, EO-PLAN-027). A row is a link to that campaign. The footer offers "Add
 * sub-campaign" and "Move…" for people who manage campaigns.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Drawer,
	IconPlus,
	Skeleton,
	TreeList,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { HealthChip } from '../common/components/HealthChip';
import { ProgressCell } from '../common/parts';
import { treeIds, treeItems } from './tree';
import './hierarchy-drawer.scss';

/**
 * The end of a tree row: health chip and progress bar.
 *
 * @param {Object} campaign Tree node.
 * @return {import('react').ReactNode} Content.
 */
function trailing( campaign ) {
	return (
		<span className="eo-hierarchy-drawer__trailing">
			<HealthChip
				health={ campaign.health }
				manual={ campaign.health_manual }
				note={ campaign.health_note || undefined }
			/>
			<ProgressCell campaign={ campaign } />
		</span>
	);
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open             Shown.
 * @param {Function} props.onOpenChange     Called with false to close.
 * @param {Function} props.api              REST client.
 * @param {number}   props.campaignId       The campaign the page shows.
 * @param {number}   [props.version]        Bumped after a change to reload.
 * @param {Function} [props.onAddSub]       "Add sub-campaign" (omit to hide).
 * @param {boolean}  [props.addSubDisabled] Too deep for a sub-campaign.
 * @param {Function} [props.onMove]         "Move…" (omit to hide).
 */
export function HierarchyDrawer( {
	open,
	onOpenChange,
	api,
	campaignId,
	version = 0,
	onAddSub,
	addSubDisabled = false,
	onMove,
} ) {
	const [ tree, setTree ] = useState( null );
	const [ failure, setFailure ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		let live = true;
		setFailure( '' );
		api( `/campaigns/${ campaignId }`, {
			query: { include: [ 'tree' ] },
		} )
			.then( ( data ) => {
				if ( live ) {
					setTree( data?.tree || null );
				}
			} )
			.catch( ( error ) => {
				if ( live ) {
					setFailure(
						errorMessage(
							error,
							__(
								'Couldn’t load the hierarchy. Check your connection and try again.',
								'editorialorbit'
							)
						)
					);
				}
			} );
		return () => {
			live = false;
		};
	}, [ open, api, campaignId, version, attempt ] );

	const items = useMemo( () => treeItems( tree, trailing ), [ tree ] );
	const expanded = useMemo(
		() => treeIds( tree ).map( ( id ) => String( id ) ),
		[ tree ]
	);

	const footer =
		onAddSub || onMove ? (
			<div className="eo-hierarchy-drawer__footer">
				{ onAddSub && (
					<Button
						variant="secondary"
						icon={ IconPlus }
						onClick={ onAddSub }
						disabled={ addSubDisabled }
					>
						{ __( 'Add sub-campaign', 'editorialorbit' ) }
					</Button>
				) }
				{ onMove && (
					<Button variant="secondary" onClick={ onMove }>
						{ __( 'Move…', 'editorialorbit' ) }
					</Button>
				) }
			</div>
		) : undefined;

	let body;
	if ( failure ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => setAttempt( ( value ) => value + 1 ) }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ failure }
			</Banner>
		);
	} else if ( ! tree ) {
		body = (
			<div className="eo-hierarchy-drawer__loading">
				<Skeleton width="70%" />
				<Skeleton width="55%" />
				<Skeleton width="60%" />
			</div>
		);
	} else {
		body = (
			<>
				<p className="eo-hierarchy-drawer__intro">
					{ sprintf(
						/* translators: %s: top-level campaign title. */
						__(
							'%s and everything under it. Roll-ups include all levels.',
							'editorialorbit'
						),
						tree.title
					) }
				</p>
				<TreeList
					key={ tree.id }
					className="eo-hierarchy-drawer__tree"
					label={ __( 'Campaign hierarchy', 'editorialorbit' ) }
					items={ items }
					defaultExpanded={ expanded }
					current={ String( campaignId ) }
					maxDepth={ 5 }
				/>
			</>
		);
	}

	return (
		<Drawer
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Hierarchy', 'editorialorbit' ) }
			size="sm"
			footer={ footer }
			className="eo-hierarchy-drawer"
		>
			{ body }
		</Drawer>
	);
}

export default HierarchyDrawer;
