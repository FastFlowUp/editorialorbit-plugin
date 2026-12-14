/**
 * Edit a set of steps (SCR-SET-02 Edit; EO-WF-001, EO-SET-005; M1-T40). It changes the
 * name and who approves; saving publishes a new version (`PUT /workflows/{id}`), so tasks
 * already in progress keep the steps they started with. Adding steps is the builder's job
 * (SCR-WF-01, M1-T41).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Combobox,
	Dialog,
	FormField,
	Input,
	SkeletonText,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../api';
import {
	addAssignee,
	assigneeFromKey,
	assigneeKey,
	stepsForSave,
} from './steps-utils';

const APPROVER_ROLE = 'eorb_approver';

/**
 * The people who approve a step: removable chips and a picker for a person, a team or the
 * Approver role.
 *
 * @param {Object}   props
 * @param {Array}    props.value       Assignees `{type, value, name}`.
 * @param {Function} props.onChange    `( assignees ) => void`.
 * @param {Function} props.load        Combobox loader.
 * @param {string}   props.stepName    Step name, for labels.
 * @param {string}   [props.error]     Inline error.
 * @param {string}   [props.id]        Input id (from FormField).
 * @param {string}   [props.className] Unused; FormField may pass it.
 */
export function ApproverField( {
	value,
	onChange,
	load,
	stepName,
	error,
	className,
	...field
} ) {
	const [ picked, setPicked ] = useState( '' );

	return (
		<div className="eo-steps-edit__people">
			{ value.length > 0 && (
				<ul className="eo-steps-edit__chips">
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
			<Combobox
				{ ...field }
				variant="people"
				options={ load }
				value={ picked }
				invalid={ Boolean( error ) }
				placeholder={ sprintf(
					/* translators: %s: step name, e.g. "Approval". */
					__( 'Add who approves at %s', 'editorialorbit' ),
					stepName
				) }
				onChange={ ( key ) => {
					const option = load.known?.get( key );
					const assignee = assigneeFromKey( key, option?.label );
					if ( assignee ) {
						onChange( addAssignee( value, assignee ) );
					}
					setPicked( '' );
				} }
			/>
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.workflowId Set being edited, or null when closed.
 * @param {Function} props.api        REST fetcher.
 * @param {Function} props.onClose    Close the dialog.
 * @param {Function} props.onSaved    `( workflow ) => void` after a save.
 */
export default function StepsEditDialog( {
	workflowId,
	api,
	onClose,
	onSaved,
} ) {
	const [ workflow, setWorkflow ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ approvers, setApprovers ] = useState( {} );
	const [ teams, setTeams ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );
	const open = workflowId !== null;

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		let live = true;
		setWorkflow( null );
		setLoadError( '' );
		setErrors( {} );
		api( `/workflows/${ workflowId }` ).then(
			( data ) => {
				if ( ! live ) {
					return;
				}
				setWorkflow( data );
				setName( data.name );
				const next = {};
				( data.steps || [] ).forEach( ( step ) => {
					if ( step.is_approval ) {
						next[ step.step_key ] = step.assignees || [];
					}
				} );
				setApprovers( next );
			},
			( error ) => live && setLoadError( errorMessage( error ) )
		);
		api( '/teams?per_page=100' ).then(
			( list ) => live && setTeams( Array.isArray( list ) ? list : [] ),
			() => live && setTeams( [] )
		);
		return () => {
			live = false;
		};
	}, [ api, open, workflowId ] );

	// One loader for every approval step: the Approver role, teams, then people (2+ letters).
	const load = useMemo( () => {
		const known = new Map();
		const loader = async ( query ) => {
			const typed = query.trim();
			const needle = typed.toLowerCase();
			const matches = ( label ) =>
				! needle || label.toLowerCase().includes( needle );
			const roleName =
				Object.values( approvers )
					.flat()
					.find(
						( item ) =>
							item.type === 'role' && item.value === APPROVER_ROLE
					)?.name || __( 'Approver', 'editorialorbit' );
			const options = [];
			if ( matches( roleName ) ) {
				options.push( {
					value: `role:${ APPROVER_ROLE }`,
					label: roleName,
					hint: __( 'Everyone with this role', 'editorialorbit' ),
					group: __( 'Roles', 'editorialorbit' ),
					kind: 'team',
				} );
			}
			teams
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
	}, [ api, teams, approvers ] );

	const save = async () => {
		setErrors( {} );
		try {
			const saved = await api( `/workflows/${ workflowId }`, {
				method: 'PUT',
				data: {
					name: name.trim(),
					steps: stepsForSave( workflow.steps, approvers ),
				},
			} );
			onSaved( saved );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
				throw new Error(
					__( 'Fix the marked fields to save.', 'editorialorbit' )
				);
			}
			throw new Error( errorMessage( error ) );
		}
	};

	let body;
	if ( loadError ) {
		body = <Banner kind="error">{ loadError }</Banner>;
	} else if ( ! workflow ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading steps', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<div className="eo-steps-edit">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					error={ errors.name }
					required
				>
					<Input
						value={ name }
						onChange={ setName }
						maxLength={ 100 }
						width="full"
					/>
				</FormField>
				<div className="eo-steps-edit__steps">
					<h3 className="eo-steps-edit__heading">
						{ __( 'Steps', 'editorialorbit' ) }
					</h3>
					<ol className="eo-steps-edit__list">
						{ workflow.steps.map( ( step, index ) => (
							<li
								key={ step.step_key }
								className="eo-steps-edit__step"
							>
								<span
									className="eo-steps-edit__number"
									aria-hidden="true"
								>
									{ index + 1 }
								</span>
								<div className="eo-steps-edit__step-body">
									<p className="eo-steps-edit__step-name">
										{ step.name }
									</p>
									{ step.is_approval ? (
										<FormField
											label={ __(
												'Who approves',
												'editorialorbit'
											) }
											help={ __(
												'A person, a team or everyone with the Approver role. Admins can always approve.',
												'editorialorbit'
											) }
											error={ errors.assignees }
										>
											<ApproverField
												value={
													approvers[
														step.step_key
													] || []
												}
												onChange={ ( list ) =>
													setApprovers(
														( current ) => ( {
															...current,
															[ step.step_key ]:
																list,
														} )
													)
												}
												load={ load }
												stepName={ step.name }
												error={ errors.assignees }
											/>
										</FormField>
									) : (
										<p className="eo-steps-edit__who">
											{ ( step.assignees || [] )
												.map(
													( assignee ) =>
														assignee.name
												)
												.join( ', ' ) }
										</p>
									) }
								</div>
							</li>
						) ) }
					</ol>
				</div>
				{ workflow.in_flight > 0 && (
					<p className="eo-steps-edit__note">
						{ sprintf(
							/* translators: %d: number of tasks in progress. */
							_n(
								'%d task in progress keeps the steps it started with.',
								'%d tasks in progress keep the steps they started with.',
								workflow.in_flight,
								'editorialorbit'
							),
							workflow.in_flight
						) }
					</p>
				) }
			</div>
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				workflow
					? sprintf(
							/* translators: %s: name of the set of steps. */
							__( 'Edit “%s”', 'editorialorbit' ),
							workflow.name
					  )
					: __( 'Edit set of steps', 'editorialorbit' )
			}
			description={ __(
				'Changes apply to new tasks. Tasks in progress keep their steps.',
				'editorialorbit'
			) }
			size="md"
			primaryAction={ {
				label: __( 'Save steps', 'editorialorbit' ),
				onAction: save,
				disabledReason: workflow
					? undefined
					: __( 'The steps are still loading.', 'editorialorbit' ),
			} }
		>
			{ body }
		</Dialog>
	);
}
