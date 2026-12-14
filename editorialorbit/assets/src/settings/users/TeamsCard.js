/**
 * Teams on Settings › Users & roles (SCR-SET-17; EO-SET-016, R47b, R79; M1-T61).
 *
 * A team is an EditorialOrbit group of people, not a WordPress role: it can be given a step
 * and its members see the task in "My team's work". Each change saves straight away from
 * its dialog (`POST /teams`, `PATCH /teams/{id}`, `PUT /teams/{id}/members`,
 * `DELETE /teams/{id}`); deleting a team that steps use asks who takes them over.
 */
import {
	forwardRef,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	Banner,
	Button,
	Card,
	CardHeader,
	Dialog,
	EmptyState,
	FormField,
	Input,
	List,
	ListItem,
	SkeletonRows,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { AssigneePicker } from '../../common/components/AssigneePicker';
import { errorMessage, fieldErrors } from '../api';
import {
	TEAM_NAME_MAX,
	inUse,
	memberIds,
	sameIds,
	teamSummary,
	usageLines,
	validateTeam,
} from './teams-utils';

const EMPTY_FORM = { name: '', description: '', members: [] };

/**
 * Picker values and labels for a team's members.
 *
 * @param {Object} team Team with `members`.
 * @return {Array<{type: string, value: number, label: string}>} Members.
 */
const membersOf = ( team ) =>
	( team?.members || [] ).map( ( member ) => ( {
		type: 'user',
		value: member.id,
		label: member.name,
	} ) );

/**
 * Add or edit a team.
 *
 * @param {Object}      props
 * @param {boolean}     props.open    Shown.
 * @param {Object|null} props.team    The team being edited, or null for a new one.
 * @param {Function}    props.api     REST fetcher.
 * @param {Function}    props.onClose Close.
 * @param {Function}    props.onSaved `( team ) => void` after a save.
 */
function TeamDialog( { open, team, api, onClose, onSaved } ) {
	const [ values, setValues ] = useState( EMPTY_FORM );
	const [ errors, setErrors ] = useState( {} );

	useEffect( () => {
		if ( open ) {
			setValues(
				team
					? {
							name: team.name,
							description: team.description || '',
							members: membersOf( team ),
					  }
					: EMPTY_FORM
			);
			setErrors( {} );
		}
	}, [ open, team ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => {
			const next = { ...current };
			delete next[ key ];
			return next;
		} );
	};

	const fail = ( error ) => {
		const fields = fieldErrors( error ) || {};
		if ( error?.code === 'eorb_member_invalid' ) {
			fields.members = errorMessage( error );
		}
		setErrors( fields );
		throw new Error( errorMessage( error ) );
	};

	const save = async () => {
		const invalid = validateTeam( values );
		if ( Object.keys( invalid ).length ) {
			setErrors( invalid );
			throw new Error( invalid.name );
		}
		const ids = memberIds( values.members );
		const name = values.name.trim();
		let saved;
		try {
			if ( ! team ) {
				saved = await api( '/teams', {
					method: 'POST',
					data: {
						name,
						description: values.description,
						member_ids: ids,
					},
				} );
			} else {
				saved = team;
				if (
					name !== team.name ||
					values.description !== ( team.description || '' )
				) {
					saved = await api( `/teams/${ team.id }`, {
						method: 'PATCH',
						data: { name, description: values.description },
					} );
				}
				const before = ( team.members || [] ).map( ( m ) => m.id );
				if ( ! sameIds( ids, before ) ) {
					saved = await api( `/teams/${ team.id }/members`, {
						method: 'PUT',
						data: { member_ids: ids },
					} );
				}
			}
		} catch ( error ) {
			fail( error );
		}
		onSaved( saved );
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				team
					? __( 'Edit team', 'editorialorbit' )
					: __( 'Add team', 'editorialorbit' )
			}
			description={ __(
				'A team can be given a step. Everyone in it sees the task in “My team’s work”. Being in a team doesn’t change what someone can do.',
				'editorialorbit'
			) }
			size="md"
			primaryAction={ {
				label: __( 'Save team', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-users-team-form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					required
					error={ errors.name }
					counter={ {
						value: values.name.length,
						max: TEAM_NAME_MAX,
					} }
				>
					<Input
						value={ values.name }
						onChange={ ( value ) => set( 'name', value ) }
						maxLength={ TEAM_NAME_MAX }
						width="full"
						placeholder={ __(
							'For example, Legal',
							'editorialorbit'
						) }
					/>
				</FormField>
				<FormField
					label={ __( 'Description', 'editorialorbit' ) }
					optional
					error={ errors.description }
				>
					<Textarea
						value={ values.description }
						onChange={ ( value ) => set( 'description', value ) }
						rows={ 2 }
					/>
				</FormField>
				<FormField
					label={ __( 'People', 'editorialorbit' ) }
					help={ __(
						'Anyone who can see the plan can join.',
						'editorialorbit'
					) }
					error={ errors.members }
				>
					<AssigneePicker
						multiple
						kinds={ [ 'user' ] }
						value={ values.members }
						known={ values.members }
						onChange={ ( members ) => set( 'members', members ) }
						fetcher={ api }
						placeholder={ __(
							'Type a name to add people',
							'editorialorbit'
						) }
					/>
				</FormField>
			</div>
		</Dialog>
	);
}

/**
 * Delete a team; asks for a replacement when steps use it (R79).
 *
 * @param {Object}      props
 * @param {Object|null} props.target    `{team, usedBy}` or null.
 * @param {Function}    props.api       REST fetcher.
 * @param {Function}    props.onClose   Close.
 * @param {Function}    props.onDeleted `( team ) => void`.
 * @param {Function}    props.onUsage   `( usedBy ) => void` when the server says it's in use.
 */
function DeleteTeamDialog( { target, api, onClose, onDeleted, onUsage } ) {
	const [ replacement, setReplacement ] = useState( null );
	const team = target?.team;
	const usedBy = target?.usedBy;
	const needsReplacement = inUse( usedBy );

	useEffect( () => {
		setReplacement( null );
	}, [ team?.id ] );

	const remove = async () => {
		try {
			await api( `/teams/${ team.id }`, {
				method: 'DELETE',
				data: needsReplacement ? { replacement } : undefined,
			} );
		} catch ( error ) {
			if ( error?.code === 'eorb_team_in_use' && error?.data?.used_by ) {
				onUsage( error.data.used_by );
			}
			throw new Error( errorMessage( error ) );
		}
		onDeleted( team );
	};

	const lines = usageLines( usedBy );

	return (
		<Dialog
			open={ Boolean( team ) }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				team
					? sprintf(
							/* translators: %s: team name. */
							__( 'Delete “%s”?', 'editorialorbit' ),
							team.name
					  )
					: ''
			}
			description={
				needsReplacement
					? __(
							'Steps are given to this team. Choose who takes them over before you delete it.',
							'editorialorbit'
					  )
					: __(
							'The people stay in WordPress. Only the group is removed.',
							'editorialorbit'
					  )
			}
			size="sm"
			primaryAction={ {
				label: __( 'Delete team', 'editorialorbit' ),
				tone: 'danger',
				onAction: remove,
				disabledReason:
					needsReplacement && ! replacement
						? __(
								'Choose who takes over the steps first',
								'editorialorbit'
						  )
						: undefined,
			} }
		>
			{ needsReplacement && (
				<div className="eo-users-team-form">
					<ul className="eo-users-usage">
						{ lines.map( ( line ) => (
							<li key={ line }>{ line }</li>
						) ) }
					</ul>
					<FormField
						label={ __( 'Give these steps to', 'editorialorbit' ) }
						required
					>
						<AssigneePicker
							kinds={ [ 'user', 'team' ] }
							value={ replacement }
							onChange={ setReplacement }
							exclude={
								team ? [ { type: 'team', value: team.id } ] : []
							}
							fetcher={ api }
							placeholder={ __(
								'Type a name or choose a team',
								'editorialorbit'
							) }
						/>
					</FormField>
				</div>
			) }
		</Dialog>
	);
}

/**
 * The Teams card.
 *
 * @param {Object}   props
 * @param {Function} props.api REST fetcher.
 */
export const TeamsCard = forwardRef( function TeamsCard( { api }, ref ) {
	const toast = useToast();
	const [ teams, setTeams ] = useState( null );
	const [ usage, setUsage ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ checking, setChecking ] = useState( 0 );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			const list = await api( '/teams?per_page=100&include_members=1' );
			setTeams( list || [] );
			// "used by N sets of steps" needs each team's usage.
			const entries = await Promise.all(
				( list || [] ).map( ( team ) =>
					api( `/teams/${ team.id }` ).then(
						( full ) => [ team.id, full.used_by ],
						() => [ team.id, undefined ]
					)
				)
			);
			setUsage( Object.fromEntries( entries ) );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const askDelete = async ( team ) => {
		setChecking( team.id );
		try {
			const full = await api( `/teams/${ team.id }` );
			setUsage( ( current ) => ( {
				...current,
				[ team.id ]: full.used_by,
			} ) );
			setDeleting( { team, usedBy: full.used_by } );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		} finally {
			setChecking( 0 );
		}
	};

	const header = (
		<CardHeader
			title={ __( 'Teams', 'editorialorbit' ) }
			description={ __(
				'Group people so a step can go to the whole team. Being in a team doesn’t change what someone can do.',
				'editorialorbit'
			) }
			headingLevel={ 2 }
			actions={
				teams?.length ? (
					<Button
						variant="secondary"
						onClick={ () => setEditing( { team: null } ) }
					>
						{ __( 'Add team', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		/>
	);

	let body;
	if ( loadError ) {
		body = (
			<div className="eo-users__card-body">
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ loadError }
				</Banner>
			</div>
		);
	} else if ( ! teams ) {
		body = (
			<SkeletonRows
				rows={ 2 }
				rowHeight={ 64 }
				label={ __( 'Loading teams', 'editorialorbit' ) }
			/>
		);
	} else if ( ! teams.length ) {
		body = (
			<EmptyState
				size="inline"
				message={ __(
					'Group people who work together, then assign Steps to the whole team.',
					'editorialorbit'
				) }
				action={
					<Button
						variant="secondary"
						onClick={ () => setEditing( { team: null } ) }
					>
						{ __( 'Add team', 'editorialorbit' ) }
					</Button>
				}
			/>
		);
	} else {
		body = (
			<List
				variant="flush"
				label={ __( 'Teams', 'editorialorbit' ) }
				className="eo-users-teams"
			>
				{ teams.map( ( team ) => (
					<ListItem
						key={ team.id }
						data-team={ team.id }
						leading={
							<Avatar
								name={ team.name }
								id={ `team-${ team.id }` }
								kind="team"
								size="md"
								decorative
							/>
						}
						title={ team.name }
						secondary={ [
							teamSummary( team, usage[ team.id ] ),
							team.description,
						]
							.filter( Boolean )
							.join( ' · ' ) }
						trailing={
							team.members?.length ? (
								<AvatarGroup
									max={ 4 }
									size="sm"
									label={ sprintf(
										/* translators: %s: team name. */
										__( 'People in %s', 'editorialorbit' ),
										team.name
									) }
								>
									{ team.members.map( ( member ) => (
										<Avatar
											key={ member.id }
											name={ member.name }
											id={ member.id }
											src={ member.avatar || undefined }
											tooltip
										/>
									) ) }
								</AvatarGroup>
							) : undefined
						}
						actions={
							<>
								<Button
									variant="tertiary"
									size="sm"
									onClick={ () => setEditing( { team } ) }
									aria-label={ sprintf(
										/* translators: %s: team name. */
										__( 'Edit %s', 'editorialorbit' ),
										team.name
									) }
								>
									{ __( 'Edit', 'editorialorbit' ) }
								</Button>
								<Button
									variant="tertiary"
									size="sm"
									loading={ checking === team.id }
									onClick={ () => askDelete( team ) }
									aria-label={ sprintf(
										/* translators: %s: team name. */
										__( 'Delete %s', 'editorialorbit' ),
										team.name
									) }
								>
									{ __( 'Delete', 'editorialorbit' ) }
								</Button>
							</>
						}
					/>
				) ) }
			</List>
		);
	}

	return (
		<Card
			as="section"
			padding="none"
			className="eo-users__card eo-users__teams"
			aria-label={ __( 'Teams', 'editorialorbit' ) }
			ref={ ref }
			id="eo-users-teams"
		>
			{ header }
			{ body }
			<TeamDialog
				open={ editing !== null }
				team={ editing?.team || null }
				api={ api }
				onClose={ () => setEditing( null ) }
				onSaved={ () => {
					setEditing( null );
					toast.show( {
						variant: 'success',
						message: __( 'Team saved.', 'editorialorbit' ),
					} );
					load();
				} }
			/>
			<DeleteTeamDialog
				target={ deleting }
				api={ api }
				onClose={ () => setDeleting( null ) }
				onUsage={ ( usedBy ) =>
					setDeleting( ( current ) =>
						current ? { ...current, usedBy } : current
					)
				}
				onDeleted={ () => {
					setDeleting( null );
					toast.show( {
						variant: 'success',
						message: __( 'Team deleted.', 'editorialorbit' ),
					} );
					load();
				} }
			/>
		</Card>
	);
} );
