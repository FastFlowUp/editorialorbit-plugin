/**
 * CampaignTag (R862 board cards, round 6 List and Home rows): a task's campaign as a soft
 * pill tinted with the campaign's colour, a dot in the full colour and the title in ink-2,
 * so any colour a person picks still reads (4.5:1 on a 10% tint). Not a link: the row or
 * card it sits in opens the task.
 *
 *   <CampaignTag campaign={ task.campaign } />
 */
import './campaign-tag.scss';

/**
 * @param {Object}      props
 * @param {Object|null} props.campaign    `{title, color}`; nothing renders without a title.
 * @param {'sm'|'md'}   [props.size]      Size (sm: 20px, md: 22px).
 * @param {string}      [props.className] Extra class.
 */
export function CampaignTag( { campaign, size = 'md', className } ) {
	if ( ! campaign?.title ) {
		return null;
	}
	return (
		<span
			className={ [
				'eo-campaign-tag',
				`eo-campaign-tag--${ size }`,
				className,
			]
				.filter( Boolean )
				.join( ' ' ) }
			style={
				campaign.color
					? { '--eo-campaign-tag': campaign.color }
					: undefined
			}
		>
			<span className="eo-campaign-tag__dot" aria-hidden="true" />
			<span className="eo-campaign-tag__name">{ campaign.title }</span>
		</span>
	);
}

export default CampaignTag;
