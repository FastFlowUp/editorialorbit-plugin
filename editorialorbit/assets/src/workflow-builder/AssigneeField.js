/**
 * Who does a step (SCR-WF-01 "Assignee"): chips for the people, teams, role or the task's
 * author already on it, a Person / Team / Role or Task author switch and a picker.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Button, Combobox, SegmentedControl } from '@editorialorbit/ui';
import { APPROVER_ROLE } from './utils';

/**
 * A stable key for an assignee.
 *
 * @param {{type: string, value?: number|string}} assignee Assignee.
 * @return {string} Key.
 */
export function assigneeKey( assignee ) {
	return assignee.value === undefined || assignee.value === null
		? assignee.type
		: `${ assignee.type }:${ assignee.value }`;
}

/**
 * @param {Object}   props
 * @param {Array}    props.value        Assignees `{type, value?, name}`.
 * @param {Function} props.onChange     `( list ) => void`.
 * @param {boolean}  props.isApproval   Whether the step approves.
 * @param {Array}    props.teams        Teams from `GET /teams`.
 * @param {Function} props.api          REST fetcher.
 * @param {string}   props.stepName     For labels.
 * @param {string}   [props.error]      Inline error.
 * @param {string}   props.id           Id of the picker (for the label).
 * @param {boolean}  [props.escalation] Who hears when the step is late: people and teams only.
 */
export default function AssigneeField( {
	value,
	onChange,
	isApproval,
	teams,
	api,
	stepName,
	error,
	id,
	escalation = false,
} ) {
	const [ kind, setKind ] = useState( 'person' );
	const [ picked, setPicked ] = useState( '' );

	const add = ( assignee ) => {
		const key = assigneeKey( assignee );
		if ( ! value.some( ( item ) => assigneeKey( item ) === key ) ) {
			onChange( [ ...value, assignee ] );
		}
	};

	const kinds = [
		{ value: 'person', label: __( 'Person', 'editorialorbit' ) },
		{ value: 'team', label: __( 'Team', 'editorialorbit' ) },
	];
	if ( ! escalation ) {
		kinds.push(
			isApproval
				? { value: 'role', label: __( 'Role', 'editorialorbit' ) }
				: {
						value: 'author',
						label: __( 'Task author', 'editorialorbit' ),
				  }
		);
	}
	const current = kinds.some( ( item ) => item.value === kind )
		? kind
		: 'person';

	const people = useMemo( () => {
		const known = new Map();
		const loader = async ( query ) => {
			const typed = query.trim();
			if ( typed.length < 2 ) {
				return [];
			}
			const list = await api(
				`/users?search=${ encodeURIComponent( typed ) }&can=${
					isApproval && ! escalation ? 'approve' : 'assign'
				}&per_page=20`
			);
			const options = ( Array.isArray( list ) ? list : [] ).map(
				( person ) => ( {
					value: `user:${ person.id }`,
					label: person.name,
					kind: 'person',
					avatarId: person.id,
				} )
			);
			options.forEach( ( option ) => known.set( option.value, option ) );
			return options;
		};
		loader.known = known;
		return loader;
	}, [ api, isApproval, escalation ] );

	const teamOptions = useMemo(
		() =>
			teams.map( ( team ) => ( {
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
				kind: 'team',
				avatarId: team.id,
			} ) ),
		[ teams ]
	);

	let picker;
	if ( current === 'author' ) {
		const has = value.some( ( item ) => item.type === 'author' );
		picker = (
			<Button
				variant="secondary"
				size="sm"
				disabled={ has }
				disabledReason={ __(
					'The task’s author already does this step',
					'editorialorbit'
				) }
				onClick={ () =>
					add( {
						type: 'author',
						name: __( 'The task’s author', 'editorialorbit' ),
					} )
				}
			>
				{ __( 'Add the task’s author', 'editorialorbit' ) }
			</Button>
		);
	} else if ( current === 'role' ) {
		const has = value.some(
			( item ) => item.type === 'role' && item.value === APPROVER_ROLE
		);
		picker = (
			<Button
				variant="secondary"
				size="sm"
				disabled={ has }
				disabledReason={ __(
					'Everyone with the Approver role is already listed',
					'editorialorbit'
				) }
				onClick={ () =>
					add( {
						type: 'role',
						value: APPROVER_ROLE,
						name: __( 'Approver', 'editorialorbit' ),
					} )
				}
			>
				{ __(
					'Add everyone with the Approver role',
					'editorialorbit'
				) }
			</Button>
		);
	} else {
		let placeholder = sprintf(
			/* translators: %s: step name. */
			__( 'Type a name to add someone to %s', 'editorialorbit' ),
			stepName
		);
		if ( current === 'team' ) {
			placeholder = sprintf(
				/* translators: %s: step name. */
				__( 'Choose a team for %s', 'editorialorbit' ),
				stepName
			);
		}
		if ( escalation ) {
			placeholder =
				current === 'team'
					? __( 'Choose a team to tell', 'editorialorbit' )
					: __( 'Type a name to tell someone', 'editorialorbit' );
		}
		const options = current === 'team' ? teamOptions : people;
		picker = (
			<Combobox
				id={ id }
				variant="people"
				options={ options }
				value={ picked }
				invalid={ Boolean( error ) }
				placeholder={ placeholder }
				onChange={ ( key ) => {
					const option =
						current === 'team'
							? teamOptions.find( ( item ) => item.value === key )
							: people.known.get( key );
					const match = /^(user|team):(\d+)$/.exec( String( key ) );
					if ( match ) {
						add( {
							type: match[ 1 ],
							value: Number( match[ 2 ] ),
							name: option?.label || '',
						} );
					}
					setPicked( '' );
				} }
			/>
		);
	}

	return (
		<div className="eo-wfb__who">
			{ value.length > 0 && (
				<ul className="eo-wfb__chips">
					{ value.map( ( assignee ) => (
						<li key={ assigneeKey( assignee ) }>
							<Badge
								variant="tag"
								onRemove={ () =>
									onChange(
										value.filter(
											( item ) =>
												assigneeKey( item ) !==
												assigneeKey( assignee )
										)
									)
								}
							>
								{ assignee.name ||
									__( 'Unknown', 'editorialorbit' ) }
							</Badge>
						</li>
					) ) }
				</ul>
			) }
			<div className="eo-wfb__who-pick">
				<SegmentedControl
					size="sm"
					label={
						escalation
							? __( 'Tell a person or a team', 'editorialorbit' )
							: __( 'Kind of assignee', 'editorialorbit' )
					}
					options={ kinds }
					value={ current }
					onChange={ setKind }
				/>
				<div className="eo-wfb__who-input">{ picker }</div>
			</div>
		</div>
	);
}
