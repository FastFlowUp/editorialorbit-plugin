/**
 * Import redirects (SCR-SET-19, EO-CORE-022): from a CSV file or another redirect plugin.
 * Every import is checked first (a dry run that changes nothing): the dialog shows what
 * would be added and updated and each row with a problem, with the error report to
 * download, before the import itself. A large import goes on in the background: the dialog
 * shows its progress until it ends, and closing it doesn't stop it (R948).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	FileDrop,
	IconArrowRight,
	SkeletonText,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { download, errorReportCsv, reportSummary } from './utils';
import {
	ImportProgressBar,
	isRunning,
	useImportProgress,
} from './ImportProgress';

const PLUGIN_NAMES = {
	redirection: 'Redirection',
	rank_math: 'Rank Math',
};

/**
 * The report of a check.
 *
 * @param {Object} props
 * @param {Object} props.report The dry run's report.
 */
function Report( { report } ) {
	return (
		<div className="eo-redirects__report" aria-live="polite">
			<p className="eo-redirects__report-summary">
				{ reportSummary( report ) }
			</p>
			{ report.preview.length > 0 && (
				<ul className="eo-redirects__report-list">
					{ report.preview.slice( 0, 8 ).map( ( row ) => (
						<li key={ `${ row.row }-${ row.source }` }>
							<code>{ row.source }</code>
							<IconArrowRight
								size={ 14 }
								className="eo-icon-inline"
								aria-hidden="true"
							/>
							<span className="eo-visually-hidden">
								{ __( 'to', 'editorialorbit' ) }
							</span>
							<span>
								{ row.target ||
									__( 'Gone (410)', 'editorialorbit' ) }
							</span>
							<span className="eo-redirects__report-action">
								{ row.action === 'update'
									? __( 'Update', 'editorialorbit' )
									: __( 'New', 'editorialorbit' ) }
							</span>
						</li>
					) ) }
				</ul>
			) }
			{ report.errors.length > 0 && (
				<Banner
					kind="warning"
					title={ sprintf(
						/* translators: %d: rows with a problem. */
						_n(
							'%d row won’t be imported',
							'%d rows won’t be imported',
							report.errors.length,
							'editorialorbit'
						),
						report.errors.length
					) }
					actions={
						<Button
							variant="secondary"
							size="sm"
							onClick={ () =>
								download(
									'redirects-problems.csv',
									errorReportCsv( report.errors )
								)
							}
						>
							{ __( 'Download error report', 'editorialorbit' ) }
						</Button>
					}
				>
					<ul className="eo-redirects__report-errors">
						{ report.errors.slice( 0, 5 ).map( ( error ) => (
							<li key={ `${ error.row }-${ error.source }` }>
								{ sprintf(
									/* translators: 1: row number, 2: why. */
									__( 'Row %1$d: %2$s', 'editorialorbit' ),
									error.row,
									error.message
								) }
							</li>
						) ) }
					</ul>
				</Banner>
			) }
		</div>
	);
}

/**
 * The dialog.
 *
 * @param {Object}   props
 * @param {boolean}  props.open    Open.
 * @param {string}   props.source  `csv`, `redirection` or `rank_math`.
 * @param {Function} props.api     REST client.
 * @param {Function} props.onClose Called to close, with the progress of an import that goes on
 *                                 in the background (or null) and whether an import started.
 * @param {Function} props.onDone  Called with the final report.
 */
export default function ImportDialog( { open, source, api, onClose, onDone } ) {
	const [ csv, setCsv ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ report, setReport ] = useState( null );
	const [ checking, setChecking ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	const [ job, setJob ] = useState( null );
	const [ stopped, setStopped ] = useState( false );
	const progress = useImportProgress( api, job, {
		onDone,
		onFailed: ( message ) => {
			setStopped( true );
			setFailure( message );
		},
	} );
	const background = job !== null;
	const fromPlugin = source !== 'csv';
	const path = fromPlugin
		? `/redirects/import/${ source }`
		: '/redirects/import';

	const check = async ( text ) => {
		setChecking( true );
		setFailure( '' );
		setReport( null );
		try {
			setReport(
				await api( path, {
					method: 'POST',
					data: fromPlugin
						? { dry_run: true }
						: { csv: text, dry_run: true },
				} )
			);
		} catch ( error ) {
			setFailure(
				errorMessage(
					error,
					__( 'Couldn’t check the file.', 'editorialorbit' )
				)
			);
		} finally {
			setChecking( false );
		}
	};

	useEffect( () => {
		if ( open && fromPlugin ) {
			check( '' );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open, source ] );

	const read = ( files ) => {
		const file = files[ 0 ];
		if ( ! file ) {
			return;
		}
		setName( file.name );
		const reader = new window.FileReader();
		reader.onload = () => {
			const text = String( reader.result || '' );
			setCsv( text );
			check( text );
		};
		reader.onerror = () =>
			setFailure( __( 'This file can’t be read.', 'editorialorbit' ) );
		reader.readAsText( file, 'utf-8' );
	};

	const total = report ? report.added + report.updated : 0;
	const title = fromPlugin
		? sprintf(
				/* translators: %s: plugin name. */
				__( 'Import from %s', 'editorialorbit' ),
				PLUGIN_NAMES[ source ] || source
		  )
		: __( 'Import redirects', 'editorialorbit' );

	const importAction = {
		// "Import 0 redirects" before a file is chosen reads as broken.
		label: report
			? sprintf(
					/* translators: %d: redirects to import. */
					_n(
						'Import %d redirect',
						'Import %d redirects',
						total,
						'editorialorbit'
					),
					total
			  )
			: __( 'Import', 'editorialorbit' ),
		disabledReason:
			report && total > 0
				? undefined
				: __( 'There’s nothing to import yet', 'editorialorbit' ),
		onAction: async () => {
			try {
				const answer = await api( path, {
					method: 'POST',
					data: fromPlugin
						? { dry_run: false }
						: { csv, dry_run: false },
				} );
				if ( answer?.job_id ) {
					// A large import: follow it here; the dialog stays open.
					setJob( answer );
					return false;
				}
				onDone( answer );
				return undefined;
			} catch ( error ) {
				setFailure(
					errorMessage(
						error,
						__( 'Couldn’t import the redirects.', 'editorialorbit' )
					)
				);
				return false;
			}
		},
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) =>
				! next &&
				onClose( isRunning( progress ) ? progress : null, background )
			}
			size="md"
			title={ title }
			description={
				fromPlugin
					? __(
							'Plain address redirects come across. The other plugin keeps its own list: turn its redirects off once you’re happy.',
							'editorialorbit'
					  )
					: __(
							'A UTF-8 CSV file whose first row names the columns: source, target, type, enabled, ignore_query, ignore_slash, note. Up to 5,000 rows.',
							'editorialorbit'
					  )
			}
			// While a large import goes on, the only button is Close.
			primaryAction={ background ? undefined : importAction }
		>
			<div className="eo-redirects__import">
				{ background && (
					<>
						<ImportProgressBar
							progress={ progress }
							stopped={ stopped }
						/>
						{ ! stopped && (
							<p className="eo-redirects__import-note">
								{ __(
									'There are a lot of redirects, so they’re imported in the background. You can close this and keep working: Redirects shows how far the import has got.',
									'editorialorbit'
								) }
							</p>
						) }
					</>
				) }
				{ ! fromPlugin && ! background && (
					<FileDrop
						multiple={ false }
						accept={ [ '.csv', 'text/csv' ] }
						maxSize={ 2 * 1024 * 1024 }
						onFiles={ read }
						rules={
							name || __( 'CSV, up to 2 MB', 'editorialorbit' )
						}
					/>
				) }
				{ failure && <Banner kind="error">{ failure }</Banner> }
				{ checking && (
					<SkeletonText
						lines={ 3 }
						label={ __( 'Checking', 'editorialorbit' ) }
					/>
				) }
				{ report && ! background && <Report report={ report } /> }
			</div>
		</Dialog>
	);
}
