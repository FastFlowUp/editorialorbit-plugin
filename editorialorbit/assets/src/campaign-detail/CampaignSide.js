/**
 * The campaign page's Comments · Files panel (M1-T105, EO-PLAN-028; SCR-PLAN-08 "Panel
 * tabs"), under the health, dates and progress card. `&rail=comments|attachments` keeps the
 * open tab in the URL.
 *
 * - Comments: the shared CommentsPanel with `objectType="campaign"`; anyone who can view
 *   the campaign reads and writes them, @mentions offer only people who can view it.
 * - Files: the shared FilesPanel on `/campaigns/{id}/attachments`; adding and removing need
 *   `eorb_manage_campaigns` (plus `upload_files` to add), so others only read and download.
 */
import { __ } from '@wordpress/i18n';
import { Card, Tab, TabList, TabPanel, Tabs } from '@editorialorbit/ui';
import { CommentsPanel } from '../common/comments/CommentsPanel';
import { FilesPanel } from '../task/files/FilesPanel';

/** Panel tabs, in order (`&rail=`). */
export const RAILS = [ 'comments', 'attachments' ];

/**
 * @param {Object}   props
 * @param {number}   props.campaignId Campaign.
 * @param {Object}   props.boot       Boot data.
 * @param {Function} props.api        REST client.
 * @param {boolean}  props.canManage  May add and remove files.
 * @param {Object}   [props.uploads]  `{max_size, can_upload}` (CampaignScreens.php).
 * @param {string}   props.rail       Open tab.
 * @param {Function} props.onRail     `( rail ) => void`.
 */
export function CampaignSide( {
	campaignId,
	boot,
	api,
	canManage,
	uploads,
	rail,
	onRail,
} ) {
	return (
		<Card
			as="section"
			className="eo-campaign-side"
			aria-label={ __( 'Comments and files', 'editorialorbit' ) }
		>
			<Tabs selectedId={ rail } onSelect={ onRail }>
				<TabList
					className="eo-campaign-side__tabs"
					aria-label={ __( 'Comments and files', 'editorialorbit' ) }
				>
					<Tab id="comments">
						{ __( 'Comments', 'editorialorbit' ) }
					</Tab>
					<Tab id="attachments">
						{ __( 'Files', 'editorialorbit' ) }
					</Tab>
				</TabList>
				<TabPanel tabId="comments">
					<CommentsPanel
						objectType="campaign"
						objectId={ campaignId }
						boot={ boot }
					/>
				</TabPanel>
				<TabPanel tabId="attachments">
					<FilesPanel
						objectType="campaign"
						objectId={ campaignId }
						boot={ boot }
						api={ api }
						canEdit={ canManage }
						uploads={ uploads }
					/>
				</TabPanel>
			</Tabs>
		</Card>
	);
}

export default CampaignSide;
