/**
 * Settings › Brand rules › Words to avoid (SCR-SET-13; EO-SET-015, R45b): words and phrases the
 * team shouldn't publish, each with an optional reason and a better word. They're checked
 * without AI when a task is submitted or approved, and underlined in the editor.
 *
 * Routes: `GET|POST /brand-rules/blocked-terms`, `DELETE …/{id}`, `POST …/import` (with a
 * preview), `POST …/export`; the two "when" switches are `eorb_settings_general.brand_rules`.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Dialog,
	EmptyState,
	FileDrop,
	FormField,
	Input,
	RadioGroup,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage, fieldErrors } from '../../common/api';

const POLL_MS = 1500;

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export default function TermsSection( { api } ) {
	const toast = useToast();
	const [ terms, setTerms ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const [ importing, setImporting ] = useState( false );
	const [ exporting, setExporting ] = useState( false );

	const load = useCallback( async () => {
		setError( '' );
		try {
			setTerms( await api( '/brand-rules/blocked-terms?all=1' ) );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api ] );
	useEffect( () => {
		load();
	}, [ load ] );

	const shown = useMemo( () => {
		const needle = search.trim().toLowerCase();
		return ( terms || [] ).filter(
			( row ) =>
				! needle ||
				[ row.term, row.reason, row.replacement ].some( ( text ) =>
					String( text || '' )
						.toLowerCase()
						.includes( needle )
				)
		);
	}, [ terms, search ] );

	const exportCsv = async () => {
		setExporting( true );
		try {
			const { export_id: id } = await api(
				'/brand-rules/blocked-terms/export',
				{
					method: 'POST',
				}
			);
			let done = null;
			for ( let tries = 0; tries < 40; tries++ ) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, POLL_MS )
				);
				done = await api( `/exports/${ id }` );
				if ( done.status !== 'queued' ) {
					break;
				}
			}
			if ( done?.status === 'done' && done.download_url ) {
				window.location.assign( done.download_url );
			} else {
				toast.show( {
					variant: 'info',
					message: __(
						'The file is still being made. It will be in Reports › Exports.',
						'editorialorbit'
					),
				} );
			}
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setExporting( false );
		}
	};

	const columns = useMemo(
		() => [
			{
				id: 'term',
				header: __( 'Word or phrase', 'editorialorbit' ),
				minWidth: 160,
				cell: ( { row } ) => (
					<span className="eo-terms__term">
						{ row.original.term }
					</span>
				),
			},
			{
				id: 'reason',
				header: __( 'Why', 'editorialorbit' ),
				wrap: true,
				minWidth: 200,
				cell: ( { row } ) =>
					row.original.reason || (
						<span className="eo-terms__none">—</span>
					),
			},
			{
				id: 'replacement',
				header: __( 'Write instead', 'editorialorbit' ),
				minWidth: 140,
				cell: ( { row } ) =>
					row.original.replacement || (
						<span className="eo-terms__none">—</span>
					),
			},
			{
				id: 'added_by',
				header: __( 'Added by', 'editorialorbit' ),
				hideBelow: 720,
				cell: ( { row } ) => row.original.added_by,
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
				cell: ( { row } ) => (
					<span className="eo-terms__row-actions">
						<Button
							variant="tertiary"
							size="sm"
							onClick={ () => setEditing( row.original ) }
							aria-label={ sprintf(
								/* translators: %s: the word. */
								__( 'Edit %s', 'editorialorbit' ),
								row.original.term
							) }
						>
							{ __( 'Edit', 'editorialorbit' ) }
						</Button>
						<Button
							variant="tertiary"
							size="sm"
							onClick={ () => setRemoving( row.original ) }
							aria-label={ sprintf(
								/* translators: %s: the word. */
								__( 'Remove %s', 'editorialorbit' ),
								row.original.term
							) }
						>
							{ __( 'Remove', 'editorialorbit' ) }
						</Button>
					</span>
				),
			},
		],
		[]
	);

	const has = Array.isArray( terms ) && terms.length > 0;

	return (
		<div className="eo-terms">
			<div className="eo-terms__head">
				<p className="eo-terms__lead">
					{ __(
						'Words and phrases your team shouldn’t use. Checked when a task is submitted or approved, even with AI off, and underlined while people write.',
						'editorialorbit'
					) }
				</p>
				<div className="eo-terms__actions">
					<Button
						variant="secondary"
						onClick={ () => setImporting( true ) }
					>
						{ __( 'Import a list', 'editorialorbit' ) }
					</Button>
					{ has && (
						<Button
							variant="primary"
							onClick={ () => setEditing( {} ) }
						>
							{ __( 'Add a word', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			</div>

			{ has && (
				<div className="eo-terms__toolbar">
					<Input
						type="search"
						aria-label={ __( 'Search the list', 'editorialorbit' ) }
						placeholder={ sprintf(
							/* translators: %d: number of words. */
							_n(
								'Search %d word',
								'Search %d words',
								terms.length,
								'editorialorbit'
							),
							terms.length
						) }
						value={ search }
						onChange={ setSearch }
					/>
					<Button
						variant="tertiary"
						size="sm"
						onClick={ exportCsv }
						loading={ exporting }
					>
						{ __( 'Download as CSV', 'editorialorbit' ) }
					</Button>
				</div>
			) }

			<DataTable
				className="eo-terms__table"
				caption={ __( 'Words to avoid', 'editorialorbit' ) }
				columns={ columns }
				data={ shown }
				getRowId={ ( row ) => String( row.id ) }
				busy={ terms === null && ! error }
				error={
					error ? (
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
					) : undefined
				}
				empty={
					has ? (
						<EmptyState
							size="inline"
							message={ __(
								'No word matches this search.',
								'editorialorbit'
							) }
						/>
					) : (
						<EmptyState
							size="inline"
							message={ __(
								'No brand rules yet. Add words your team should never publish.',
								'editorialorbit'
							) }
							action={
								<Button
									variant="primary"
									onClick={ () => setEditing( {} ) }
								>
									{ __( 'Add a word', 'editorialorbit' ) }
								</Button>
							}
						/>
					)
				}
			/>

			<WhenChecked api={ api } />

			<TermDialog
				term={ editing }
				api={ api }
				onClose={ () => setEditing( null ) }
				onSaved={ ( message ) => {
					setEditing( null );
					toast.show( { variant: 'success', message } );
					load();
				} }
			/>

			<ImportDialog
				open={ importing }
				api={ api }
				onClose={ () => setImporting( false ) }
				onDone={ ( result ) => {
					setImporting( false );
					toast.show( {
						variant: 'success',
						message: sprintf(
							/* translators: 1: words added, 2: words updated. */
							__(
								'%1$d words added, %2$d updated',
								'editorialorbit'
							),
							result.added,
							result.updated
						),
					} );
					load();
				} }
			/>

			<Dialog
				open={ removing !== null }
				onOpenChange={ ( open ) => ! open && setRemoving( null ) }
				size="sm"
				title={ sprintf(
					/* translators: %s: the word. */
					__( 'Remove “%s” from the list?', 'editorialorbit' ),
					removing?.term || ''
				) }
				description={ __(
					'It won’t be checked or underlined any more.',
					'editorialorbit'
				) }
				primaryAction={ {
					label: __( 'Remove', 'editorialorbit' ),
					tone: 'danger',
					onAction: async () => {
						try {
							await api(
								`/brand-rules/blocked-terms/${ removing.id }`,
								{
									method: 'DELETE',
								}
							);
							setRemoving( null );
							toast.show( {
								variant: 'success',
								message: __( 'Word removed', 'editorialorbit' ),
							} );
							load();
						} catch ( failure ) {
							toast.show( {
								variant: 'error',
								message: errorMessage( failure ),
							} );
						}
					},
				} }
			/>
		</div>
	);
}

/**
 * When the list is checked: on submit, on approve (`eorb_settings_general.brand_rules`).
 *
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
function WhenChecked( { api } ) {
	const toast = useToast();
	const [ rules, setRules ] = useState( null );
	useEffect( () => {
		api( '/settings/general' )
			.then( ( response ) =>
				setRules(
					response?.values?.brand_rules || {
						check_on_submit: true,
						check_on_approve: true,
					}
				)
			)
			.catch( () => setRules( null ) );
	}, [ api ] );
	if ( ! rules ) {
		return null;
	}
	const save = async ( key, on ) => {
		const next = { ...rules, [ key ]: on };
		setRules( next );
		try {
			await api( '/settings/general', {
				method: 'PUT',
				data: { values: { brand_rules: next } },
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Settings saved', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			setRules( rules );
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};
	return (
		<Card
			title={ __( 'When the list is checked', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-terms__when"
		>
			<Toggle
				variant="trailing"
				label={ __(
					'When a task is submitted for review',
					'editorialorbit'
				) }
				description={ __(
					'The writer sees every match with the reason. It warns; it never blocks.',
					'editorialorbit'
				) }
				checked={ rules.check_on_submit !== false }
				onChange={ ( on ) => save( 'check_on_submit', on ) }
			/>
			<Toggle
				variant="trailing"
				label={ __( 'When a task is approved', 'editorialorbit' ) }
				description={ __(
					'To stop approval, add “No blocked terms” as a required check to the task’s steps.',
					'editorialorbit'
				) }
				checked={ rules.check_on_approve !== false }
				onChange={ ( on ) => save( 'check_on_approve', on ) }
			/>
		</Card>
	);
}

/**
 * Add or edit one word.
 *
 * @param {Object}      props
 * @param {Object|null} props.term    `{}` to add, a row to edit, null when closed.
 * @param {Function}    props.api     REST client.
 * @param {Function}    props.onClose Close.
 * @param {Function}    props.onSaved `( message ) => void`.
 */
function TermDialog( { term, api, onClose, onSaved } ) {
	const [ values, setValues ] = useState( {
		term: '',
		reason: '',
		replacement: '',
	} );
	const [ errors, setErrors ] = useState( {} );
	const editing = Boolean( term?.id );
	const first = useRef( null );
	useEffect( () => {
		if ( term ) {
			setValues( {
				term: term.term || '',
				reason: term.reason || '',
				replacement: term.replacement || '',
			} );
			setErrors( {} );
		}
	}, [ term ] );
	const set = ( key ) => ( text ) =>
		setValues( ( current ) => ( { ...current, [ key ]: text } ) );

	return (
		<Dialog
			open={ term !== null }
			onOpenChange={ ( open ) => ! open && onClose() }
			size="md"
			initialFocus={ first }
			title={
				editing
					? __( 'Edit word', 'editorialorbit' )
					: __( 'Add a word', 'editorialorbit' )
			}
			primaryAction={ {
				label: editing
					? __( 'Save word', 'editorialorbit' )
					: __( 'Add word', 'editorialorbit' ),
				disabledReason: values.term.trim()
					? undefined
					: __( 'Enter a word or phrase', 'editorialorbit' ),
				onAction: async () => {
					try {
						if (
							editing &&
							term.term.toLowerCase() !==
								values.term.trim().toLowerCase()
						) {
							await api(
								`/brand-rules/blocked-terms/${ term.id }`,
								{
									method: 'DELETE',
								}
							);
						}
						await api( '/brand-rules/blocked-terms', {
							method: 'POST',
							data: { ...values, update: editing },
						} );
						onSaved(
							editing
								? __( 'Word saved', 'editorialorbit' )
								: __( 'Word added', 'editorialorbit' )
						);
					} catch ( failure ) {
						setErrors(
							fieldErrors( failure ) || {
								term: errorMessage( failure ),
							}
						);
					}
				},
			} }
		>
			<div className="eo-terms__form">
				<FormField
					label={ __( 'Word or phrase', 'editorialorbit' ) }
					help={ __(
						'Matched as a whole word, in any case: “cheap” finds “Cheap” but not “cheapest”.',
						'editorialorbit'
					) }
					error={ errors.term }
					required
				>
					<Input
						ref={ first }
						value={ values.term }
						maxLength={ 191 }
						onChange={ set( 'term' ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Why', 'editorialorbit' ) }
					help={ __(
						'Shown to the writer with the match.',
						'editorialorbit'
					) }
					optional
					error={ errors.reason }
				>
					<Input
						value={ values.reason }
						maxLength={ 255 }
						onChange={ set( 'reason' ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Write instead', 'editorialorbit' ) }
					optional
					error={ errors.replacement }
				>
					<Input
						value={ values.replacement }
						maxLength={ 191 }
						onChange={ set( 'replacement' ) }
					/>
				</FormField>
			</div>
		</Dialog>
	);
}

/**
 * Import a CSV list: pick the file, see what it adds, updates and skips, choose Add or Replace.
 *
 * @param {Object}   props
 * @param {boolean}  props.open    Open.
 * @param {Function} props.api     REST client.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onDone  `( result ) => void`.
 */
function ImportDialog( { open, api, onClose, onDone } ) {
	const [ csv, setCsv ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ mode, setMode ] = useState( 'merge' );
	const [ preview, setPreview ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( ! open ) {
			setCsv( '' );
			setName( '' );
			setPreview( null );
			setError( '' );
			setMode( 'merge' );
		}
	}, [ open ] );

	useEffect( () => {
		if ( ! csv ) {
			return;
		}
		let alive = true;
		setPreview( null );
		setError( '' );
		api( '/brand-rules/blocked-terms/import', {
			method: 'POST',
			data: { csv, mode, preview: true },
		} )
			.then( ( result ) => alive && setPreview( result ) )
			.catch(
				( failure ) => alive && setError( errorMessage( failure ) )
			);
		return () => {
			alive = false;
		};
	}, [ api, csv, mode ] );

	const read = ( files ) => {
		const file = files[ 0 ];
		if ( ! file ) {
			return;
		}
		setName( file.name );
		const reader = new window.FileReader();
		reader.onload = () => setCsv( String( reader.result || '' ) );
		reader.onerror = () =>
			setError( __( 'This file can’t be read.', 'editorialorbit' ) );
		reader.readAsText( file, 'utf-8' );
	};
	const total = preview ? preview.added + preview.updated : 0;

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="md"
			title={ __( 'Import a list', 'editorialorbit' ) }
			description={ __(
				'A UTF-8 CSV file with a term column, and optionally reason and replacement. Up to 5,000 rows.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: preview
					? sprintf(
							/* translators: %d: words to import. */
							_n(
								'Import %d word',
								'Import %d words',
								total,
								'editorialorbit'
							),
							total
					  )
					: __( 'Import', 'editorialorbit' ),
				disabledReason:
					preview && total > 0
						? undefined
						: __( 'Choose a file first', 'editorialorbit' ),
				onAction: async () => {
					try {
						onDone(
							await api( '/brand-rules/blocked-terms/import', {
								method: 'POST',
								data: { csv, mode },
							} )
						);
					} catch ( failure ) {
						setError( errorMessage( failure ) );
					}
				},
			} }
		>
			<div className="eo-terms__import">
				<FileDrop
					accept={ [ '.csv', 'text/csv' ] }
					maxSize={ 2 * 1024 * 1024 }
					onFiles={ read }
					rules={ name || __( 'CSV, up to 2 MB', 'editorialorbit' ) }
				/>
				<RadioGroup
					label={ __(
						'What to do with the current list',
						'editorialorbit'
					) }
					value={ mode }
					onChange={ setMode }
					options={ [
						{
							value: 'merge',
							label: __( 'Add to it', 'editorialorbit' ),
							description: __(
								'Words already there get the file’s reason and replacement.',
								'editorialorbit'
							),
						},
						{
							value: 'replace',
							label: __( 'Replace it', 'editorialorbit' ),
							description: __(
								'The list becomes exactly the file.',
								'editorialorbit'
							),
						},
					] }
				/>
				{ error && <Banner kind="error">{ error }</Banner> }
				{ preview && (
					<ul className="eo-terms__preview" aria-live="polite">
						<li>
							{ sprintf(
								/* translators: %d: new words. */
								_n(
									'%d new',
									'%d new',
									preview.added,
									'editorialorbit'
								),
								preview.added
							) }
						</li>
						<li>
							{ sprintf(
								/* translators: %d: updated words. */
								_n(
									'%d updated',
									'%d updated',
									preview.updated,
									'editorialorbit'
								),
								preview.updated
							) }
						</li>
						<li>
							{ sprintf(
								/* translators: %d: skipped rows. */
								_n(
									'%d skipped',
									'%d skipped',
									preview.skipped.length,
									'editorialorbit'
								),
								preview.skipped.length
							) }
							{ preview.skipped.length > 0 &&
								` (${ preview.skipped
									.slice( 0, 5 )
									.map( ( row ) =>
										sprintf(
											/* translators: 1: row number, 2: reason. */
											__(
												'row %1$d: %2$s',
												'editorialorbit'
											),
											row.row,
											row.reason
										)
									)
									.join( '; ' ) })` }
						</li>
					</ul>
				) }
			</div>
		</Dialog>
	);
}
