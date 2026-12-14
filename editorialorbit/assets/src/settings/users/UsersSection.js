/**
 * Settings › Users & roles (SCR-SET-17; EO-SET-017, EO-SET-003, EO-SET-016; M1-T112, M1-T18,
 * M1-T61).
 *
 * Two sections: **What people can do**, a role × capability table saved with the shell's
 * Save changes (`GET|PUT /roles`, `POST /roles/reset`), and **Teams** (TeamsCard, which
 * saves from its own dialogs). The `eorb_*` codes only show under the folded Advanced
 * section (R48). People's accounts and WordPress roles are never changed here: the link
 * opens WordPress Users.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	CardHeader,
	Checkbox,
	Fold,
	SkeletonRows,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { useSettings } from '../context';
import { errorMessage } from '../api';
import { TeamsCard } from './TeamsCard';
import {
	ADMIN_ROLE,
	capabilityRows,
	changedGrants,
	countChanges,
	grantsOf,
	ROLES_COLUMN_MIN,
	ROLES_LABEL_MIN,
	setGrant,
	sortRoles,
} from './roles-utils';
import './users.scss';

/**
 * One cell: "{role}: {what people can do}". Administrator cells are ticked and locked.
 *
 * @param {Object}   props
 * @param {Object}   props.role     `{role, name}`.
 * @param {Object}   props.row      `{cap, label}`.
 * @param {boolean}  props.checked  Granted.
 * @param {boolean}  props.disabled Saving.
 * @param {Function} props.onChange `( role, cap, on ) => void`.
 * @param {string}   props.lockId   ID of the locked-cell reason.
 */
function GrantCell( { role, row, checked, disabled, onChange, lockId } ) {
	const locked = role.role === ADMIN_ROLE;
	return (
		<div className="eo-users-roles__cell">
			<Checkbox
				variant="row-select"
				label={ sprintf(
					/* translators: 1: role name, 2: what people can do, e.g. "Approve tasks". */
					__( '%1$s: %2$s', 'editorialorbit' ),
					role.name,
					row.label
				) }
				checked={ locked ? true : checked }
				disabled={ locked || disabled }
				aria-describedby={ locked ? lockId : undefined }
				data-role={ role.role }
				data-cap={ row.cap }
				onChange={ ( on ) =>
					! locked && onChange( role.role, row.cap, on )
				}
			/>
		</div>
	);
}

/**
 * The section.
 */
export default function UsersSection() {
	const { api, setForm } = useSettings();
	const toast = useToast();
	const confirm = useConfirm();
	const [ matrix, setMatrix ] = useState( null );
	const [ grants, setGrants ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saveError, setSaveError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ resetting, setResetting ] = useState( false );
	const teamsRef = useRef( null );
	const lockId = 'eo-users-admin-lock';

	const apply = useCallback( ( response ) => {
		setMatrix( response );
		setGrants( grantsOf( response.roles ) );
	}, [] );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			apply( await api( '/roles' ) );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api, apply ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// `&section=teams` scrolls to Teams (SCR-SET-17 Location).
	useEffect( () => {
		const section = new URLSearchParams( window.location.search ).get(
			'section'
		);
		if ( section === 'teams' && teamsRef.current ) {
			teamsRef.current.scrollIntoView?.( { block: 'start' } );
		}
	}, [] );

	const roles = useMemo( () => sortRoles( matrix?.roles ), [ matrix ] );
	const rows = useMemo(
		() => capabilityRows( matrix?.capabilities ),
		[ matrix ]
	);
	const caps = useMemo( () => rows.map( ( row ) => row.cap ), [ rows ] );
	const saved = useMemo( () => grantsOf( matrix?.roles ), [ matrix ] );
	const changed = useMemo(
		() => changedGrants( grants, saved, caps ),
		[ grants, saved, caps ]
	);
	const dirty = countChanges( changed ) > 0;

	const toggle = useCallback( ( role, cap, on ) => {
		setSaveError( '' );
		setGrants( ( current ) => setGrant( current, role, cap, on ) );
	}, [] );

	const save = async () => {
		if ( ! dirty || saving ) {
			return ! dirty;
		}
		setSaving( true );
		setSaveError( '' );
		try {
			apply(
				await api( '/roles', {
					method: 'PUT',
					data: { grants: changed },
				} )
			);
			toast.show( {
				variant: 'success',
				message: __(
					'Saved. Changes apply to everyone straight away.',
					'editorialorbit'
				),
			} );
			return true;
		} catch ( error ) {
			// Nothing is saved (EO-SET-001); the lock-out guard explains itself.
			setSaveError( errorMessage( error ) );
			return false;
		} finally {
			setSaving( false );
		}
	};

	const discard = () => {
		setSaveError( '' );
		setGrants( saved );
	};

	const reset = async () => {
		const yes = await confirm( {
			title: __( 'Reset permissions to the defaults?', 'editorialorbit' ),
			description: __(
				'Every role goes back to what EditorialOrbit gives it when it’s installed. Approvers can approve, Editors can publish and Administrators can do everything. Unsaved changes in the table are lost.',
				'editorialorbit'
			),
			confirmLabel: __( 'Reset to defaults', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! yes ) {
			return;
		}
		setResetting( true );
		setSaveError( '' );
		try {
			apply(
				await api( '/roles/reset', {
					method: 'POST',
					data: { confirm: true },
				} )
			);
			toast.show( {
				variant: 'success',
				message: __(
					'Permissions are back to the defaults.',
					'editorialorbit'
				),
			} );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		} finally {
			setResetting( false );
		}
	};

	// The shell's save bar and leave prompt call the latest save and discard.
	const latest = useRef( { save, discard } );
	latest.current = { save, discard };
	const ready = Boolean( matrix );
	useEffect( () => {
		setForm( {
			dirty,
			saving,
			ready,
			save: () => latest.current.save(),
			discard: () => latest.current.discard(),
		} );
	}, [ setForm, dirty, saving, ready ] );
	useEffect( () => () => setForm( null ), [ setForm ] );

	const columns = useMemo(
		() => [
			{
				id: 'what',
				header: __( 'Permission', 'editorialorbit' ),
				// Narrow enough that six roles fit a ~560px card (R564); the label wraps.
				minWidth: ROLES_LABEL_MIN,
				wrap: true,
				cell: ( { row } ) => (
					<span className="eo-users-roles__label">
						{ row.original.label }
					</span>
				),
			},
			...roles.map( ( role ) => ( {
				id: `role-${ role.role }`,
				header: () => (
					<span className="eo-users-roles__role">{ role.name }</span>
				),
				minWidth: ROLES_COLUMN_MIN,
				cell: ( { row } ) => (
					<GrantCell
						role={ role }
						row={ row.original }
						checked={ Boolean(
							grants[ role.role ]?.[ row.original.cap ]
						) }
						disabled={ saving || resetting }
						onChange={ toggle }
						lockId={ lockId }
					/>
				),
			} ) ),
		],
		[ roles, grants, saving, resetting, toggle ]
	);

	return (
		<div className="eo-users">
			<Card
				as="section"
				padding="none"
				className="eo-users__card eo-users-roles"
				aria-label={ __( 'What people can do', 'editorialorbit' ) }
			>
				<CardHeader
					title={ __( 'What people can do', 'editorialorbit' ) }
					description={ __(
						'Tick what each role can do. Administrators can always do everything.',
						'editorialorbit'
					) }
					headingLevel={ 2 }
					actions={
						<Button
							variant="tertiary"
							onClick={ reset }
							loading={ resetting }
							disabled={ ! matrix || saving }
						>
							{ __( 'Reset to defaults', 'editorialorbit' ) }
						</Button>
					}
				/>
				<span id={ lockId } hidden>
					{ __(
						'Administrators can always do everything, so no one is locked out.',
						'editorialorbit'
					) }
				</span>
				{ saveError && (
					<div className="eo-users__card-body">
						<Banner
							kind="error"
							dismissible
							onDismiss={ () => setSaveError( '' ) }
						>
							{ saveError }
						</Banner>
					</div>
				) }
				{ loadError && (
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
				) }
				{ ! loadError && ! matrix && (
					<SkeletonRows
						rows={ 6 }
						rowHeight={ 44 }
						label={ __( 'Loading permissions', 'editorialorbit' ) }
					/>
				) }
				{ matrix && (
					<DataTable
						className="eo-users-roles__table"
						caption={ __( 'What people can do', 'editorialorbit' ) }
						columns={ columns }
						data={ rows }
						getRowId={ ( row ) => row.cap }
						virtualize={ false }
					/>
				) }
			</Card>

			<TeamsCard api={ api } ref={ teamsRef } />

			{ matrix && (
				<Fold
					title={ __( 'Advanced', 'editorialorbit' ) }
					summary={ __(
						'Technical names of each permission, for developers',
						'editorialorbit'
					) }
					headingLevel={ 2 }
					className="eo-users__advanced"
				>
					<dl className="eo-users-codes">
						{ rows.map( ( row ) => (
							<div
								className="eo-users-codes__row"
								key={ row.cap }
							>
								<dt>{ row.label }</dt>
								<dd>
									<code>{ row.cap }</code>
								</dd>
							</div>
						) ) }
					</dl>
				</Fold>
			) }
		</div>
	);
}
