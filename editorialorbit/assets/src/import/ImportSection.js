/**
 * Settings › Import (SCR-IMP-01) and an import's results (SCR-IMP-02); M2-T17.
 *
 * Imports are made by the EditorialOrbit Importer (`push`) or WP-CLI; this screen follows
 * them: the list of runs (polled every 5 s while one works), and for one run (`&job=`) its
 * progress, what was imported, what couldn't be, people without accounts, local edits kept,
 * file checks and the downloads. A finished test run can be imported for real ("Import now").
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';
import apiFetch from '@wordpress/api-fetch';
import {
	Avatar,
	Badge,
	Banner,
	Breadcrumb,
	Button,
	DescriptionList,
	EmptyState,
	Fold,
	ProgressBar,
	SkeletonRows,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { apiFromBoot, errorMessage } from '../common/api';
import {
	cliCommand,
	entityLabel,
	groupMissing,
	isRunning,
	jobUrl,
	progressRows,
	runResult,
	runSubtitle,
	runTitle,
	summarySentence,
	totalRows,
} from './utils';

const POLL_MS = 5000;

/**
 * The run ID in the URL.
 *
 * @return {number|null} ID.
 */
function jobFromUrl() {
	const id = parseInt(
		new URL( window.location.href ).searchParams.get( 'job' ) || '',
		10
	);
	return Number.isFinite( id ) && id > 0 ? id : null;
}

/**
 * Save a report file through the REST route (cookie auth + nonce).
 *
 * @param {number} id     Run.
 * @param {string} format `html` or `json`.
 */
async function download( id, format ) {
	const response = await apiFetch( {
		path: `/editorialorbit/v1/import/${ id }/report?format=${ format }`,
		parse: false,
	} );
	const blob = await response.blob();
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = `import-${ id }-report.${ format }`;
	document.body.appendChild( link );
	link.click();
	link.remove();
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/**
 * Run result as a badge.
 *
 * @param {Object} props
 * @param {Object} props.run Run.
 */
function ResultBadge( { run } ) {
	const result = runResult( run );
	return (
		<Badge variant="result" tone={ result.tone }>
			{ result.text }
		</Badge>
	);
}

/**
 * "For developers": the commands that make an import.
 */
function ForDevelopers() {
	return (
		<Fold
			variant="boxed"
			title={ __( 'For developers', 'editorialorbit' ) }
			summary={ __(
				'The commands that start an import',
				'editorialorbit'
			) }
			headingLevel={ 2 }
		>
			<div className="eo-import__commands">
				<p>
					{ __(
						'Build a bundle with the EditorialOrbit Importer, then load it with WP-CLI on this server, or push it from your computer with an Application Password.',
						'editorialorbit'
					) }
				</p>
				<p className="eo-import__label">
					{ __( 'Test first, then import:', 'editorialorbit' ) }
				</p>
				<pre className="eo-import__code">
					<code>{ cliCommand( true ) }</code>
					{ '\n' }
					<code>{ cliCommand( false ) }</code>
				</pre>
				<p className="eo-import__label">
					{ __( 'Or from your computer:', 'editorialorbit' ) }
				</p>
				<pre className="eo-import__code">
					<code>
						{ `editorialorbit-importer push bundle.zip --site=${ window.location.origin } --user=<your-login> --dry-run` }
					</code>
				</pre>
			</div>
		</Fold>
	);
}

/**
 * SCR-IMP-01: the runs.
 *
 * @param {Object}   props
 * @param {Array}    props.runs    Runs.
 * @param {boolean}  props.loading First load.
 * @param {string}   props.error   Load error.
 * @param {Function} props.onOpen  Open a run.
 * @param {Function} props.onRetry Load again.
 */
function RunList( { runs, loading, error, onOpen, onRetry } ) {
	const columns = useMemo(
		() => [
			{
				id: 'import',
				header: __( 'Import', 'editorialorbit' ),
				cell: ( { row } ) => (
					<div className="eo-import__run">
						<Button
							variant="link"
							className="eo-import__run-title"
							onClick={ () => onOpen( row.original.id ) }
						>
							{ runTitle( row.original ) }
						</Button>
						<span className="eo-import__sub">
							{ runSubtitle( row.original ) }
						</span>
					</div>
				),
			},
			{
				id: 'by',
				header: __( 'Run by', 'editorialorbit' ),
				minWidth: 150,
				cell: ( { row } ) =>
					row.original.run_by?.name ? (
						<span className="eo-import__person">
							<Avatar
								name={ row.original.run_by.name }
								size="sm"
							/>
							{ row.original.run_by.name }
						</span>
					) : (
						<span className="eo-import__sub">
							{ __( 'WP-CLI', 'editorialorbit' ) }
						</span>
					),
			},
			{
				id: 'result',
				header: __( 'Result', 'editorialorbit' ),
				minWidth: 220,
				cell: ( { row } ) => <ResultBadge run={ row.original } />,
			},
			{
				id: 'open',
				header: (
					<span className="screen-reader-text">
						{ __( 'Actions', 'editorialorbit' ) }
					</span>
				),
				align: 'end',
				cell: ( { row } ) => (
					<Button
						variant="tertiary"
						size="sm"
						onClick={ () => onOpen( row.original.id ) }
					>
						{ __( 'See results', 'editorialorbit' ) }
					</Button>
				),
			},
		],
		[ onOpen ]
	);

	if ( loading ) {
		return (
			<SkeletonRows
				rows={ 3 }
				label={ __( 'Loading imports', 'editorialorbit' ) }
			/>
		);
	}

	return (
		<>
			<DataTable
				className="eo-import__runs"
				caption={ __( 'Imports', 'editorialorbit' ) }
				columns={ columns }
				data={ runs }
				getRowId={ ( run ) => String( run.id ) }
				virtualize={ false }
				error={
					error ? (
						<Banner
							kind="error"
							actions={
								<Button
									variant="secondary"
									size="sm"
									onClick={ onRetry }
								>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							}
						>
							{ error }
						</Banner>
					) : undefined
				}
				empty={
					<EmptyState
						kind="first"
						title={ __( 'No imports yet', 'editorialorbit' ) }
						message={ __(
							'No imports yet. Use the EditorialOrbit Importer to create a bundle, then run wp editorialorbit import bundle.zip.',
							'editorialorbit'
						) }
					/>
				}
			/>
			<ForDevelopers />
		</>
	);
}

/**
 * A titled table section, or nothing without rows.
 *
 * @param {Object} props
 * @param {string} props.title   Heading.
 * @param {string} props.intro   Sentence under it.
 * @param {Array}  props.columns Columns.
 * @param {Array}  props.rows    Rows.
 * @param {string} props.id      Section ID.
 */
function TableSection( { title, intro, columns, rows, id } ) {
	if ( ! rows || rows.length === 0 ) {
		return null;
	}
	return (
		<section className="eo-import__section" aria-labelledby={ id }>
			<h3 id={ id } className="eo-import__heading">
				{ title }
			</h3>
			{ intro && <p className="eo-import__intro">{ intro }</p> }
			<DataTable
				caption={ title }
				columns={ columns }
				data={ rows }
				getRowId={ ( row ) => String( row.rowId ) }
				virtualize={ false }
			/>
		</section>
	);
}

/**
 * Plain text column.
 *
 * @param {string} id     Key.
 * @param {string} header Heading.
 * @param {Object} [more] Column options.
 * @return {Object} Column.
 */
function textColumn( id, header, more = {} ) {
	return {
		id,
		header,
		cell: ( { row } ) => row.original[ id ] ?? '',
		...more,
	};
}

/**
 * SCR-IMP-02: one run.
 *
 * @param {Object}   props
 * @param {number}   props.id       Run.
 * @param {Function} props.onBack   Back to the list.
 * @param {Function} props.onOpen   Open another run.
 * @param {Function} props.onChange Runs changed.
 */
function RunDetails( { id, onBack, onOpen, onChange } ) {
	const api = useMemo( () => apiFromBoot(), [] );
	const toast = useToast();
	const [ run, setRun ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const load = useCallback( async () => {
		try {
			setRun( await api( `/import/${ id }` ) );
			setError( '' );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t load this import.', 'editorialorbit' )
				)
			);
		}
	}, [ api, id ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		if ( ! run || ! isRunning( run ) ) {
			return undefined;
		}
		const timer = setTimeout( load, POLL_MS );
		return () => clearTimeout( timer );
	}, [ run, load ] );

	const importNow = async () => {
		setBusy( true );
		try {
			const started = await api( `/import/${ id }/run`, {
				method: 'POST',
			} );
			toast.show( {
				variant: 'success',
				message: __(
					'Import started. This page shows its progress.',
					'editorialorbit'
				),
			} );
			onChange();
			onOpen( started.id );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t start the import.', 'editorialorbit' )
				),
			} );
		} finally {
			setBusy( false );
		}
	};

	const cancel = async () => {
		setBusy( true );
		try {
			await api( `/import/${ id }`, { method: 'DELETE' } );
			await load();
			onChange();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t stop the import.', 'editorialorbit' )
				),
			} );
		} finally {
			setBusy( false );
		}
	};

	const save = async ( format ) => {
		try {
			await download( id, format );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t download the report.', 'editorialorbit' )
				),
			} );
		}
	};

	const report = run?.report?.data || null;
	const totals = report?.totals || run?.totals || {};
	const dryRun = !! run?.dry_run;
	const running = run ? isRunning( run ) : false;

	const totalsColumns = useMemo(
		() => [
			textColumn( 'label', __( 'Type', 'editorialorbit' ) ),
			{
				...textColumn(
					'imported',
					dryRun
						? __( 'Would import', 'editorialorbit' )
						: __( 'Imported', 'editorialorbit' )
				),
				align: 'end',
				minWidth: 110,
			},
			{
				...textColumn( 'skipped', __( 'Unchanged', 'editorialorbit' ) ),
				align: 'end',
				minWidth: 110,
			},
			{
				id: 'failed',
				header: __( 'Couldn’t import', 'editorialorbit' ),
				align: 'end',
				minWidth: 130,
				cell: ( { row } ) =>
					row.original.failed > 0 ? (
						<span className="eo-import__error-count">
							{ row.original.failed.toLocaleString() }
						</span>
					) : (
						'–'
					),
			},
		],
		[ dryRun ]
	);

	if ( error && ! run ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" size="sm" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ error }
			</Banner>
		);
	}
	if ( ! run ) {
		return (
			<SkeletonRows
				rows={ 4 }
				label={ __( 'Loading the import', 'editorialorbit' ) }
			/>
		);
	}

	const failures = ( report?.failures || [] ).map( ( failure, index ) => ( {
		rowId: index,
		item: `${ entityLabel( failure.entity ) } · ${
			failure.source_id || ''
		}`,
		reason: failure.reason,
	} ) );
	const validation = ( report?.validation?.errors || [] ).map(
		( issue, index ) => ( {
			rowId: index,
			file: issue.file,
			item: issue.source_id || '',
			reason: issue.reason,
		} )
	);
	const suggestions = Object.fromEntries(
		( report?.user_mapping?.role_suggestions || [] ).map( ( row ) => [
			row.email,
			row.suggested,
		] )
	);
	const people = ( report?.user_mapping?.unmatched || [] ).map(
		( person, index ) => ( {
			rowId: index,
			name: person.name,
			email: person.email,
			role: suggestions[ person.email ] || '',
		} )
	);
	const conflicts = ( report?.conflicts || [] ).map( ( row, index ) => ( {
		rowId: index,
		item: entityLabel( row.entity ),
		source: row.source_id,
	} ) );
	const missing = groupMissing( report?.missing_in_source || [] );
	const keptHtml = ( report?.kept_as_html || [] ).map( ( row, index ) => ( {
		rowId: index,
		task: row.ref,
		nodes: ( row.nodes || [] ).join( ', ' ),
	} ) );
	const sites = ( report?.unmatched_sites || [] ).map( ( row, index ) => ( {
		rowId: index,
		url: row.url,
		message: row.message,
		tasks: ( row.tasks || [] ).length,
	} ) );
	const notices = report?.notices || [];
	const assets = report?.assets || {};

	return (
		<div className="eo-import eo-import--details">
			<Breadcrumb
				items={ [
					{
						label: __( 'Import', 'editorialorbit' ),
						href: jobUrl( window.location.href, null ),
					},
					{ label: runTitle( run ) },
				] }
				label={ __( 'Import', 'editorialorbit' ) }
			/>
			<header className="eo-import__head">
				<div className="eo-import__titles">
					<h2 className="eo-import__title">
						{ runTitle( run ) } <ResultBadge run={ run } />
					</h2>
					<p className="eo-import__summary">
						{ running
							? __(
									'Working… this page updates by itself.',
									'editorialorbit'
							  )
							: summarySentence( totals, dryRun ) }{ ' ' }
						{ run.run_by?.name &&
							sprintf(
								/* translators: %s: person's name. */
								__( 'Run by %s.', 'editorialorbit' ),
								run.run_by.name
							) }
					</p>
				</div>
				<div className="eo-import__actions">
					{ running && (
						<Button
							variant="secondary"
							onClick={ cancel }
							loading={ busy }
						>
							{ __( 'Stop import', 'editorialorbit' ) }
						</Button>
					) }
					{ run.report && (
						<Button
							variant="secondary"
							onClick={ () => save( 'html' ) }
						>
							{ __( 'Download report', 'editorialorbit' ) }
						</Button>
					) }
					{ run.can_import && (
						<Button
							variant="primary"
							onClick={ importNow }
							loading={ busy }
						>
							{ __( 'Import now', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			</header>

			{ dryRun && run.status === 'done' && (
				<Banner kind="info">
					{ run.can_import
						? __(
								'This was a test run: nothing was saved. Check the results, then choose Import now.',
								'editorialorbit'
						  )
						: __(
								'This was a test run: nothing was saved. Its bundle is no longer on the site; run the importer again to import.',
								'editorialorbit'
						  ) }
				</Banner>
			) }
			{ run.status === 'failed' && (
				<Banner
					kind="error"
					title={ __( 'The import stopped', 'editorialorbit' ) }
				>
					{ run.error ||
						__( 'Nothing was imported.', 'editorialorbit' ) }
				</Banner>
			) }
			{ notices.length > 0 && (
				<Banner kind="info">
					<ul className="eo-import__notices">
						{ notices.map( ( notice ) => (
							<li key={ notice }>{ notice }</li>
						) ) }
					</ul>
				</Banner>
			) }

			{ running && (
				<section className="eo-import__section" aria-live="polite">
					<h3 className="eo-import__heading">
						{ __( 'Progress', 'editorialorbit' ) }
					</h3>
					{ progressRows( run.progress ).length === 0 && (
						<p className="eo-import__intro">
							{ __( 'Checking the bundle…', 'editorialorbit' ) }
						</p>
					) }
					{ progressRows( run.progress ).map( ( row ) => (
						<ProgressBar
							key={ row.key }
							label={ row.label }
							value={ row.done }
							max={ row.total }
							showLabel
							size="sm"
						/>
					) ) }
				</section>
			) }

			<TableSection
				id="eo-import-validation"
				title={ __( 'Problems in the bundle', 'editorialorbit' ) }
				intro={ __(
					'Fix these in the source and build the bundle again. Nothing was imported.',
					'editorialorbit'
				) }
				columns={ [
					textColumn( 'file', __( 'File', 'editorialorbit' ), {
						mono: true,
					} ),
					textColumn( 'item', __( 'Item', 'editorialorbit' ), {
						mono: true,
					} ),
					textColumn( 'reason', __( 'Why', 'editorialorbit' ), {
						wrap: true,
					} ),
				] }
				rows={ validation }
			/>

			{ ! running && totalRows( totals ).length > 0 && (
				<section
					className="eo-import__section"
					aria-labelledby="eo-import-totals"
				>
					<h3 id="eo-import-totals" className="eo-import__heading">
						{ dryRun
							? __( 'What would be imported', 'editorialorbit' )
							: __( 'What was imported', 'editorialorbit' ) }
					</h3>
					<DataTable
						caption={ __( 'What was imported', 'editorialorbit' ) }
						columns={ totalsColumns }
						data={ totalRows( totals ) }
						getRowId={ ( row ) => row.key }
						virtualize={ false }
					/>
				</section>
			) }

			<TableSection
				id="eo-import-failures"
				title={ __( 'Couldn’t be imported', 'editorialorbit' ) }
				columns={ [
					textColumn( 'item', __( 'Item', 'editorialorbit' ) ),
					textColumn( 'reason', __( 'Why', 'editorialorbit' ), {
						wrap: true,
					} ),
				] }
				rows={ failures }
			/>
			<TableSection
				id="eo-import-people"
				title={ __( 'Match people', 'editorialorbit' ) }
				intro={ __(
					'These people from CMP have no WordPress account with the same email. Their history and comments show “Imported user”. Add them in Users with the suggested role, then run the import again to link their work.',
					'editorialorbit'
				) }
				columns={ [
					textColumn(
						'name',
						__( 'Person in CMP', 'editorialorbit' )
					),
					textColumn( 'email', __( 'Email', 'editorialorbit' ) ),
					textColumn(
						'role',
						__( 'Suggested role', 'editorialorbit' )
					),
				] }
				rows={ people }
			/>
			<TableSection
				id="eo-import-conflicts"
				title={ __( 'Edited here, so kept', 'editorialorbit' ) }
				intro={ __(
					'These were changed on this site after the last import. Your changes were kept; import with --overwrite to take CMP’s version.',
					'editorialorbit'
				) }
				columns={ [
					textColumn( 'item', __( 'Type', 'editorialorbit' ) ),
					textColumn( 'source', __( 'In CMP', 'editorialorbit' ), {
						mono: true,
					} ),
				] }
				rows={ conflicts }
			/>
			<TableSection
				id="eo-import-sites"
				title={ __( 'Sites to connect', 'editorialorbit' ) }
				columns={ [
					textColumn( 'url', __( 'Site', 'editorialorbit' ) ),
					textColumn(
						'message',
						__( 'What to do', 'editorialorbit' )
					),
					textColumn( 'tasks', __( 'Tasks', 'editorialorbit' ), {
						align: 'end',
					} ),
				] }
				rows={ sites }
			/>

			{ report && ! running && (
				<section
					className="eo-import__section"
					aria-labelledby="eo-import-files"
				>
					<h3 id="eo-import-files" className="eo-import__heading">
						{ __( 'File checks', 'editorialorbit' ) }
					</h3>
					<DescriptionList
						variant="grid"
						termWidth={ 240 }
						items={ [
							{
								term: __(
									'Checked and saved',
									'editorialorbit'
								),
								value: (
									assets.verified || 0
								).toLocaleString(),
							},
							{
								term: __(
									'Already on the site, reused',
									'editorialorbit'
								),
								value: ( assets.reused || 0 ).toLocaleString(),
							},
							{
								term: __(
									'Damaged, not saved',
									'editorialorbit'
								),
								value:
									assets.checksum_failed > 0 ? (
										<span className="eo-import__error-count">
											{ assets.checksum_failed.toLocaleString() }
										</span>
									) : (
										'0'
									),
							},
						] }
					/>
				</section>
			) }

			<TableSection
				id="eo-import-missing"
				title={ __( 'No longer in CMP', 'editorialorbit' ) }
				intro={ __(
					'These were imported before but aren’t in this bundle. They were left as they are.',
					'editorialorbit'
				) }
				columns={ [
					textColumn( 'item', __( 'Type', 'editorialorbit' ) ),
					textColumn( 'count', __( 'How many', 'editorialorbit' ), {
						align: 'end',
					} ),
					textColumn( 'examples', __( 'In CMP', 'editorialorbit' ), {
						mono: true,
						wrap: true,
					} ),
				] }
				rows={ missing }
			/>
			<TableSection
				id="eo-import-html"
				title={ __( 'Kept as HTML', 'editorialorbit' ) }
				intro={ __(
					'Parts of these articles have no matching block, so they were kept as HTML blocks.',
					'editorialorbit'
				) }
				columns={ [
					textColumn( 'task', __( 'Task', 'editorialorbit' ), {
						mono: true,
					} ),
					textColumn( 'nodes', __( 'Kept', 'editorialorbit' ) ),
				] }
				rows={ keptHtml }
			/>

			<Fold
				variant="plain"
				title={ __( 'Details for support', 'editorialorbit' ) }
				headingLevel={ 3 }
			>
				<DescriptionList
					variant="compact"
					items={ [
						{
							term: __( 'Import ID', 'editorialorbit' ),
							value: String( run.id ),
							mono: true,
						},
						{
							term: __( 'Started', 'editorialorbit' ),
							value: run.started_at
								? dateI18n( 'j F Y, H:i', run.started_at )
								: '–',
						},
						{
							term: __( 'Finished', 'editorialorbit' ),
							value: run.finished_at
								? dateI18n( 'j F Y, H:i', run.finished_at )
								: '–',
						},
						{
							term: __( 'Source', 'editorialorbit' ),
							value: `${ run.source?.platform || '–' } · ${
								run.source?.tenant || ''
							}`,
							mono: true,
						},
						{
							term: __( 'Bundle', 'editorialorbit' ),
							value: run.filename || '–',
							mono: true,
						},
						{
							term: __( 'Checksum', 'editorialorbit' ),
							value: report?.bundle?.sha256 || '–',
							mono: true,
						},
					] }
				/>
				{ ( report?.source_warnings || [] ).length > 0 && (
					<ul className="eo-import__warnings">
						{ report.source_warnings.map( ( warning ) => (
							<li key={ warning.code }>
								{ warning.message }
								{ warning.count ? ` (${ warning.count })` : '' }
							</li>
						) ) }
					</ul>
				) }
				{ run.report && (
					<Button
						variant="tertiary"
						size="sm"
						onClick={ () => save( 'json' ) }
					>
						{ __( 'Download JSON', 'editorialorbit' ) }
					</Button>
				) }
			</Fold>

			<Button variant="tertiary" onClick={ onBack }>
				{ __( 'Back to imports', 'editorialorbit' ) }
			</Button>
		</div>
	);
}

/**
 * The section: the list, or one run when the URL has `&job=`.
 */
export default function ImportSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const [ job, setJob ] = useState( jobFromUrl );
	const [ runs, setRuns ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const result = await api.list( '/import', {
				query: { per_page: 50 },
			} );
			setRuns( result.data );
			setError( '' );
		} catch ( failure ) {
			setError(
				errorMessage(
					failure,
					__( 'Couldn’t load the imports.', 'editorialorbit' )
				)
			);
		} finally {
			setLoading( false );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		if ( job || ! runs.some( isRunning ) ) {
			return undefined;
		}
		const timer = setTimeout( load, POLL_MS );
		return () => clearTimeout( timer );
	}, [ job, runs, load ] );

	useEffect( () => {
		const onPop = () => setJob( jobFromUrl() );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const open = useCallback( ( id ) => {
		window.history.pushState( {}, '', jobUrl( window.location.href, id ) );
		setJob( id );
		window.scrollTo?.( 0, 0 );
	}, [] );

	const back = useCallback( () => {
		window.history.pushState(
			{},
			'',
			jobUrl( window.location.href, null )
		);
		setJob( null );
		load();
	}, [ load ] );

	if ( job ) {
		return (
			<RunDetails
				key={ job }
				id={ job }
				onBack={ back }
				onOpen={ open }
				onChange={ load }
			/>
		);
	}

	return (
		<div className="eo-import">
			<RunList
				runs={ runs }
				loading={ loading }
				error={ error }
				onOpen={ open }
				onRetry={ load }
			/>
		</div>
	);
}
