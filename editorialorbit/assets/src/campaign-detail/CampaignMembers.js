/**
 * The campaign page's Members card (M1-T102, EO-PLAN-024; SCR-PLAN-08 "Panel: members"), for
 * campaign managers, at the top of the right column.
 *
 * - Shows who can see the campaign: avatars, roles and a count, or "Everyone who can open
 *   Plan" when it has no members list (R89).
 * - Sub-campaigns get the "Inherit from parent" switch. On: members and labels come from the
 *   campaign `inherited_from` names, and change when it changes. Off: the campaign keeps a copy
 *   of them as its own, which "Edit" changes. Turning it back on asks first, because its own
 *   members and labels are replaced.
 * - "Edit" (campaigns using their own members) opens a dialog with People and Roles; leaving
 *   both empty opens the campaign to everyone who can open Plan.
 *
 * `window.editorialOrbitCampaigns.roles` lists the site's roles (CampaignScreens.php).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	Button,
	Card,
	Combobox,
	Dialog,
	FormField,
	IconTile,
	IconUsers,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import './campaign-members.scss';

/**
 * Roles from the boot data.
 *
 * @return {Array<{slug: string, name: string}>} Roles.
 */
export function siteRoles() {
	const roles = window.editorialOrbitCampaigns?.roles;
	return Array.isArray( roles ) ? roles : [];
}

/**
 * Whether the campaign takes its members and labels from a parent right now.
 *
 * @param {Object} campaign Campaign.
 * @return {boolean} Inherits.
 */
export function inherits( campaign ) {
	return !! ( campaign?.parent_id && campaign?.inherit_from_parent );
}

/**
 * One line about who can see the campaign.
 *
 * @param {Object|null} members `{users, roles}` or null.
 * @param {Array}       roles   `{slug, name}` roles.
 * @return {string} Summary.
 */
export function membersSummary( members, roles = [] ) {
	if ( ! members ) {
		return __( 'Everyone who can open Plan', 'editorialorbit' );
	}
	const users = members.users || [];
	const names = ( members.roles || [] ).map(
		( slug ) => roles.find( ( role ) => role.slug === slug )?.name || slug
	);
	const parts = [ ...names ];
	if ( users.length ) {
		parts.push(
			sprintf(
				/* translators: %d: number of people. */
				_n( '%d person', '%d people', users.length, 'editorialorbit' ),
				users.length
			)
		);
	}
	return parts.length
		? parts.join( ' · ' )
		: __( 'Only the owner and campaign managers', 'editorialorbit' );
}

/**
 * The PATCH body of the Members dialog: null when both lists are empty (open to everyone).
 *
 * @param {string[]} users Chosen user IDs.
 * @param {string[]} roles Chosen role slugs.
 * @return {{members: Object|null}} Body.
 */
export function membersRequest( users, roles ) {
	if ( ! users.length && ! roles.length ) {
		return { members: null };
	}
	return {
		members: {
			users: users.map( Number ),
			roles: [ ...roles ],
		},
	};
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Function} props.api          REST client.
 * @param {Object}   props.campaign     Campaign.
 * @param {Array}    props.people       `{id, name}` people.
 * @param {Array}    props.roles        `{slug, name}` roles.
 * @param {Function} props.onSaved      Called with the saved campaign.
 */
function MembersDialog( {
	open,
	onOpenChange,
	api,
	campaign,
	people,
	roles,
	onSaved,
} ) {
	const [ users, setUsers ] = useState( [] );
	const [ chosenRoles, setChosenRoles ] = useState( [] );

	useEffect( () => {
		if ( open ) {
			setUsers( ( campaign.members?.users || [] ).map( String ) );
			setChosenRoles( campaign.members?.roles || [] );
		}
		// Reset only when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const peopleOptions = useMemo(
		() =>
			people.map( ( person ) => ( {
				value: String( person.id ),
				label: person.name,
				kind: 'person',
				avatarId: person.id,
			} ) ),
		[ people ]
	);

	const save = async () => {
		try {
			const saved = await api( `/campaigns/${ campaign.id }`, {
				method: 'PATCH',
				data: membersRequest( users, chosenRoles ),
			} );
			onSaved( saved );
		} catch ( error ) {
			throw new Error(
				errorMessage(
					error,
					__(
						'Couldn’t save the members. Try again.',
						'editorialorbit'
					)
				)
			);
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Members', 'editorialorbit' ) }
			description={ __(
				'Members can see this campaign. The owner and campaign managers always can. Leave both empty to let everyone who can open Plan see it.',
				'editorialorbit'
			) }
			size="md"
			primaryAction={ {
				label: __( 'Save members', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-campaign-form">
				<FormField label={ __( 'People', 'editorialorbit' ) } optional>
					<Combobox
						multiple
						variant="people"
						value={ users }
						onChange={ ( value ) =>
							setUsers( Array.isArray( value ) ? value : [] )
						}
						options={ peopleOptions }
						placeholder={ __( 'Add people', 'editorialorbit' ) }
					/>
				</FormField>
				<FormField label={ __( 'Roles', 'editorialorbit' ) } optional>
					<Combobox
						multiple
						variant="multiple"
						value={ chosenRoles }
						onChange={ ( value ) =>
							setChosenRoles(
								Array.isArray( value ) ? value : []
							)
						}
						options={ roles.map( ( role ) => ( {
							value: role.slug,
							label: role.name,
						} ) ) }
						placeholder={ __( 'Add roles', 'editorialorbit' ) }
					/>
				</FormField>
			</div>
		</Dialog>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.campaign  Campaign (with `members`, `inherited_from`).
 * @param {Function} props.api       REST client.
 * @param {Array}    props.people    `{id, name}` people.
 * @param {Function} props.onChanged Called after a save, to reload.
 */
export function CampaignMembers( { campaign, api, people, onChanged } ) {
	const toast = useToast();
	const [ editing, setEditing ] = useState( false );
	const roles = useMemo( () => siteRoles(), [] );
	const members = campaign.members || null;
	const source = campaign.inherited_from;
	const isSub = !! campaign.parent_id;
	const on = inherits( campaign );
	const shown = ( members?.users || [] ).map( ( id ) => ( {
		id,
		name:
			people.find( ( person ) => person.id === id )?.name ||
			sprintf(
				/* translators: %d: user ID. */
				__( 'User %d', 'editorialorbit' ),
				id
			),
	} ) );

	const switchInherit = async ( next ) => {
		try {
			const saved = await api( `/campaigns/${ campaign.id }`, {
				method: 'PATCH',
				data: { inherit_from_parent: next },
			} );
			toast.show( {
				variant: 'success',
				message:
					next && saved?.inherited_from
						? sprintf(
								/* translators: %s: campaign title. */
								__(
									'Members and labels now come from %s',
									'editorialorbit'
								),
								saved.inherited_from.title
						  )
						: __(
								'This campaign now has its own members and labels',
								'editorialorbit'
						  ),
			} );
			onChanged();
		} catch ( error ) {
			throw new Error(
				errorMessage(
					error,
					__( 'Couldn’t change that. Try again.', 'editorialorbit' )
				)
			);
		}
	};

	return (
		<Card
			as="section"
			className="eo-campaign-members"
			aria-label={ __( 'Members', 'editorialorbit' ) }
		>
			<div className="eo-campaign-members__head">
				<h2 className="eo-campaign-members__title">
					<IconTile icon={ IconUsers } tint="lilac" size="sm" />
					{ __( 'Members', 'editorialorbit' ) }
				</h2>
				{ ! on && (
					<Button
						variant="tertiary"
						size="sm"
						onClick={ () => setEditing( true ) }
					>
						{ __( 'Edit', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			<div className="eo-campaign-members__who">
				{ shown.length > 0 && (
					<AvatarGroup max={ 5 } size="md">
						{ shown.map( ( person ) => (
							<Avatar
								key={ person.id }
								id={ person.id }
								name={ person.name }
								size="md"
								tooltip
							/>
						) ) }
					</AvatarGroup>
				) }
				<span className="eo-campaign-members__summary">
					{ membersSummary( members, roles ) }
				</span>
			</div>
			{ isSub && (
				<Toggle
					size="sm"
					checked={ !! campaign.inherit_from_parent }
					label={ __( 'Inherit from parent', 'editorialorbit' ) }
					description={
						on && source
							? sprintf(
									/* translators: %s: campaign title. */
									__(
										'Members and labels come from %s and change when it does.',
										'editorialorbit'
									),
									source.title
							  )
							: __(
									'This campaign has its own members and labels.',
									'editorialorbit'
							  )
					}
					onChange={ switchInherit }
					confirm={ ( next ) =>
						next
							? {
									title: __(
										'Use the parent’s members and labels?',
										'editorialorbit'
									),
									description: __(
										'This campaign’s own members and labels are replaced by its parent’s, and later changes to the parent apply here too.',
										'editorialorbit'
									),
									confirmLabel: __(
										'Inherit from parent',
										'editorialorbit'
									),
							  }
							: null
					}
				/>
			) }
			<MembersDialog
				open={ editing }
				onOpenChange={ setEditing }
				api={ api }
				campaign={ campaign }
				people={ people }
				roles={ roles }
				onSaved={ () => {
					setEditing( false );
					toast.show( {
						variant: 'success',
						message: __( 'Members saved', 'editorialorbit' ),
					} );
					onChanged();
				} }
			/>
		</Card>
	);
}

export default CampaignMembers;
