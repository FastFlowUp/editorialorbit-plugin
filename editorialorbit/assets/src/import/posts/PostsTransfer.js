/**
 * Settings › Import & export › Posts (SCR-SET-20, EO-PLAN-042): export posts to a
 * spreadsheet (CSV, with a column picker) or WordPress XML, and import posts from a CSV:
 * upload, match columns, check the file (nothing is saved), then import in the background
 * with progress and a report to download.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	Combobox,
	FileDrop,
	FormField,
	ProgressBar,
	RadioGroup,
	SegmentedControl,
	Select,
	Stat,
	Stepper,
	useToast,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage } from '../../common/api';
import {
	columnGroups,
	countsSentence,
	emptyExport,
	exportBody,
	exportFilters,
	exportLabel,
	importStep,
	isDate,
	isWorking,
	mappingProblem,
	targetOptions,
} from './utils';

const POLL_MS = 1500;
const COUNT_DELAY = 400;

/**
 * Export posts.
 *
 * @param {Object}   props
 * @param {Function} props.api     Client.
 * @param {Object}   props.options `GET /posts/transfer`.
 */
function ExportCard( { api, options } ) {
	const toast = useToast();
	const [ form, setForm ] = useState( () =>
		emptyExport( options.defaults || [] )
	);
	const [ count, setCount ] = useState( options.count ?? null );
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( '' );
	const filters = exportFilters( form );
	const filtersKey = JSON.stringify( filters );
	const update = ( patch ) =>
		setForm( ( current ) => ( { ...current, ...patch } ) );

	useEffect( () => {
		let live = true;
		const timer = setTimeout( () => {
			api( '/posts/transfer', { query: filters } )
				.then( ( data ) => live && setCount( data.count ) )
				.catch( () => live && setCount( null ) );
		}, COUNT_DELAY );
		return () => {
			live = false;
			clearTimeout( timer );
		};
		// `filtersKey` stands for `filters`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ filtersKey, api ] );

	useEffect( () => {
		if ( ! job?.id || job.status !== 'queued' ) {
			return undefined;
		}
		const timer = setTimeout( async () => {
			try {
				const next = await api( `/exports/${ job.id }` );
				setJob( { ...job, ...next } );
			} catch ( failure ) {
				setJob( null );
				setError(
					errorMessage(
						failure,
						__( 'Couldn’t follow the export.', 'editorialorbit' )
					)
				);
			}
		}, POLL_MS );
		return () => clearTimeout( timer );
	}, [ job, api ] );

	const start = async () => {
		setError( '' );
		try {
			const result = await api( '/posts/export', {
				method: 'POST',
				data: exportBody( form ),
			} );
			setJob( {
				id: result.export_id,
				status: 'queued',
				total: result.count,
				row_count: 0,
			} );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t start the export.', 'editorialorbit' )
				)
			);
		}
	};

	useEffect( () => {
		if ( job?.status === 'done' ) {
			toast.show( {
				message: __( 'Your export is ready', 'editorialorbit' ),
			} );
		}
		// Only when the export finishes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ job?.status ] );

	const groups = columnGroups( options.columns || [] );
	const datesOk = isDate( form.from ) && isDate( form.to );
	const working = job?.status === 'queued';

	return (
		<Card
			className="eo-transfer__card"
			title={ __( 'Export posts', 'editorialorbit' ) }
		>
			<p className="eo-transfer__intro">
				{ __(
					'Download your posts with their categories, tags, custom fields and campaigns. A spreadsheet opens in Excel or Google Sheets and comes back in here; WordPress XML opens in Tools › Import on any WordPress site.',
					'editorialorbit'
				) }
			</p>
			<SegmentedControl
				label={ __( 'File type', 'editorialorbit' ) }
				value={ form.format }
				onChange={ ( format ) => update( { format } ) }
				options={ [
					{
						value: 'csv',
						label: __( 'Spreadsheet (CSV)', 'editorialorbit' ),
					},
					{
						value: 'wxr',
						label: __( 'WordPress XML', 'editorialorbit' ),
					},
				] }
			/>
			<div className="eo-transfer__filters">
				<FormField label={ __( 'Post types', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ form.postTypes }
						options={ ( options.post_types || [] ).map(
							( type ) => ( {
								value: type.slug,
								label: type.name,
							} )
						) }
						onChange={ ( value ) =>
							update( {
								postTypes: Array.isArray( value ) ? value : [],
							} )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Statuses', 'editorialorbit' ) }
					help={ __( 'Leave empty for all.', 'editorialorbit' ) }
				>
					<Combobox
						multiple
						value={ form.statuses }
						placeholder={ __( 'All statuses', 'editorialorbit' ) }
						options={ ( options.statuses || [] ).map(
							( status ) => ( {
								value: status.slug,
								label: status.name,
							} )
						) }
						onChange={ ( value ) =>
							update( {
								statuses: Array.isArray( value ) ? value : [],
							} )
						}
					/>
				</FormField>
				<FormField label={ __( 'Published from', 'editorialorbit' ) }>
					<DatePicker
						mode="date"
						value={ form.from || null }
						clearable
						onChange={ ( next ) =>
							update( {
								from: typeof next === 'string' ? next : '',
							} )
						}
					/>
				</FormField>
				<FormField label={ __( 'Published to', 'editorialorbit' ) }>
					<DatePicker
						mode="date"
						value={ form.to || null }
						clearable
						onChange={ ( next ) =>
							update( {
								to: typeof next === 'string' ? next : '',
							} )
						}
					/>
				</FormField>
				{ ( options.categories || [] ).length > 0 && (
					<FormField label={ __( 'Category', 'editorialorbit' ) }>
						<Select
							value={ String( form.category ) }
							options={ [
								{
									value: '',
									label: __(
										'Any category',
										'editorialorbit'
									),
								},
								...options.categories.map( ( term ) => ( {
									value: String( term.id ),
									label: term.name,
								} ) ),
							] }
							onChange={ ( category ) => update( { category } ) }
						/>
					</FormField>
				) }
				{ ( options.campaigns || [] ).length > 0 && (
					<FormField label={ __( 'Campaign', 'editorialorbit' ) }>
						<Select
							value={ String( form.campaign ) }
							options={ [
								{
									value: '',
									label: __(
										'Any campaign',
										'editorialorbit'
									),
								},
								...options.campaigns.map( ( campaign ) => ( {
									value: String( campaign.id ),
									label: campaign.title,
									description: campaign.ref,
								} ) ),
							] }
							onChange={ ( campaign ) => update( { campaign } ) }
						/>
					</FormField>
				) }
			</div>
			{ form.format === 'csv' && (
				<div className="eo-transfer__columns">
					<div className="eo-transfer__columns-head">
						<h3>{ __( 'Columns', 'editorialorbit' ) }</h3>
						<Button
							variant="tertiary"
							size="sm"
							onClick={ () =>
								update( { columns: options.defaults || [] } )
							}
						>
							{ __( 'Reset to default', 'editorialorbit' ) }
						</Button>
					</div>
					{ groups.map( ( group ) => (
						<CheckboxGroup
							key={ group.group }
							label={ group.title }
							className="eo-transfer__column-group"
							value={ form.columns.filter( ( key ) =>
								group.columns.some(
									( column ) => column.key === key
								)
							) }
							onChange={ ( picked ) =>
								update( {
									columns: [
										...form.columns.filter(
											( key ) =>
												! group.columns.some(
													( column ) =>
														column.key === key
												)
										),
										...picked,
									],
								} )
							}
						>
							{ group.columns.map( ( column ) => (
								<Checkbox
									key={ column.key }
									value={ column.key }
									label={ column.label }
								/>
							) ) }
						</CheckboxGroup>
					) ) }
				</div>
			) }
			{ error && <Banner kind="error">{ error }</Banner> }
			{ working && (
				<ProgressBar
					label={ __( 'Posts exported', 'editorialorbit' ) }
					value={ job.row_count || 0 }
					max={ job.total || 1 }
					showLabel
				/>
			) }
			{ job?.status === 'done' && job.download_url && (
				<Banner
					kind="success"
					title={ __( 'Your export is ready', 'editorialorbit' ) }
					actions={
						<Button href={ job.download_url } variant="secondary">
							{ __( 'Download', 'editorialorbit' ) }
						</Button>
					}
				>
					{ sprintf(
						/* translators: %d: posts in the file. */
						_n(
							'%d post. The link works for 24 hours.',
							'%d posts. The link works for 24 hours.',
							job.row_count || 0,
							'editorialorbit'
						),
						job.row_count || 0
					) }
				</Banner>
			) }
			{ job?.status === 'failed' && (
				<Banner kind="error">
					{ job.error ||
						__(
							'The export stopped. Try again.',
							'editorialorbit'
						) }
				</Banner>
			) }
			<div className="eo-transfer__actions">
				<span className="eo-transfer__count" role="status">
					{ count === null
						? ''
						: sprintf(
								/* translators: %s: number of posts. */
								_n(
									'%s post matches.',
									'%s posts match.',
									count,
									'editorialorbit'
								),
								Number( count ).toLocaleString()
						  ) }
				</span>
				<Button
					variant="primary"
					disabled={
						working ||
						! datesOk ||
						! count ||
						( form.format === 'csv' && ! form.columns.length )
					}
					onClick={ start }
				>
					{ exportLabel( count || 0 ) }
				</Button>
			</div>
		</Card>
	);
}

/**
 * Import posts from a CSV.
 *
 * @param {Object}   props
 * @param {Function} props.api     Client.
 * @param {Object}   props.options `GET /posts/transfer`.
 */
function ImportCard( { api, options } ) {
	const toast = useToast();
	const [ run, setRun ] = useState( null );
	const [ mapping, setMapping ] = useState( [] );
	const [ settings, setSettings ] = useState( {
		match_by: 'none',
		existing: 'update',
		post_type: 'post',
		status_mode: 'draft',
		create_terms: false,
	} );
	const [ error, setError ] = useState( '' );
	const [ uploading, setUploading ] = useState( false );
	const [ checking, setChecking ] = useState( false );
	const step = importStep( run );

	const refresh = useCallback(
		async ( id ) => {
			const next = await api( `/posts/import/${ id }` );
			setRun( next );
			return next;
		},
		[ api ]
	);

	useEffect( () => {
		if ( ! isWorking( run ) ) {
			return undefined;
		}
		const timer = setTimeout( () => {
			refresh( run.id ).catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'Couldn’t follow the import.', 'editorialorbit' )
					)
				)
			);
		}, POLL_MS );
		return () => clearTimeout( timer );
	}, [ run, refresh ] );

	useEffect( () => {
		if ( run?.status === 'done' ) {
			toast.show( {
				message: __( 'Import finished', 'editorialorbit' ),
			} );
		}
		// Only when the import finishes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ run?.status ] );

	const upload = async ( files ) => {
		const file = files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		setError( '' );
		setUploading( true );
		try {
			const csv = await file.text();
			const created = await api( '/posts/import', {
				method: 'POST',
				data: { csv, filename: file.name },
			} );
			setRun( created );
			setMapping( created.mapping || [] );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t read this file.', 'editorialorbit' )
				)
			);
		} finally {
			setUploading( false );
		}
	};

	const check = async () => {
		setError( '' );
		setChecking( true );
		try {
			const next = await api( `/posts/import/${ run.id }/preview`, {
				method: 'POST',
				data: { mapping, options: settings },
			} );
			setRun( next );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t check the file.', 'editorialorbit' )
				)
			);
		} finally {
			setChecking( false );
		}
	};

	const start = async () => {
		setError( '' );
		try {
			setRun(
				await api( `/posts/import/${ run.id }/start`, {
					method: 'POST',
				} )
			);
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t start the import.', 'editorialorbit' )
				)
			);
		}
	};

	const stop = async () => {
		try {
			await api( `/posts/import/${ run.id }`, { method: 'DELETE' } );
			await refresh( run.id );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	};

	const reset = () => {
		setRun( null );
		setMapping( [] );
		setError( '' );
	};

	const problem = run ? mappingProblem( mapping, settings.match_by ) : '';
	const targets = targetOptions( options.targets || [] );
	const counts = run?.counts || {};
	const dry = run?.phase === 'dry';
	const steps = [
		{ id: 'upload', label: __( 'Upload', 'editorialorbit' ) },
		{ id: 'map', label: __( 'Match columns', 'editorialorbit' ) },
		{ id: 'checked', label: __( 'Check', 'editorialorbit' ) },
		{ id: 'import', label: __( 'Import', 'editorialorbit' ) },
	];

	return (
		<Card
			className="eo-transfer__card"
			title={ __( 'Import posts from a spreadsheet', 'editorialorbit' ) }
		>
			<p className="eo-transfer__intro">
				{ __(
					'Create or update posts from a CSV file, such as one exported above. You see what would change before anything is saved.',
					'editorialorbit'
				) }
			</p>
			<Stepper
				steps={ steps }
				current={ step }
				label={ __( 'Import steps', 'editorialorbit' ) }
			/>
			{ error && <Banner kind="error">{ error }</Banner> }

			{ step === 'upload' && (
				<FileDrop
					multiple={ false }
					accept={ [ '.csv', 'text/csv' ] }
					maxSize={ options.max_bytes }
					disabled={ uploading }
					rules={ sprintf(
						/* translators: %s: most rows. */
						__(
							'CSV with a header row, up to %s rows.',
							'editorialorbit'
						),
						Number( options.max_rows || 10000 ).toLocaleString()
					) }
					onFiles={ upload }
				/>
			) }

			{ step === 'map' && run && (
				<>
					<p className="eo-transfer__file">
						{ sprintf(
							/* translators: 1: file name, 2: number of rows. */
							_n(
								'%1$s · %2$d row',
								'%1$s · %2$d rows',
								run.rows,
								'editorialorbit'
							),
							run.filename,
							run.rows
						) }
					</p>
					<div className="eo-transfer__map-wrap">
						<table className="eo-transfer__map">
							<thead>
								<tr>
									<th scope="col">
										{ __(
											'Column in your file',
											'editorialorbit'
										) }
									</th>
									<th scope="col">
										{ __( 'Example', 'editorialorbit' ) }
									</th>
									<th scope="col">
										{ __( 'Goes to', 'editorialorbit' ) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ ( run.columns || [] ).map(
									( column, index ) => (
										<tr
											// Columns are positional; their names can repeat.
											// eslint-disable-next-line react/no-array-index-key
											key={ index }
										>
											<th scope="row">
												{ column ||
													sprintf(
														/* translators: %d: column number. */
														__(
															'Column %d',
															'editorialorbit'
														),
														index + 1
													) }
											</th>
											<td className="eo-transfer__example">
												{ String(
													run.sample?.[ 0 ]?.[
														index
													] ?? ''
												).slice( 0, 80 ) }
											</td>
											<td>
												<Select
													value={
														mapping[ index ] || ''
													}
													options={ targets }
													aria-label={ sprintf(
														/* translators: %s: column name. */
														__(
															'Where %s goes',
															'editorialorbit'
														),
														column
													) }
													onChange={ ( value ) =>
														setMapping(
															(
																run.columns ||
																[]
															).map(
																( item, at ) =>
																	at === index
																		? value
																		: mapping[
																				at
																		  ] ||
																		  ''
															)
														)
													}
												/>
											</td>
										</tr>
									)
								) }
							</tbody>
						</table>
					</div>
					<div className="eo-transfer__options">
						<FormField
							label={ __(
								'Find existing posts by',
								'editorialorbit'
							) }
						>
							<Select
								value={ settings.match_by }
								options={ [
									{
										value: 'none',
										label: __(
											'Don’t look; create every row',
											'editorialorbit'
										),
									},
									{
										value: 'id',
										label: __( 'ID', 'editorialorbit' ),
									},
									{
										value: 'slug',
										label: __( 'Slug', 'editorialorbit' ),
									},
									{
										value: 'external_key',
										label: __(
											'External key',
											'editorialorbit'
										),
									},
								] }
								onChange={ ( matchBy ) =>
									setSettings( {
										...settings,
										match_by: matchBy,
									} )
								}
							/>
						</FormField>
						{ settings.match_by !== 'none' && (
							<FormField
								label={ __(
									'When a post exists',
									'editorialorbit'
								) }
							>
								<SegmentedControl
									value={ settings.existing }
									onChange={ ( existing ) =>
										setSettings( { ...settings, existing } )
									}
									options={ [
										{
											value: 'update',
											label: __(
												'Update it',
												'editorialorbit'
											),
										},
										{
											value: 'skip',
											label: __(
												'Leave it',
												'editorialorbit'
											),
										},
									] }
								/>
							</FormField>
						) }
						<FormField
							label={ __( 'New posts are', 'editorialorbit' ) }
							help={ __(
								'Used when the file has no post type column.',
								'editorialorbit'
							) }
						>
							<Select
								value={ settings.post_type }
								options={ ( options.post_types || [] ).map(
									( type ) => ( {
										value: type.slug,
										label: type.name,
									} )
								) }
								onChange={ ( postType ) =>
									setSettings( {
										...settings,
										post_type: postType,
									} )
								}
							/>
						</FormField>
						<RadioGroup
							label={ __( 'Status', 'editorialorbit' ) }
							value={ settings.status_mode }
							onChange={ ( statusMode ) =>
								setSettings( {
									...settings,
									status_mode: statusMode,
								} )
							}
							options={ [
								{
									value: 'draft',
									label: __(
										'New posts are drafts; existing posts keep theirs',
										'editorialorbit'
									),
								},
								{
									value: 'keep',
									label: __(
										'Use the file’s status where the approval rules allow',
										'editorialorbit'
									),
									description: __(
										'Posts that need approval are never published by an import.',
										'editorialorbit'
									),
								},
							] }
						/>
						<Checkbox
							label={ __(
								'Create categories, tags and labels that don’t exist yet',
								'editorialorbit'
							) }
							checked={ settings.create_terms }
							onChange={ ( createTerms ) =>
								setSettings( {
									...settings,
									create_terms: createTerms,
								} )
							}
						/>
					</div>
					{ run.status === 'checking' && (
						<ProgressBar
							label={ __( 'Rows checked', 'editorialorbit' ) }
							value={ counts.done || 0 }
							max={ run.rows || 1 }
							showLabel
						/>
					) }
					<div className="eo-transfer__actions">
						<Button variant="tertiary" onClick={ reset }>
							{ __( 'Choose another file', 'editorialorbit' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ check }
							loading={ checking || run.status === 'checking' }
							disabled={ !! problem }
							disabledReason={ problem || undefined }
						>
							{ __( 'Check the file', 'editorialorbit' ) }
						</Button>
					</div>
				</>
			) }

			{ ( step === 'checked' || step === 'import' ) && run && (
				<>
					<div className="eo-transfer__stats">
						<Stat
							label={
								dry
									? __( 'To create', 'editorialorbit' )
									: __( 'Created', 'editorialorbit' )
							}
							value={ counts.created || 0 }
						/>
						<Stat
							label={
								dry
									? __( 'To update', 'editorialorbit' )
									: __( 'Updated', 'editorialorbit' )
							}
							value={ counts.updated || 0 }
						/>
						<Stat
							label={ __( 'Skipped', 'editorialorbit' ) }
							value={ counts.skipped || 0 }
						/>
						<Stat
							label={ __( 'Can’t import', 'editorialorbit' ) }
							value={ counts.failed || 0 }
						/>
					</div>
					{ isWorking( run ) && (
						<ProgressBar
							label={ __( 'Rows imported', 'editorialorbit' ) }
							value={ counts.done || 0 }
							max={ run.rows || 1 }
							showLabel
						/>
					) }
					{ run.status === 'done' && (
						<Banner
							kind={ counts.failed ? 'warning' : 'success' }
							title={ __( 'Import finished', 'editorialorbit' ) }
						>
							{ countsSentence( counts ) }
						</Banner>
					) }
					{ run.status === 'checked' && (
						<Banner kind={ counts.failed ? 'warning' : 'info' }>
							{ countsSentence( counts, true ) }{ ' ' }
							{ __(
								'Nothing has been saved yet.',
								'editorialorbit'
							) }
						</Banner>
					) }
					{ ( run.status === 'failed' ||
						run.status === 'cancelled' ) && (
						<Banner kind="error">
							{ run.error ||
								__(
									'The import was stopped.',
									'editorialorbit'
								) }
						</Banner>
					) }
					{ ( run.issues || [] ).length > 0 && (
						<details className="eo-transfer__issues" open>
							<summary>
								{ sprintf(
									/* translators: %d: rows with something to say. */
									_n(
										'%d thing to look at',
										'%d things to look at',
										run.issues.length,
										'editorialorbit'
									),
									run.issues.length
								) }
							</summary>
							<ul>
								{ run.issues.map( ( issue, index ) => (
									<li
										// Issues have no ID; the list never reorders.
										// eslint-disable-next-line react/no-array-index-key
										key={ index }
										className={ `is-${ issue.level }` }
									>
										<strong>
											{ sprintf(
												/* translators: %d: line in the file. */
												__(
													'Line %d',
													'editorialorbit'
												),
												issue.line
											) }
										</strong>
										{ issue.title
											? ` · ${ issue.title }`
											: '' }
										{ ': ' }
										{ issue.message }
									</li>
								) ) }
							</ul>
						</details>
					) }
					<div className="eo-transfer__actions">
						{ run.report_url && (
							<Button variant="tertiary" href={ run.report_url }>
								{ __(
									'Download the report',
									'editorialorbit'
								) }
							</Button>
						) }
						{ run.status === 'checked' && (
							<>
								<Button
									variant="secondary"
									onClick={ () =>
										setRun( { ...run, status: 'uploaded' } )
									}
								>
									{ __(
										'Change the matching',
										'editorialorbit'
									) }
								</Button>
								<Button
									variant="primary"
									onClick={ start }
									disabled={
										! ( counts.created || counts.updated )
									}
								>
									{ sprintf(
										/* translators: %d: rows to import. */
										_n(
											'Import %d post',
											'Import %d posts',
											( counts.created || 0 ) +
												( counts.updated || 0 ),
											'editorialorbit'
										),
										( counts.created || 0 ) +
											( counts.updated || 0 )
									) }
								</Button>
							</>
						) }
						{ isWorking( run ) && (
							<Button variant="secondary" onClick={ stop }>
								{ __( 'Stop the import', 'editorialorbit' ) }
							</Button>
						) }
						{ [ 'done', 'failed', 'cancelled' ].includes(
							run.status
						) && (
							<Button variant="secondary" onClick={ reset }>
								{ __(
									'Import another file',
									'editorialorbit'
								) }
							</Button>
						) }
					</div>
				</>
			) }
		</Card>
	);
}

/**
 * The Posts tab.
 *
 * @param {Object}   props
 * @param {Function} props.api Client.
 */
export default function PostsTransfer( { api } ) {
	const [ options, setOptions ] = useState( null );
	const [ error, setError ] = useState( '' );

	const load = useCallback( () => {
		setError( '' );
		api( '/posts/transfer' )
			.then( setOptions )
			.catch( ( failure ) =>
				setError(
					errorMessage(
						failure,
						__(
							'Couldn’t load the export choices.',
							'editorialorbit'
						)
					)
				)
			);
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const body = useMemo( () => {
		if ( error ) {
			return (
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ error }
				</Banner>
			);
		}
		if ( ! options ) {
			return (
				<p className="eo-transfer__intro">
					{ __( 'Loading…', 'editorialorbit' ) }
				</p>
			);
		}
		return (
			<>
				<ExportCard api={ api } options={ options } />
				<ImportCard api={ api } options={ options } />
			</>
		);
	}, [ error, options, api, load ] );

	return <div className="eo-transfer">{ body }</div>;
}
