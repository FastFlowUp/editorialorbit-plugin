/**
 * Small pieces shared by Home's blocks: the campaign marker, the date helpers bound to
 * the site's settings, and the screen-reader-friendly row meta.
 */
import { dateI18n } from '@wordpress/date';
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { IconCalendar, useDateAdapter } from '@editorialorbit/ui';
import { CampaignTag } from '../common/components/CampaignTag';

/**
 * The campaign as a soft tag tinted with its colour (round 6; the Task shape has
 * `campaign`).
 *
 * @param {Object} props
 * @param {Object} props.campaign `{id, title, color}` or null.
 */
export function CampaignMark( { campaign } ) {
	return (
		<CampaignTag
			campaign={ campaign }
			size="sm"
			className="eo-home__campaign"
		/>
	);
}

/**
 * The due date as a chip: a calendar icon and the date, red with "!" when overdue. An
 * empty chip still takes its column, so rows line up.
 *
 * @param {Object}  props
 * @param {string}  props.label     Words to show ('' for none).
 * @param {boolean} [props.overdue] Past its due date.
 */
export function DueChip( { label, overdue = false } ) {
	if ( ! label ) {
		return <span className="eo-home__due eo-home__due--none" />;
	}
	return (
		<span
			className={
				overdue ? 'eo-home__due eo-home__due--over' : 'eo-home__due'
			}
		>
			{ overdue ? (
				<>
					<span className="eo-home__bang" aria-hidden="true">
						!
					</span>
					<span className="eo-visually-hidden">
						{ __( 'Overdue:', 'editorialorbit' ) }
					</span>
				</>
			) : (
				<IconCalendar
					size={ 13 }
					strokeWidth={ 2 }
					aria-hidden
					className="eo-home__due-icon"
				/>
			) }
			{ label }
		</span>
	);
}

/**
 * Secondary line: campaign · text, separated by a middle dot.
 *
 * @param {Object} props
 * @param {Object} props.campaign Campaign or null.
 * @param {string} props.text     The hint.
 */
export function RowSecondary( { campaign, text } ) {
	const hasCampaign = Boolean( campaign?.title );
	return (
		<span className="eo-home__secondary">
			<CampaignMark campaign={ campaign } />
			{ hasCampaign && text && (
				<span className="eo-home__dot" aria-hidden="true">
					·
				</span>
			) }
			{ text && <span className="eo-home__hint">{ text }</span> }
		</span>
	);
}

/**
 * Site-aware date helpers: today, week start, short dates and "is it today".
 *
 * @return {Object} Helpers.
 */
export function useHomeDates() {
	const adapter = useDateAdapter();

	return useMemo( () => {
		const today = adapter.today();
		const toLocalDate = ( value ) => adapter.toLocalDate( value );
		return {
			today,
			weekStartsOn: adapter.weekStartsOn,
			toLocalDate,
			/* translators: short date format for due dates, PHP date() syntax, e.g. "6 Nov". */
			shortDate: ( iso ) =>
				dateI18n( __( 'j M', 'editorialorbit' ), iso ),
			shortDateTime: ( iso ) =>
				/* translators: short date and time format, PHP date() syntax, e.g. "12 Nov, 09:00". */
				dateI18n( __( 'j M, H:i', 'editorialorbit' ), iso ),
			weekday: ( iso ) => dateI18n( 'D', iso ),
			/* translators: the date above the greeting, PHP date() syntax, e.g. "Monday 9 November 2026". */
			longToday: () => dateI18n( __( 'l j F Y', 'editorialorbit' ) ),
			hour: () => Number( dateI18n( 'G' ) ),
			/**
			 * "Today", or the short date.
			 *
			 * @param {string} iso Due date.
			 * @return {string} Label.
			 */
			dueLabel: ( iso ) =>
				toLocalDate( iso ) === today
					? __( 'Today', 'editorialorbit' )
					: dateI18n( __( 'j M', 'editorialorbit' ), iso ),
		};
	}, [ adapter ] );
}
