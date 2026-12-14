/**
 * Single sign-on › Automatic account updates (SCR-SSO-02; EO-SSO-011…013, 015, 016; M6-T20).
 *
 * Connect your provider (on/off, base address, provisioning keys, Check the address), When
 * someone leaves (Give their open work to, saved with the shell's save bar through
 * `PUT /settings/sso`), then People, Groups and Recent changes. Google Workspace can't send
 * automatic account updates, so its page shows only People.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Breadcrumb,
	Button,
	Card,
	EmptyState,
	Input,
	Select,
	SettingsRow,
	SkeletonText,
	StatusPill,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../settings/api';
import { useSettingsForm } from '../../settings/useSettingsForm';
import {
	ago,
	findPreset,
	maskedKey,
	normalizeConnection,
	parseTarget,
	providerName,
	REFUSED_STREAK,
	refusedStreak,
	resultChip,
	sourceWords,
	targetValue,
	viewUrl,
} from '../sso-utils';
import { KeyDialog } from './KeyDialog';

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
 * The amber notice when the provider's last 20 changes were all refused (SCR-SSO-02 Error
 * state), with **See recent changes**.
 *
 * @param {Object}   props
 * @param {Function} props.api          REST fetcher.
 * @param {number}   props.connectionId Connection.
 * @param {string}   props.provider     Provider product.
 * @param {Function} props.onShow       Open Recent changes, Refused filter.
 */
function RefusedNotice( { api, connectionId, provider, onShow } ) {
	const recent = useRows(
		api,
		`/sso/scim-log?connection_id=${ connectionId }&per_page=${ REFUSED_STREAK }&page=1`
	);
	if ( ! refusedStreak( recent.rows ) ) {
		return null;
	}
	const who = provider.replace( /^./, ( c ) => c.toUpperCase() );
	return (
		<Banner
			kind="warning"
			title={ sprintf(
				/* translators: 1: provider product, 2: number of changes. */
				__(
					'%1$s’s last %2$d changes were refused.',
					'editorialorbit'
				),
				who,
				REFUSED_STREAK
			) }
			actions={
				<Button variant="secondary" onClick={ onShow }>
					{ __( 'See recent changes', 'editorialorbit' ) }
				</Button>
			}
		>
			{ __(
				'The most common reason: the key was removed.',
				'editorialorbit'
			) }
		</Banner>
	);
}

/**
 * Connect your provider: switch, base address, keys and the address check.
 *
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 * @param {Function} props.onChange   New connection.
 * @param {Object}   props.context    Context.
 * @param {string}   props.provider   Provider product.
 * @param {boolean}  props.readOnly   Read-only.
 */
function ConnectCard( {
	api,
	connection,
	onChange,
	context,
	provider,
	readOnly,
} ) {
	const toast = useToast();
	const confirm = useConfirm();
	const keys = useRows(
		api,
		`/sso/scim-keys?connection_id=${ connection.id }`
	);
	const [ created, setCreated ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ keyError, setKeyError ] = useState( '' );
	const [ check, setCheck ] = useState( null );
	const active = ( keys.rows || [] ).length;

	const toggle = async ( on ) => {
		try {
			const response = await api( `/sso/connections/${ connection.id }`, {
				method: 'PATCH',
				data: { scim_enabled: on },
			} );
			onChange( normalizeConnection( response ) );
			toast.show( {
				variant: 'success',
				message: __( 'Saved.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};

	const create = async () => {
		setBusy( 'create' );
		setKeyError( '' );
		try {
			const response = await api( '/sso/scim-keys', {
				method: 'POST',
				data: { connection_id: connection.id, name: provider },
			} );
			setCreated( response );
			toast.show( {
				variant: 'success',
				message: __( 'Key created. Copy it now.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			setKeyError(
				failure?.code === 'eorb_scim_key_limit'
					? __(
							'There are already two keys. Remove the old one first.',
							'editorialorbit'
					  )
					: __(
							'Couldn’t create the key. Try again.',
							'editorialorbit'
					  )
			);
		} finally {
			setBusy( '' );
		}
	};

	const remove = async ( key ) => {
		const ok = await confirm( {
			title: __( 'Remove this key?', 'editorialorbit' ),
			description: sprintf(
				/* translators: %s: provider product. */
				__(
					'%s can’t use it any more. Requests with it stop at once.',
					'editorialorbit'
				),
				provider
			),
			confirmLabel: __( 'Remove key', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( `remove-${ key.id }` );
		try {
			await api( `/sso/scim-keys/${ key.id }`, { method: 'DELETE' } );
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %s: provider product. */
					__(
						'Key removed. %s can’t use it any more.',
						'editorialorbit'
					),
					provider
				),
			} );
			keys.reload();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
		}
	};

	const runCheck = async () => {
		setBusy( 'check' );
		setCheck( null );
		try {
			setCheck(
				await api( '/sso/scim-check', {
					method: 'POST',
					data: { connection_id: connection.id },
				} )
			);
		} catch ( failure ) {
			setCheck( { ok: false, fix: errorMessage( failure ) } );
		} finally {
			setBusy( '' );
		}
	};

	const copyFix = async () => {
		try {
			await window.navigator.clipboard.writeText( 'CGIPassAuth On' );
			toast.show( {
				variant: 'success',
				message: __( 'Copied.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			// Nothing to do: the fix is on screen.
		}
	};

	return (
		<Card
			as="section"
			title={ sprintf(
				/* translators: %s: provider product. */
				__( 'Connect %s', 'editorialorbit' ),
				provider
			) }
			headingLevel={ 2 }
		>
			<div className="eo-sso__rows">
				<Toggle
					variant="trailing"
					label={ __(
						'Automatic account updates',
						'editorialorbit'
					) }
					description={ __(
						'Off: every request from the provider is refused.',
						'editorialorbit'
					) }
					checked={ connection.scim_enabled }
					disabled={ readOnly }
					onChange={ toggle }
				/>
				<SettingsRow
					label={ __( 'Base address', 'editorialorbit' ) }
					help={ sprintf(
						/* translators: %s: provider product. */
						__(
							'In %s: SCIM connector base URL. Unique identifier field: userName.',
							'editorialorbit'
						),
						provider
					) }
				>
					<Input
						variant="readonly"
						readOnly
						copyable
						width="full"
						className="eo-sso__mono"
						value={ context.scimBaseUrl }
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Provisioning keys', 'editorialorbit' ) }
					help={ __(
						'Make a second key before removing the old one, so updates don’t stop.',
						'editorialorbit'
					) }
					error={ keyError || undefined }
				>
					<div className="eo-sso-keys">
						<ListError
							error={ keys.error }
							reload={ keys.reload }
						/>
						{ keys.rows === null && (
							<SkeletonText
								lines={ 2 }
								label={ __( 'Loading keys', 'editorialorbit' ) }
							/>
						) }
						{ keys.rows && keys.rows.length === 0 && (
							<p className="eo-sso__muted">
								{ sprintf(
									/* translators: %s: provider product. */
									__(
										'Create a provisioning key, then paste it and the base address into %s.',
										'editorialorbit'
									),
									provider
								) }
							</p>
						) }
						{ ( keys.rows || [] ).map( ( key ) => (
							<div className="eo-sso-keys__row" key={ key.id }>
								<span className="eo-sso__mono">
									{ maskedKey( key.last4 ) }
								</span>
								<span className="eo-sso-keys__name">
									{ key.name }
								</span>
								<span className="eo-sso__muted">
									{ key.last_used_at
										? sprintf(
												/* translators: 1: time, 2: IP address. */
												__(
													'Last used %1$s from %2$s',
													'editorialorbit'
												),
												ago( key.last_used_at ),
												key.last_used_ip || '—'
										  )
										: __(
												'Not used yet',
												'editorialorbit'
										  ) }
								</span>
								{ key.stale && (
									<Badge tone="warn">
										{ __(
											'Not used for 90 days',
											'editorialorbit'
										) }
									</Badge>
								) }
								<Button
									variant="tertiary"
									size="sm"
									disabled={
										readOnly ||
										busy === `remove-${ key.id }`
									}
									onClick={ () => remove( key ) }
									aria-label={ sprintf(
										/* translators: %s: last 4 characters. */
										__(
											'Remove the key ending in %s',
											'editorialorbit'
										),
										key.last4
									) }
								>
									{ __( 'Remove', 'editorialorbit' ) }
								</Button>
							</div>
						) ) }
						<div className="eo-sso__inline">
							<Button
								variant="secondary"
								loading={ busy === 'create' }
								disabled={ readOnly || active >= 2 }
								disabledReason={ __(
									'There are already two keys. Remove the old one first.',
									'editorialorbit'
								) }
								onClick={ create }
							>
								{ __(
									'Create provisioning key',
									'editorialorbit'
								) }
							</Button>
							<Button
								variant="tertiary"
								loading={ busy === 'check' }
								disabled={ readOnly }
								onClick={ runCheck }
							>
								{ __( 'Check the address', 'editorialorbit' ) }
							</Button>
						</div>
						{ check && (
							<div aria-live="polite">
								{ check.ok ? (
									<Banner kind="success">
										{ sprintf(
											/* translators: %s: provider product. */
											__(
												'Works. %s can reach this site.',
												'editorialorbit'
											),
											provider
										) }
									</Banner>
								) : (
									<Banner
										kind="warning"
										actions={
											check.header_received === false ? (
												<Button
													variant="secondary"
													size="sm"
													onClick={ copyFix }
												>
													{ __(
														'Copy the fix',
														'editorialorbit'
													) }
												</Button>
											) : undefined
										}
									>
										{ check.header_received === false
											? __(
													'Your server removed the sign-in header. Add CGIPassAuth On to .htaccess.',
													'editorialorbit'
											  )
											: check.fix ||
											  __(
													'The address didn’t answer as expected.',
													'editorialorbit'
											  ) }
									</Banner>
								) }
							</div>
						) }
					</div>
				</SettingsRow>
			</div>
			{ created && (
				<KeyDialog
					created={ created }
					provider={ provider }
					onClose={ () => {
						setCreated( null );
						keys.reload();
					} }
				/>
			) }
		</Card>
	);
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
			id: 'source',
			header: __( 'Added by', 'editorialorbit' ),
			minWidth: 150,
			cell: ( { row } ) => sourceWords( row.original.source ),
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
							'No one has signed in with single sign-on or been added by your provider yet.',
							'editorialorbit'
						) }
					/>
				}
			/>
		</div>
	);
}

/**
 * Groups from the provider.
 *
 * @param {Object}   props
 * @param {Array}    props.rows         Rows.
 * @param {string}   props.error        Error.
 * @param {Function} props.reload       Reload.
 * @param {string}   props.provider     Provider product.
 * @param {number}   props.connectionId Connection.
 */
function GroupsTable( { rows, error, reload, provider, connectionId } ) {
	const columns = [
		{
			id: 'name',
			header: __( 'Group', 'editorialorbit' ),
			minWidth: 220,
			cell: ( { row } ) => row.original.display_name,
		},
		{
			id: 'members',
			header: __( 'Members', 'editorialorbit' ),
			minWidth: 100,
			cell: ( { row } ) => row.original.members,
		},
		{
			id: 'rules',
			header: __( 'Rules', 'editorialorbit' ),
			minWidth: 160,
			cell: ( { row } ) =>
				row.original.used_by_rules ? (
					<a href={ viewUrl( { connection: connectionId } ) }>
						{ sprintf(
							/* translators: %d: number of rules. */
							_n(
								'Used in %d rule',
								'Used in %d rules',
								row.original.used_by_rules,
								'editorialorbit'
							),
							row.original.used_by_rules
						) }
					</a>
				) : (
					<span className="eo-sso__muted">
						{ __( 'Not used in a rule', 'editorialorbit' ) }
					</span>
				),
		},
	];

	return (
		<DataTable
			caption={ sprintf(
				/* translators: %s: provider product. */
				__( 'Groups from %s', 'editorialorbit' ),
				provider
			) }
			columns={ columns }
			data={ rows || [] }
			getRowId={ ( row ) => String( row.scim_id || row.external_id ) }
			busy={ rows === null }
			error={ ListError( { error, reload } ) }
			virtualize={ false }
			empty={
				<EmptyState
					size="inline"
					message={ sprintf(
						/* translators: %s: provider product. */
						__(
							'No groups from %s yet. Push groups to the app to use them in rules.',
							'editorialorbit'
						),
						provider
					) }
				/>
			}
		/>
	);
}

/**
 * Recent changes (30 days), filtered by result and person.
 *
 * @param {Object}   props
 * @param {Function} props.api          REST fetcher.
 * @param {number}   props.connectionId Connection.
 * @param {Array}    props.people       People (for the person filter).
 */
function LogTable( { api, connectionId, people } ) {
	const [ result, setResult ] = useState( '' );
	const [ userId, setUserId ] = useState( '' );
	const query = new URLSearchParams( {
		connection_id: String( connectionId ),
		per_page: '100',
	} );
	if ( result ) {
		query.set( 'result', result );
	}
	if ( userId ) {
		query.set( 'user_id', userId );
	}
	const log = useRows( api, `/sso/scim-log?${ query.toString() }` );

	const columns = [
		{
			id: 'at',
			header: __( 'When', 'editorialorbit' ),
			minWidth: 130,
			cell: ( { row } ) =>
				row.original.at
					? new Date( row.original.at ).toLocaleString()
					: '',
		},
		{
			id: 'summary',
			header: __( 'What happened', 'editorialorbit' ),
			minWidth: 300,
			cell: ( { row } ) => row.original.summary,
		},
		{
			id: 'result',
			header: __( 'Result', 'editorialorbit' ),
			minWidth: 120,
			cell: ( { row } ) => {
				const chip = resultChip( row.original.result );
				return (
					<StatusPill
						variant="custom"
						size="sm"
						label={ chip.label }
						color={ chip.color }
					/>
				);
			},
		},
		{
			id: 'ref',
			header: __( 'Reference', 'editorialorbit' ),
			minWidth: 120,
			cell: ( { row } ) => (
				<span className="eo-sso__mono">{ row.original.ref }</span>
			),
		},
	];

	return (
		<div className="eo-sso-tab">
			<div className="eo-sso-tab__filters">
				<Select
					variant="compact"
					inlineLabel={ __( 'Result', 'editorialorbit' ) }
					value={ result }
					onChange={ setResult }
					options={ [
						{
							value: '',
							label: __( 'All results', 'editorialorbit' ),
						},
						{
							value: 'done',
							label: __( 'Done', 'editorialorbit' ),
						},
						{
							value: 'refused',
							label: __( 'Refused', 'editorialorbit' ),
						},
						{
							value: 'failed',
							label: __( 'Couldn’t apply', 'editorialorbit' ),
						},
					] }
				/>
				<Select
					variant="compact"
					inlineLabel={ __( 'Person', 'editorialorbit' ) }
					value={ userId }
					onChange={ setUserId }
					options={ [
						{
							value: '',
							label: __( 'Everyone', 'editorialorbit' ),
						},
						...( people || [] ).map( ( person ) => ( {
							value: String( person.user_id ),
							label: person.name,
						} ) ),
					] }
				/>
				<span className="eo-sso__muted">
					{ __( 'Last 30 days', 'editorialorbit' ) }
				</span>
			</div>
			<DataTable
				caption={ __( 'Recent changes', 'editorialorbit' ) }
				columns={ columns }
				data={ log.rows || [] }
				getRowId={ ( row, index ) =>
					`${ row.ref || 'row' }-${ index }`
				}
				busy={ log.rows === null }
				error={ ListError( { error: log.error, reload: log.reload } ) }
				virtualize={ false }
				empty={
					<EmptyState
						size="inline"
						kind={ result || userId ? 'filtered' : 'first' }
						onClearFilters={ () => {
							setResult( '' );
							setUserId( '' );
						} }
						message={ __(
							'No changes in the last 30 days.',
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
 * @param {Function} props.api          REST fetcher.
 * @param {Object}   props.context      Context.
 * @param {Function} props.navigate     Navigate.
 * @param {number}   props.connectionId Connection.
 * @param {string}   props.section      `people`, `groups` or `log`.
 * @param {boolean}  props.readOnly     Read-only.
 */
export function ProvisioningPage( {
	api,
	context,
	navigate,
	connectionId,
	section,
	readOnly,
} ) {
	const [ connection, setConnection ] = useState( null );
	const [ error, setError ] = useState( '' );
	const form = useSettingsForm( 'sso', {
		savedMessage: __( 'Saved.', 'editorialorbit' ),
	} );
	const people = useRows(
		api,
		`/sso/people?connection_id=${ connectionId }&status=all&per_page=100`
	);
	const groups = useRows(
		api,
		`/sso/scim-groups?connection_id=${ connectionId }`
	);

	useEffect( () => {
		api( `/sso/connections/${ connectionId }` )
			.then( ( raw ) => setConnection( normalizeConnection( raw ) ) )
			.catch( ( failure ) => setError( errorMessage( failure ) ) );
	}, [ api, connectionId ] );

	if ( error ) {
		return <Banner kind="error">{ error }</Banner>;
	}
	if ( ! connection ) {
		return (
			<Card>
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const preset = findPreset( context.presets, connection.preset );
	const provider = providerName( preset );
	const google = connection.preset === 'google';
	const current = google ? 'people' : section;

	return (
		<div className="eo-sso__provisioning">
			<Breadcrumb
				items={ [
					{
						label: __( 'Single sign-on', 'editorialorbit' ),
						href: viewUrl( {} ),
					},
					{
						label: __(
							'Automatic account updates',
							'editorialorbit'
						),
					},
				] }
				onClick={ ( event ) => {
					if ( event.target.closest?.( 'a' ) ) {
						event.preventDefault();
						navigate( {} );
					}
				} }
			/>
			<header className="eo-sso__provisioning-head">
				<h2>
					{ sprintf(
						/* translators: %s: connection name. */
						__(
							'Automatic account updates · %s',
							'editorialorbit'
						),
						connection.name
					) }
				</h2>
				<p className="eo-sso__muted">
					{ google
						? __(
								'Google Workspace can’t send automatic account updates to custom apps.',
								'editorialorbit'
						  )
						: sprintf(
								/* translators: %s: provider product. */
								__(
									'%s adds, changes and turns off accounts here by itself. Your provider may call this SCIM.',
									'editorialorbit'
								),
								provider.replace( /^./, ( c ) =>
									c.toUpperCase()
								)
						  ) }
				</p>
			</header>
			{ ! google && (
				<RefusedNotice
					api={ api }
					connectionId={ connectionId }
					provider={ provider }
					onShow={ () =>
						navigate( {
							view: 'provisioning',
							connection: connectionId,
							section: 'log',
						} )
					}
				/>
			) }
			{ ! google && (
				<ConnectCard
					api={ api }
					connection={ connection }
					onChange={ setConnection }
					context={ context }
					provider={ provider }
					readOnly={ readOnly }
				/>
			) }
			<LeaverCard
				form={ form }
				context={ context }
				readOnly={ readOnly }
			/>

			<Card padding="none" className="eo-sso__tabs-card">
				<Tabs
					selectedId={ current }
					onSelect={ ( id ) =>
						navigate( {
							view: 'provisioning',
							connection: connectionId,
							section: id,
						} )
					}
					variant="panel"
				>
					<TabList
						aria-label={ __(
							'Automatic account updates',
							'editorialorbit'
						) }
					>
						<Tab id="people">
							{ __( 'People', 'editorialorbit' ) }
							{ people.rows ? (
								<Badge tone="neutral">
									{ people.rows.length }
								</Badge>
							) : null }
						</Tab>
						{ ! google && (
							<Tab id="groups">
								{ __( 'Groups', 'editorialorbit' ) }
								{ groups.rows ? (
									<Badge tone="neutral">
										{ groups.rows.length }
									</Badge>
								) : null }
							</Tab>
						) }
						{ ! google && (
							<Tab id="log">
								{ __( 'Recent changes', 'editorialorbit' ) }
							</Tab>
						) }
					</TabList>
					<TabPanel tabId="people">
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
					</TabPanel>
					{ ! google && (
						<TabPanel tabId="groups">
							<GroupsTable
								rows={ groups.rows }
								error={ groups.error }
								reload={ groups.reload }
								provider={ provider }
								connectionId={ connectionId }
							/>
						</TabPanel>
					) }
					{ ! google && (
						<TabPanel tabId="log">
							<LogTable
								api={ api }
								connectionId={ connectionId }
								people={ people.rows }
							/>
						</TabPanel>
					) }
				</Tabs>
			</Card>
		</div>
	);
}
