/**
 * The board's toolbar row (SCR-PLAN-02): Swimlanes on the left, "Card fields" on the right.
 */
import { __ } from '@wordpress/i18n';
import {
	Checkbox,
	IconButton,
	IconColumns,
	Popover,
	Select,
} from '@editorialorbit/ui';

/**
 * The swimlane choices. Campaign and Site lanes need their modules (R816): the Plan page's
 * boot data says which are on (`plan.modules`); unknown counts as on.
 *
 * @param {Object}  [modules]           `{ campaigns, sites }` from the boot data.
 * @param {boolean} [modules.campaigns] Campaigns (`plan_pro`) is on.
 * @param {boolean} [modules.sites]     Connected sites (`sites`) is on.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function laneOptions( modules = {} ) {
	return [
		{ value: 'none', label: __( 'None', 'editorialorbit' ) },
		{ value: 'assignee', label: __( 'Assignee', 'editorialorbit' ) },
		modules.campaigns !== false && {
			value: 'campaign',
			label: __( 'Campaign', 'editorialorbit' ),
		},
		modules.sites !== false && {
			value: 'site',
			label: __( 'Site', 'editorialorbit' ),
		},
	].filter( Boolean );
}

/**
 * The swimlane in use: a stored or linked lane whose module is off falls back to None.
 *
 * @param {string} lanes     Stored choice.
 * @param {Object} [modules] `{ campaigns, sites }`.
 * @return {string} A lane that's offered.
 */
export function availableLanes( lanes, modules = {} ) {
	return laneOptions( modules ).some( ( option ) => option.value === lanes )
		? lanes
		: 'none';
}

/**
 * The "Card fields" choices (ref ID off by default).
 *
 * @return {Array<{key: string, label: string}>} Fields.
 */
export function cardFieldOptions() {
	return [
		{ key: 'ref', label: __( 'Reference ID', 'editorialorbit' ) },
		{ key: 'campaign', label: __( 'Campaign', 'editorialorbit' ) },
		{ key: 'step', label: __( 'Current step', 'editorialorbit' ) },
		{ key: 'sites', label: __( 'Sites', 'editorialorbit' ) },
		{ key: 'due', label: __( 'Due date', 'editorialorbit' ) },
	];
}

/**
 * @param {Object}   props
 * @param {string}   props.lanes     Swimlane choice.
 * @param {Function} props.setLanes  Change it.
 * @param {Object}   props.fields    Card fields shown.
 * @param {Function} props.setField  `( key, on )`.
 * @param {Object}   [props.modules] `{ campaigns, sites }` (laneOptions).
 */
export function BoardToolbar( { lanes, setLanes, fields, setField, modules } ) {
	return (
		<div className="eo-plan-kanban__toolbar">
			<Select
				className="eo-plan-kanban__lanes"
				size="sm"
				variant="compact"
				inlineLabel={ __( 'Swimlanes', 'editorialorbit' ) }
				aria-label={ __( 'Swimlanes', 'editorialorbit' ) }
				value={ lanes }
				onChange={ setLanes }
				options={ laneOptions( modules ) }
			/>
			<Popover
				title={ __( 'Card fields', 'editorialorbit' ) }
				size="sm"
				placement="bottom-end"
				trigger={
					<IconButton
						icon={ IconColumns }
						label={ __( 'Card fields', 'editorialorbit' ) }
						variant="ghost"
						size="sm"
					/>
				}
			>
				<div className="eo-plan-kanban__fields">
					{ cardFieldOptions().map( ( option ) => (
						<Checkbox
							key={ option.key }
							label={ option.label }
							checked={ !! fields[ option.key ] }
							onChange={ ( on ) => setField( option.key, on ) }
						/>
					) ) }
				</div>
			</Popover>
		</div>
	);
}
