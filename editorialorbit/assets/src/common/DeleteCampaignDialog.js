/**
 * Delete a campaign (SCR-PLAN-07 "Delete", EO-PLAN-011, EO-PLAN-023, M1-T100). Without
 * sub-campaigns it is a plain confirmation. With sub-campaigns it asks what happens to them,
 * "Move sub-campaigns up a level" (the default) or "Delete all sub-campaigns too", and says
 * how many campaigns and tasks are affected. Tasks are only unlinked, never deleted.
 *
 *   <DeleteCampaignDialog
 *     open={ open } onOpenChange={ setOpen } api={ api }
 *     campaign={ campaign } campaigns={ flatList }
 *     onDeleted={ ( result ) => … }
 *   />
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ConfirmDialog, RadioGroup } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { affectedText, deleteCounts } from './campaigns';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Function} props.api          REST client.
 * @param {Object}   [props.campaign]   The campaign to delete.
 * @param {Array}    [props.campaigns]  Every live campaign, flat (to count sub-campaigns).
 * @param {Function} [props.onDeleted]  Called with `{deleted, moved_up, tasks_unlinked}`.
 */
export function DeleteCampaignDialog( {
	open,
	onOpenChange,
	api,
	campaign,
	campaigns = [],
	onDeleted,
} ) {
	const [ children, setChildren ] = useState( 'move_up' );

	useEffect( () => {
		if ( open ) {
			setChildren( 'move_up' );
		}
	}, [ open ] );

	const counts = useMemo(
		() => deleteCounts( campaign, campaigns ),
		[ campaign, campaigns ]
	);
	const hasSubs = counts.subs > 0;

	const remove = async () => {
		try {
			const result = await api(
				`/campaigns/${ campaign.id }${
					hasSubs ? `?children=${ children }` : ''
				}`,
				{ method: 'DELETE' }
			);
			onDeleted?.( result );
		} catch ( failure ) {
			throw new Error(
				errorMessage(
					failure,
					__( 'Couldn’t delete the campaign.', 'editorialorbit' )
				)
			);
		}
	};

	const title = hasSubs
		? sprintf(
				/* translators: 1: campaign title, 2: number of sub-campaigns. */
				_n(
					'Delete “%1$s” and its %2$d sub-campaign?',
					'Delete “%1$s” and its %2$d sub-campaigns?',
					counts.subs,
					'editorialorbit'
				),
				campaign?.title || '',
				counts.subs
		  )
		: sprintf(
				/* translators: %s: campaign title. */
				__( 'Delete “%s”?', 'editorialorbit' ),
				campaign?.title || ''
		  );

	return (
		<ConfirmDialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ title }
			description={ __(
				'Tasks stay. They only lose the link to the deleted campaigns.',
				'editorialorbit'
			) }
			size={ hasSubs ? 'md' : 'sm' }
			className="eo-campaign-delete"
			primaryAction={ {
				label: __( 'Delete campaign', 'editorialorbit' ),
				tone: 'danger',
				onAction: remove,
			} }
		>
			{ hasSubs && (
				<div className="eo-campaign-delete__choice">
					<RadioGroup
						label={ __(
							'What happens to its sub-campaigns?',
							'editorialorbit'
						) }
						value={ children }
						onChange={ setChildren }
						options={ [
							{
								value: 'move_up',
								label: __(
									'Move sub-campaigns up a level',
									'editorialorbit'
								),
								description: __(
									'They keep their tasks and take this campaign’s place.',
									'editorialorbit'
								),
							},
							{
								value: 'delete',
								label: __(
									'Delete all sub-campaigns too',
									'editorialorbit'
								),
								description: __(
									'Their tasks are unlinked, never deleted.',
									'editorialorbit'
								),
							},
						] }
					/>
					<p className="eo-campaign-delete__counts">
						{ affectedText( counts ) }
					</p>
				</div>
			) }
		</ConfirmDialog>
	);
}

export default DeleteCampaignDialog;
