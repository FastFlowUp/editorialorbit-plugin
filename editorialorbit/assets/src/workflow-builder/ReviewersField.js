/**
 * Reviewers of an approval step (SCR-WF-20, EO-WF-036, M1-T115): one row per reviewer with a
 * name ("Legal") and who reviews (a person, a team or the Approver role), up to 6, then
 * **Who must approve** and "Two different people must approve". Without rows the step keeps
 * one list of who approves (AssigneeField) and **Add reviewer** turns it into rows. Each row
 * has its own "Only when…" rule (EO-WF-037, M1-T117, OnlyWhen.js).
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Checkbox,
	Combobox,
	IconButton,
	IconClose,
	IconMore,
	IconPlus,
	Input,
	Menu,
	SegmentedControl,
} from '@editorialorbit/ui';
import {
	MAX_REVIEWERS,
	MAX_REVIEWER_NAME,
	addReviewer,
	changeReviewer,
	moveReviewer,
	removeReviewer,
} from './reviewers';
import { APPROVER_ROLE } from './utils';
import OnlyWhen from './OnlyWhen';
import { problemMessage } from './rules';

/**
 * One loader for every row's picker: the Approver role, teams, then people who can approve
 * (2+ letters).
 *
 * @param {Function} api   REST fetcher.
 * @param {Array}    teams Teams.
 * @return {Function} Combobox loader with `known` (key => option).
 */
function useLoader( api, teams ) {
	return useMemo( () => {
		const known = new Map();
		const loader = async ( query ) => {
			const typed = query.trim();
			const needle = typed.toLowerCase();
			const matches = ( label ) =>
				! needle || label.toLowerCase().includes( needle );
			const options = [];
			const role = __( 'Approver', 'editorialorbit' );
			if ( matches( role ) ) {
				options.push( {
					value: `role:${ APPROVER_ROLE }`,
					label: role,
					hint: __( 'Everyone with this role', 'editorialorbit' ),
					group: __( 'Roles', 'editorialorbit' ),
					kind: 'team',
				} );
			}
			( teams || [] )
				.filter( ( team ) => matches( team.name ) )
				.forEach( ( team ) =>
					options.push( {
						value: `team:${ team.id }`,
						label: team.name,
						hint: sprintf(
							/* translators: %d: number of people in the team. */
							_n(
								'%d person',
								'%d people',
								team.member_count || 0,
								'editorialorbit'
							),
							team.member_count || 0
						),
						group: __( 'Teams', 'editorialorbit' ),
						kind: 'team',
						avatarId: team.id,
					} )
				);
			if ( typed.length >= 2 ) {
				const people = await api(
					`/users?search=${ encodeURIComponent(
						typed
					) }&can=approve&per_page=20`
				);
				( Array.isArray( people ) ? people : [] ).forEach( ( person ) =>
					options.push( {
						value: `user:${ person.id }`,
						label: person.name,
						group: __( 'People', 'editorialorbit' ),
						kind: 'person',
						avatarId: person.id,
					} )
				);
			}
			options.forEach( ( option ) => known.set( option.value, option ) );
			return options;
		};
		loader.known = known;
		return loader;
	}, [ api, teams ] );
}

/**
 * The assignee from a picker key (`user:4`, `team:2`, `role:eorb_approver`).
 *
 * @param {string} key   Key.
 * @param {string} label Display name.
 * @return {Object|null} Assignee.
 */
function assigneeFromKey( key, label ) {
	const match = /^(user|team|role):([a-z0-9_]+)$/.exec( String( key ) );
	if ( ! match ) {
		return null;
	}
	return {
		type: match[ 1 ],
		value: match[ 1 ] === 'role' ? match[ 2 ] : Number( match[ 2 ] ),
		name: label || '',
	};
}

/**
 * One reviewer row.
 *
 * @param {Object}   props
 * @param {Object}   props.row      Row.
 * @param {number}   props.index    0-based position.
 * @param {number}   props.count    Rows.
 * @param {Function} props.load     Picker loader.
 * @param {boolean}  props.invalid  Whether the step's rows have a problem.
 * @param {Function} props.onChange `( patch ) => void`.
 * @param {Function} props.onMove   `( delta ) => void`.
 * @param {Function} props.onRemove Remove the row.
 * @param {Array}    props.choices  Rule fields (fieldChoices()), null while loading.
 * @param {string}   props.warning  Rule-schema warning for this row, or ''.
 */
function ReviewerRow( {
	row,
	index,
	count,
	load,
	invalid,
	onChange,
	onMove,
	onRemove,
	choices,
	warning,
} ) {
	const [ picked, setPicked ] = useState( '' );
	const label =
		row.name.trim() ||
		sprintf(
			/* translators: %d: reviewer number. */
			__( 'Reviewer %d', 'editorialorbit' ),
			index + 1
		);

	return (
		<li className="eo-wfb__reviewer">
			<Input
				value={ row.name }
				onChange={ ( name ) => onChange( { name } ) }
				maxLength={ MAX_REVIEWER_NAME }
				placeholder={ __( 'Name, e.g. Legal', 'editorialorbit' ) }
				aria-label={ sprintf(
					/* translators: %d: reviewer number. */
					__( 'Reviewer %d name', 'editorialorbit' ),
					index + 1
				) }
				invalid={ invalid && ! row.name.trim() }
				size="sm"
			/>
			<div className="eo-wfb__reviewer-who">
				{ row.assignee ? (
					<Badge
						variant="tag"
						onRemove={ () => onChange( { assignee: null } ) }
					>
						{ row.assignee.name ||
							__( 'Unknown', 'editorialorbit' ) }
					</Badge>
				) : (
					<Combobox
						variant="people"
						size="sm"
						options={ load }
						value={ picked }
						invalid={ invalid }
						aria-label={ sprintf(
							/* translators: %s: reviewer name. */
							__( 'Who reviews as %s', 'editorialorbit' ),
							label
						) }
						placeholder={ __(
							'Person, team or Approver role',
							'editorialorbit'
						) }
						onChange={ ( key ) => {
							const assignee = assigneeFromKey(
								key,
								load.known.get( key )?.label
							);
							if ( assignee ) {
								onChange( {
									assignee,
									name:
										row.name ||
										assignee.name.slice(
											0,
											MAX_REVIEWER_NAME
										),
								} );
							}
							setPicked( '' );
						} }
					/>
				) }
			</div>
			<Menu
				placement="bottom-end"
				trigger={
					<IconButton
						icon={ IconMore }
						size="sm"
						label={ sprintf(
							/* translators: %s: reviewer name. */
							__( 'More actions for %s', 'editorialorbit' ),
							label
						) }
					/>
				}
				items={ [
					{
						label: __( 'Move up', 'editorialorbit' ),
						disabled: index === 0,
						onSelect: () => onMove( -1 ),
					},
					{
						label: __( 'Move down', 'editorialorbit' ),
						disabled: index === count - 1,
						onSelect: () => onMove( 1 ),
					},
				] }
			/>
			<IconButton
				icon={ IconClose }
				size="sm"
				label={ sprintf(
					/* translators: %s: reviewer name. */
					__( 'Remove %s', 'editorialorbit' ),
					label
				) }
				onClick={ onRemove }
			/>
			<div className="eo-wfb__reviewer-rule">
				<OnlyWhen
					rule={ row.condition }
					choices={ choices }
					subject={ label }
					title={ sprintf(
						/* translators: %s: reviewer name, e.g. "Legal". */
						__( '%s reviews only when…', 'editorialorbit' ),
						label
					) }
					note={ sprintf(
						/* translators: %1$s: reviewer name, e.g. "Legal". */
						__(
							'Checked when the task reaches this step. If it doesn’t match, %1$s shows “Not needed”. If the task changes to match before the step ends, %1$s is added and told.',
							'editorialorbit'
						),
						label
					) }
					warning={ warning }
					onChange={ ( condition ) => onChange( { condition } ) }
				/>
			</div>
		</li>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.step     Approval step.
 * @param {Function} props.onChange `( patch ) => void` on the step.
 * @param {Array}    props.teams    Teams.
 * @param {Function} props.api      REST fetcher.
 * @param {Object}   props.errors   Step errors (`reviewers`, `review_mode`, `min_distinct_approvers`).
 * @param {Array}    props.choices  Rule fields (fieldChoices()), null while loading.
 * @param {Array}    props.problems This workflow's rule-schema problems.
 */
export default function ReviewersField( {
	step,
	onChange,
	teams,
	api,
	errors,
	choices = null,
	problems = [],
} ) {
	const load = useLoader( api, teams );
	const rows = step.reviewers || [];
	const full = rows.length >= MAX_REVIEWERS;
	const add = (
		<Button
			variant="secondary"
			size="sm"
			icon={ IconPlus }
			onClick={ () => onChange( addReviewer( step ) ) }
			disabled={ full }
			disabledReason={ sprintf(
				/* translators: %d: most reviewers on one step. */
				__( 'A step can have up to %d reviewers', 'editorialorbit' ),
				MAX_REVIEWERS
			) }
		>
			{ __( 'Add reviewer', 'editorialorbit' ) }
		</Button>
	);

	if ( ! rows.length ) {
		return (
			<div className="eo-wfb__reviewers">
				{ add }
				<p className="eo-wfb__muted">
					{ __(
						'Several reviewers review at the same time, for example Legal and Brand.',
						'editorialorbit'
					) }
				</p>
			</div>
		);
	}

	return (
		<div className="eo-wfb__reviewers">
			<ul
				className="eo-wfb__reviewer-list"
				aria-label={ __( 'Reviewers', 'editorialorbit' ) }
			>
				{ rows.map( ( row, index ) => (
					<ReviewerRow
						key={ row.uid }
						row={ row }
						index={ index }
						count={ rows.length }
						load={ load }
						invalid={ Boolean( errors.reviewers ) }
						choices={ choices }
						warning={ problemMessage(
							problems,
							step.step_key,
							row.key
						) }
						onChange={ ( patch ) =>
							onChange( changeReviewer( step, row.uid, patch ) )
						}
						onMove={ ( delta ) =>
							onChange( moveReviewer( step, row.uid, delta ) )
						}
						onRemove={ () =>
							onChange( removeReviewer( step, row.uid ) )
						}
					/>
				) ) }
			</ul>
			{ errors.reviewers && (
				<p className="eo-wfb__error" role="alert">
					{ errors.reviewers }
				</p>
			) }
			{ add }
			<div className="eo-wfb__who-must">
				<p className="eo-wfb__cap" aria-hidden="true">
					{ __( 'Who must approve', 'editorialorbit' ) }
				</p>
				<SegmentedControl
					size="sm"
					label={ __( 'Who must approve', 'editorialorbit' ) }
					options={ [
						{
							value: 'all',
							label: __( 'Everyone listed', 'editorialorbit' ),
						},
						{
							value: 'any',
							label: __( 'Any one of them', 'editorialorbit' ),
						},
					] }
					value={ step.review_mode === 'any' ? 'any' : 'all' }
					onChange={ ( mode ) => onChange( { review_mode: mode } ) }
				/>
				<Checkbox
					label={ __(
						'Two different people must approve',
						'editorialorbit'
					) }
					description={
						rows.length < 2
							? __(
									'Add a second reviewer first.',
									'editorialorbit'
							  )
							: __(
									'Counts people, not rows: someone listed twice approves once.',
									'editorialorbit'
							  )
					}
					checked={
						rows.length >= 2 &&
						Number( step.min_distinct_approvers ) === 2
					}
					disabled={ rows.length < 2 }
					invalid={ Boolean( errors.min_distinct_approvers ) }
					onChange={ ( on ) =>
						onChange( { min_distinct_approvers: on ? 2 : 1 } )
					}
				/>
				{ ( errors.review_mode || errors.min_distinct_approvers ) && (
					<p className="eo-wfb__error" role="alert">
						{ errors.review_mode || errors.min_distinct_approvers }
					</p>
				) }
			</div>
		</div>
	);
}
