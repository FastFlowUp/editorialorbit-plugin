/**
 * Backups through EditorialOrbit Cloud (SCR-CLD-06, M8-T21, EO-CLD-030): the last backup, the
 * list, Back up now, the backup key, and Restore with a dry run first and the backup's date typed
 * to confirm. A restore asked for from the account shows here as a request to review.
 *
 * Routes: `GET /cloud/backups`, `POST /cloud/backups`, `POST /cloud/backups/{id}/dry-run`,
 * `POST /cloud/backups/{id}/restore`, `POST /cloud/backups/requests/{id}/decline`,
 * `POST /cloud/backups/key` (rest-api.md §13c).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Dialog,
	EmptyState,
	Fold,
	FormField,
	Input,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { formatDate } from './model';
import {
	confirmDate,
	confirms,
	dryRunRows,
	dryRunSummary,
	formatSize,
	triggerLabel,
} from './data-services';
import './data-services.scss';

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export default function BackupsCard( { api } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ all, setAll ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const [ restoring, setRestoring ] = useState( null );
	const [ dryRun, setDryRun ] = useState( null );
	const [ dryError, setDryError ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const [ pasted, setPasted ] = useState( '' );
	const [ key, setKey ] = useState( null );

	const load = useCallback( async () => {
		try {
			setData(
				await api(
					`/cloud/backups${ all ? '?scope=organization' : '' }`
				)
			);
			setError( '' );
		} catch ( failed ) {
			setError( errorMessage( failed ) );
		}
	}, [ api, all ] );
	useEffect( () => {
		load();
	}, [ load ] );

	const backUp = async () => {
		setBusy( 'run' );
		try {
			await api( '/cloud/backups', { method: 'POST' } );
			toast.show( {
				message: __( 'Backed up', 'editorialorbit' ),
				variant: 'success',
			} );
			await load();
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
		setBusy( '' );
	};

	const check = async ( target, keyText = '' ) => {
		setDryRun( null );
		setDryError( '' );
		setTyped( '' );
		try {
			setDryRun(
				await api( `/cloud/backups/${ target.backup.id }/dry-run`, {
					method: 'POST',
					data: keyText ? { backup_key: keyText } : {},
				} )
			);
		} catch ( failed ) {
			setDryError( errorMessage( failed ) );
		}
	};

	const open = ( backup, request = null ) => {
		const target = { backup, request };
		setRestoring( target );
		setPasted( '' );
		check( target );
	};

	const restore = async () => {
		try {
			const out = await api(
				`/cloud/backups/${ restoring.backup.id }/restore`,
				{
					method: 'POST',
					data: {
						confirm: typed,
						...( restoring.request
							? { restore_id: restoring.request.id }
							: {} ),
						...( pasted ? { backup_key: pasted } : {} ),
					},
				}
			);
			toast.show( {
				message: sprintf(
					/* translators: %s: date. */
					__( 'Restored the backup from %s', 'editorialorbit' ),
					out.date
				),
				variant: 'success',
			} );
			setRestoring( null );
			await load();
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
	};

	const decline = async ( request ) => {
		try {
			await api( `/cloud/backups/requests/${ request.id }/decline`, {
				method: 'POST',
				data: { backup_id: request.backup_id },
			} );
			await load();
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
	};

	const showKey = async () => {
		try {
			setKey( await api( '/cloud/backups/key', { method: 'POST' } ) );
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
	};

	const backups = ( data?.backups || [] ).filter(
		( b ) => b.status === 'stored'
	);
	const requests = data?.restore_requests || [];
	const byId = Object.fromEntries( backups.map( ( b ) => [ b.id, b ] ) );
	const rows = dryRunRows( dryRun );
	const date = confirmDate( dryRun );

	return (
		<Card
			as="section"
			title={ __( 'Backups', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-cloud__card eo-cloud__backups"
			id="eo-cloud-backups"
			actions={
				<Button
					variant="secondary"
					size="sm"
					onClick={ backUp }
					loading={ busy === 'run' }
				>
					{ __( 'Back up now', 'editorialorbit' ) }
				</Button>
			}
		>
			<p className="eo-cloud__lead">
				{ sprintf(
					/* translators: %d: days. */
					__(
						'Every night your tasks, briefs, versions, comments, campaigns and workflows are encrypted on this site and kept off-site for %d days. Posts and media aren’t included. EditorialOrbit Cloud can’t read them: only this site’s backup key opens them.',
						'editorialorbit'
					),
					data?.retention_days || 30
				) }
			</p>
			{ error && (
				<Banner kind="error" dismissible={ false }>
					{ error }
				</Banner>
			) }
			{ requests.map( ( request ) => {
				const backup = byId[ request.backup_id ];
				return (
					<Banner
						key={ request.id }
						kind="info"
						dismissible={ false }
						title={ __(
							'A restore was asked for in your account',
							'editorialorbit'
						) }
						actions={
							<>
								<Button
									variant="primary"
									size="sm"
									disabled={ ! backup }
									onClick={ () => open( backup, request ) }
								>
									{ __( 'Review', 'editorialorbit' ) }
								</Button>
								<Button
									variant="tertiary"
									size="sm"
									onClick={ () => decline( request ) }
								>
									{ __( 'Decline', 'editorialorbit' ) }
								</Button>
							</>
						}
					>
						{ sprintf(
							/* translators: %s: date. */
							__(
								'Restore the backup from %s. Nothing changes until you check what it would do and confirm.',
								'editorialorbit'
							),
							formatDate( backup?.created_at ) || '—'
						) }
					</Banner>
				);
			} ) }
			{ data?.last && data.last.ok === false && (
				<Banner kind="warning" dismissible={ false }>
					{ sprintf(
						/* translators: 1: date, 2: reason. */
						__(
							'The backup on %1$s didn’t finish: %2$s',
							'editorialorbit'
						),
						formatDate( data.last.at ),
						data.last.error || ''
					) }
				</Banner>
			) }
			{ ! data && ! error && <SkeletonText lines={ 3 } /> }
			{ data && (
				<Toggle
					variant="trailing"
					label={ __(
						'Show backups of every site in your organisation',
						'editorialorbit'
					) }
					description={ __(
						'To restore a rebuilt site, paste the old site’s backup key when you restore.',
						'editorialorbit'
					) }
					checked={ all }
					onChange={ setAll }
				/>
			) }
			{ data && backups.length === 0 && (
				<EmptyState
					title={ __( 'No backups yet', 'editorialorbit' ) }
					description={ __(
						'The first one runs tonight, or choose Back up now.',
						'editorialorbit'
					) }
				/>
			) }
			{ backups.length > 0 && (
				<table className="eo-cloud__table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Made', 'editorialorbit' ) }
							</th>
							{ all && (
								<th scope="col">
									{ __( 'Site', 'editorialorbit' ) }
								</th>
							) }
							<th scope="col">
								{ __( 'Kind', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Size', 'editorialorbit' ) }
							</th>
							<th scope="col">
								<span className="screen-reader-text">
									{ __( 'Actions', 'editorialorbit' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ backups.map( ( backup ) => (
							<tr key={ backup.id }>
								<td>{ formatDate( backup.created_at ) }</td>
								{ all && <td>{ backup.site?.url }</td> }
								<td>{ triggerLabel( backup.trigger ) }</td>
								<td>{ formatSize( backup.size_bytes ) }</td>
								<td>
									<Button
										variant="tertiary"
										size="sm"
										onClick={ () => open( backup ) }
										aria-label={ sprintf(
											/* translators: %s: date. */
											__(
												'Restore the backup from %s',
												'editorialorbit'
											),
											formatDate( backup.created_at )
										) }
									>
										{ __( 'Restore…', 'editorialorbit' ) }
									</Button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ data && (
				<Fold title={ __( 'Backup key', 'editorialorbit' ) }>
					<p>
						{ __(
							'Keep this key somewhere safe, such as a password manager. If this site is lost, a new site needs it to open these backups. Anyone with the key and access to your account can read them.',
							'editorialorbit'
						) }
					</p>
					{ key ? (
						<Input
							readOnly
							value={ key.key }
							aria-label={ __( 'Backup key', 'editorialorbit' ) }
							onFocus={ ( event ) => event.target.select() }
						/>
					) : (
						<Button variant="secondary" onClick={ showKey }>
							{ __( 'Show backup key', 'editorialorbit' ) }
						</Button>
					) }
				</Fold>
			) }

			<Dialog
				open={ !! restoring }
				onOpenChange={ ( next ) => ! next && setRestoring( null ) }
				title={ sprintf(
					/* translators: %s: date. */
					__( 'Restore the backup from %s?', 'editorialorbit' ),
					formatDate( restoring?.backup?.created_at )
				) }
				description={ __(
					'Your editorial data goes back to how it was then. Today’s data is backed up first, so you can undo this.',
					'editorialorbit'
				) }
				size="md"
				primaryAction={ {
					label: __( 'Restore', 'editorialorbit' ),
					tone: 'danger',
					onAction: restore,
					disabledReason: confirms( dryRun, typed )
						? undefined
						: __( 'Type the date to confirm.', 'editorialorbit' ),
				} }
			>
				{ dryError && (
					<Banner kind="error" dismissible={ false }>
						{ dryError }
					</Banner>
				) }
				{ dryError && (
					<FormField
						label={ __(
							'Backup key of the site that made it',
							'editorialorbit'
						) }
					>
						<Input
							value={ pasted }
							onChange={ ( event ) =>
								setPasted( event.target.value )
							}
							onBlur={ () =>
								pasted && check( restoring, pasted.trim() )
							}
						/>
					</FormField>
				) }
				{ ! dryRun && ! dryError && <SkeletonText lines={ 4 } /> }
				{ dryRun && (
					<>
						<p>{ dryRunSummary( dryRun ) }</p>
						<table className="eo-cloud__table">
							<thead>
								<tr>
									<th scope="col">
										{ __( 'What', 'editorialorbit' ) }
									</th>
									<th scope="col">
										{ __(
											'In the backup',
											'editorialorbit'
										) }
									</th>
									<th scope="col">
										{ __( 'Now', 'editorialorbit' ) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( row ) => (
									<tr key={ row.table }>
										<td>{ row.label }</td>
										<td>{ row.backup }</td>
										<td>{ row.now }</td>
									</tr>
								) ) }
							</tbody>
						</table>
						<FormField
							label={ sprintf(
								/* translators: %s: date (YYYY-MM-DD). */
								__( 'Type %s to confirm', 'editorialorbit' ),
								date
							) }
						>
							<Input
								value={ typed }
								onChange={ ( event ) =>
									setTyped( event.target.value )
								}
								autoComplete="off"
							/>
						</FormField>
					</>
				) }
			</Dialog>
		</Card>
	);
}
