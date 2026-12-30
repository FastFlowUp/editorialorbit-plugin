/**
 * Single sign-on › People (SCR-SSO-01; EO-SSO-013; M6-T20, R1004).
 *
 * When someone leaves (Give their open work to, saved with the shell's save bar through
 * `PUT /settings/sso`), then everyone who has signed in with single sign-on, with Turn off
 * access and Turn access back on.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Breadcrumb,
	Button,
	Card,
	EmptyState,
	Input,
	Select,
	SettingsRow,
	StatusPill,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../settings/api';
import { useSettingsForm } from '../../settings/useSettingsForm';
import { ago, parseTarget, targetValue, viewUrl } from '../sso-utils';

/**
 * A list loader.
 *
 * @param {Function} api  REST fetcher.
 * @param {string}   path Path.
 * @return {{rows: Array|null, error: string, reload: Function}} State.
 */
function useRows( api, path ) {
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );
	const reload = useCallback( async () => {
		setError( '' );
		try {
			const result = await api( path );
			setRows( Array.isArray( result ) ? result : [] );
		} catch ( failure ) {
			setRows( [] );
			setError( errorMessage( failure ) );
		}
	}, [ api, path ] );
	useEffect( () => {
		reload();
	}, [ reload ] );
	return { rows, error, reload };
}

/**
 * Retry banner for a failed list.
 *
 * @param {Object}   props
 * @param {string}   props.error  Message.
 * @param {Function} props.reload Retry.
 */
function ListError( { error, reload } ) {
	return error ? (
		<Banner
			kind="error"
			actions={
				<Button variant="secondary" onClick={ reload }>
					{ __( 'Try again', 'editorialorbit' ) }
				</Button>
			}
		>
			{ error }
		</Banner>
	) : undefined;
}

/**
 * When someone leaves: where open work goes (saved with the save bar).
 *
 * @param {Object}  props
 * @param {Object}  props.form     Settings form.
 * @param {Object}  props.context  Context.
 * @param {boolean} props.readOnly Read-only.
 */
function LeaverCard( { form, context, readOnly } ) {
	if ( form.status !== 'ready' ) {
		return null;
	}
	const options = [
		{
			value: '',
			label: __(
				'The step’s team, then the campaign owner',
				'editorialorbit'
			),
		},
		...context.teams.map( ( team ) => ( {
			value: `team:${ team.id }`,
			label: team.name,
			group: __( 'Teams', 'editorialorbit' ),
		} ) ),
		...context.workOwners.map( ( person ) => ( {
			value: `user:${ person.id }`,
			label: person.name,
			description: person.email,
			group: __( 'People', 'editorialorbit' ),
		} ) ),
	];

	return (
		<Card
			as="section"
			title={ __( 'When someone leaves', 'editorialorbit' ) }
			headingLevel={ 2 }
		>
			<SettingsRow
				label={ __( 'Give their open work to', 'editorialorbit' ) }
				help={ __(
					'When someone’s access is turned off, their open tasks and steps go here. Their posts and comments stay under their name.',
					'editorialorbit'
				) }
				error={ form.errors.reassign_to }
			>
				<Select
					value={ targetValue( form.values.reassign_to ) }
					options={ options }
					disabled={ readOnly }
					onChange={ ( value ) =>
						form.setValue( 'reassign_to', parseTarget( value ) )
					}
				/>
			</SettingsRow>
		</Card>
	);
}

/**
 * People.
 *
 * @param {Object}   props
 * @param {Function} props.api         REST fetcher.
 * @param {number}   props.emergencyId Emergency admin.
 * @param {Object}   props.target      Where work goes (for the confirmation).
 * @param {Object}   props.context     Context.
 * @param {Array}    props.rows        Rows.
 * @param {Function} props.reload      Reload.
 * @param {string}   props.error       Error.
 * @param {boolean}  props.readOnly    Read-only.
 */
function PeopleTable( {
	api,
	emergencyId,
	target,
	context,
	rows,
	reload,
	error,
	readOnly,
} ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ busy, setBusy ] = useState( 0 );
	const [ search, setSearch ] = useState( '' );

	const targetName = () => {
		if ( ! target ) {
			return __(
				'the step’s team or the campaign owner',
				'editorialorbit'
			);
		}
		const list =
			target.type === 'team' ? context.teams : context.workOwners;
		return list.find( ( item ) => item.id === target.id )?.name || '';
	};

	const turnOff = async ( person ) => {
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: person's name. */
				__( 'Turn off access for %s?', 'editorialorbit' ),
				person.name
			),
			description: sprintf(
				/* translators: %s: where work goes. */
				__(
					'They’re signed out everywhere and can’t sign in. Their open tasks and steps go to %s. Their posts and comments stay under their name.',
					'editorialorbit'
				),
				targetName()
			),
			confirmLabel: __( 'Turn off access', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( person.user_id );
		try {
			const response = await api(
				`/sso/people/${ person.user_id }/deactivate`,
				{
					method: 'POST',
					data: target ? { reassign_to: target } : {},
				}
			);
			const queued = Number( response?.tasks_queued ) || 0;
			toast.show( {
				variant: 'success',
				message: queued
					? sprintf(
							/* translators: 1: number of tasks, 2: where they go. */
							_n(
								'Access turned off. %1$d open task goes to %2$s.',
								'Access turned off. %1$d open tasks go to %2$s.',
								queued,
								'editorialorbit'
							),
							queued,
							targetName()
					  )
					: __( 'Access turned off.', 'editorialorbit' ),
			} );
			reload();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( 0 );
		}
	};

	const turnOn = async ( person ) => {
		setBusy( person.user_id );
		try {
			await api( `/sso/people/${ person.user_id }/reactivate`, {
				method: 'POST',
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Access is back on.', 'editorialorbit' ),
			} );
			reload();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( 0 );
		}
	};

	const shown = useMemo( () => {
		const query = search.trim().toLowerCase();
		return ( rows || [] ).filter(
			( row ) =>
				! query ||
				`${ row.name } ${ row.email }`.toLowerCase().includes( query )
		);
	}, [ rows, search ] );

	const columns = [
		{
			id: 'person',
			header: __( 'Person', 'editorialorbit' ),
			minWidth: 220,
			cell: ( { row } ) => (
				<span className="eo-sso-people__person">
					<span className="eo-sso-people__name">
						{ row.original.name }
					</span>
					<span className="eo-sso__muted">
						{ row.original.email }
					</span>
				</span>
			),
		},
		{
			id: 'role',
			header: __( 'Role', 'editorialorbit' ),
			minWidth: 110,
			cell: ( { row } ) => row.original.role || '—',
		},
		{
			id: 'teams',
			header: __( 'Teams', 'editorialorbit' ),
			minWidth: 140,
			cell: ( { row } ) =>
				( row.original.teams || [] ).join( ', ' ) || '—',
		},
		{
			id: 'last',
			header: __( 'Last sign-in', 'editorialorbit' ),
			minWidth: 110,
			cell: ( { row } ) => ago( row.original.last_login_at ) || '—',
		},
		{
			id: 'status',
			header: __( 'Status', 'editorialorbit' ),
			minWidth: 100,
			cell: ( { row } ) => (
				<StatusPill
					variant="custom"
					size="sm"
					label={
						row.original.active
							? __( 'Active', 'editorialorbit' )
							: __( 'Turned off', 'editorialorbit' )
					}
					color={ row.original.active ? '#1F7A4D' : '#6B7280' }
				/>
			),
		},
		{
			id: 'actions',
			header: () => (
				<span className="eo-visually-hidden">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			align: 'end',
			minWidth: 150,
			cell: ( { row } ) => {
				const person = row.original;
				if ( person.user_id === emergencyId ) {
					return (
						<span
							className="eo-sso-people__lock"
							aria-label={ __(
								'Emergency admin: can’t be turned off here',
								'editorialorbit'
							) }
							title={ __(
								'Emergency admin: can’t be turned off here',
								'editorialorbit'
							) }
						>
							{ __( 'Emergency admin', 'editorialorbit' ) }
						</span>
					);
				}
				return person.active ? (
					<Button
						variant="tertiary"
						size="sm"
						disabled={ readOnly || busy === person.user_id }
						onClick={ () => turnOff( person ) }
					>
						{ __( 'Turn off access', 'editorialorbit' ) }
					</Button>
				) : (
					<Button
						variant="secondary"
						size="sm"
						disabled={ readOnly || busy === person.user_id }
						onClick={ () => turnOn( person ) }
					>
						{ __( 'Turn access back on', 'editorialorbit' ) }
					</Button>
				);
			},
		},
	];

	return (
		<div className="eo-sso-tab">
			<div className="eo-sso-tab__filters">
				<Input
					variant="search"
					width="wide"
					placeholder={ __( 'Search people', 'editorialorbit' ) }
					aria-label={ __( 'Search people', 'editorialorbit' ) }
					value={ search }
					onChange={ setSearch }
				/>
			</div>
			<DataTable
				caption={ __( 'People', 'editorialorbit' ) }
				columns={ columns }
				data={ shown }
				getRowId={ ( row ) => String( row.user_id ) }
				busy={ rows === null }
				error={ ListError( { error, reload } ) }
				virtualize={ false }
				empty={
					<EmptyState
						size="inline"
						message={ __(
							'No one has signed in with single sign-on yet.',
							'editorialorbit'
						) }
					/>
				}
			/>
		</div>
	);
}

/**
 * The page.
 *
 * @param {Object}   props
 * @param {Function} props.api      REST fetcher.
 * @param {Object}   props.context  Context.
 * @param {Function} props.navigate Navigate.
 * @param {boolean}  props.readOnly Read-only.
 */
export function PeoplePage( { api, context, navigate, readOnly } ) {
	const form = useSettingsForm( 'sso', {
		savedMessage: __( 'Saved.', 'editorialorbit' ),
	} );
	const people = useRows( api, '/sso/people?status=all&per_page=100' );

	return (
		<div className="eo-sso__people">
			<Breadcrumb
				items={ [
					{
						label: __( 'Single sign-on', 'editorialorbit' ),
						href: viewUrl( {} ),
					},
					{ label: __( 'People', 'editorialorbit' ) },
				] }
				onClick={ ( event ) => {
					if ( event.target.closest?.( 'a' ) ) {
						event.preventDefault();
						navigate( {} );
					}
				} }
			/>
			<header className="eo-sso__people-head">
				<h2>{ __( 'People', 'editorialorbit' ) }</h2>
				<p className="eo-sso__muted">
					{ __(
						'Everyone who has signed in with single sign-on. When someone leaves, turn off their access here.',
						'editorialorbit'
					) }
				</p>
			</header>
			<LeaverCard
				form={ form }
				context={ context }
				readOnly={ readOnly }
			/>
			<Card padding="none" className="eo-sso__people-card">
				<PeopleTable
					api={ api }
					emergencyId={
						Number( form.values?.emergency_admin_id ) || 0
					}
					target={ form.saved?.reassign_to || null }
					context={ context }
					rows={ people.rows }
					reload={ people.reload }
					error={ people.error }
					readOnly={ readOnly }
				/>
			</Card>
		</div>
	);
}
