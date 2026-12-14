/**
 * The header's campaign picker (EO-PLAN-033, SCR-WF-05 "Campaign breadcrumb", M1-T70): the
 * options it offers and the move with Undo. `campaign` on the task is null without
 * one, and missing while the campaigns module is off (no picker then).
 */
import { campaignOptions } from '../details/model';

/** The option value of "No campaign". */
export const NO_CAMPAIGN = '0';

/**
 * The picker's options: "No campaign" first (hidden while "Require a campaign" is on, R244),
 * then the campaigns with sub-campaigns under their parents ("Q4 Launch / Launch week").
 *
 * @param {Object} filters   `GET /tasks/filters`: `campaigns`, `require_campaign`.
 * @param {string} noneLabel "No campaign".
 * @return {{value: string, label: string}[]} Options.
 */
export function pickerOptions( filters, noneLabel ) {
	const options = campaignOptions( filters?.campaigns );
	return filters?.require_campaign
		? options
		: [ { value: NO_CAMPAIGN, label: noneLabel }, ...options ];
}

/**
 * Moves the task to another campaign (`PATCH /tasks/{id}` `campaign_id`), refreshes it and
 * shows a toast with Undo, which moves it back and refreshes again.
 *
 * @param {Object}   args
 * @param {Function} args.patch   `( data ) => Promise` for this task.
 * @param {Function} args.refresh Reload the task quietly.
 * @param {Object}   args.toast   useToast().
 * @param {?number}  args.from    Campaign ID now, or null.
 * @param {?number}  args.to      Campaign ID to move to, or null for none.
 * @param {Object}   args.copy    `{moved( title ), removed, failed( error ), undoFailed( error )}`.
 * @param {string}   [args.title] Title of the campaign moved to.
 * @return {Promise<boolean>} Whether it moved.
 */
export async function moveCampaign( {
	patch,
	refresh,
	toast,
	from,
	to,
	copy,
	title,
} ) {
	if ( ( from || null ) === ( to || null ) ) {
		return false;
	}
	try {
		await patch( { campaign_id: to || null } );
	} catch ( error ) {
		toast.show( { variant: 'error', message: copy.failed( error ) } );
		return false;
	}
	await refresh();
	toast.show( {
		message: to ? copy.moved( title || '' ) : copy.removed,
		onUndo: async () => {
			try {
				await patch( { campaign_id: from || null } );
				await refresh();
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: copy.undoFailed( error ),
				} );
			}
		},
	} );
	return true;
}
