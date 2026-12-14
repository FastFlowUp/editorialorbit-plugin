/**
 * Settings › Activity log › Export approval records (SCR-WF-21 bulk; EO-WF-038, M3-T44): a
 * date range, an optional campaign or label, CSV or CSV and PDFs (zip, up to 500 tasks).
 * `POST /activity/approval-records` starts the background job; the dialog follows
 * `GET /exports/{id}` and lists the files still on offer (`GET /activity/approval-records`,
 * kept 7 days).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	FormField,
	SegmentedControl,
	Select,
	useToast,
} from '@editorialorbit/ui';
// DatePicker lives in the lazy `date` chunk, not the core (R100); importing it from the core
// left it undefined and the dialog never opened (TC-WF-038e).
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage, fieldErrors } from '../common/api';
import { useRuleChoices } from '../settings-brand-rules/disclosures/RuleDialog';
import { rangeErrors } from './model';

/**
 * Today and 30 days ago, `Y-m-d`.
 *
 * @return {{from: string, to: string}} Range.
 */
function lastMonth() {
	const to = new Date();
	const from = new Date( to.getTime() - 30 * 86400000 );
	const day = ( date ) => date.toISOString().slice( 0, 10 );
	return { from: day( from ), to: day( to ) };
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Function} props.api          REST client.
 */
export function ApprovalExportDialog( { open, onOpenChange, api } ) {
	const toast = useToast();
	const [ range, setRange ] = useState( lastMonth );
	const [ format, setFormat ] = useState( 'csv' );
	const [ campaign, setCampaign ] = useState( '' );
	const [ label, setLabel ] = useState( '' );
	const choices = useRuleChoices( api );
	const campaigns = choices.values.campaign || [];
	const labels = choices.fields
		.filter( ( field ) => field.value.startsWith( 'label:' ) )
		.flatMap( ( field ) =>
			( choices.values[ field.value ] || [] ).map( ( term ) => ( {
				value: `${ field.value.slice( 6 ) }:${ term.value }`,
				label: `${ field.label }: ${ term.label }`,
			} ) )
		);
	const [ files, setFiles ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );
	const [ failure, setFailure ] = useState( '' );

	const loadFiles = useCallback( async () => {
		try {
			setFiles( await api( '/activity/approval-records' ) );
		} catch ( error ) {
			setFiles( [] );
		}
	}, [ api ] );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setErrors( {} );
		setFailure( '' );
		loadFiles();
	}, [ open, api, loadFiles ] );

	const follow = useCallback(
		async ( id ) => {
			for ( let attempt = 0; attempt < 60; attempt++ ) {
				// eslint-disable-next-line no-await-in-loop
				await new Promise( ( resolve ) =>
					window.setTimeout( resolve, 2000 )
				);
				let row = null;
				try {
					// eslint-disable-next-line no-await-in-loop
					row = await api( `/exports/${ id }` );
				} catch ( error ) {
					return;
				}
				if ( row?.status !== 'queued' ) {
					loadFiles();
					toast.show(
						row?.status === 'done'
							? {
									variant: 'success',
									message: __(
										'Your approval records are ready on the Activity log.',
										'editorialorbit'
									),
							  }
							: {
									variant: 'error',
									message:
										row?.error ||
										__(
											'Couldn’t build the file.',
											'editorialorbit'
										),
							  }
					);
					return;
				}
			}
		},
		[ api, loadFiles, toast ]
	);

	const start = async () => {
		const local = rangeErrors( range.from, range.to );
		if ( Object.keys( local ).length ) {
			setErrors( local );
			return;
		}
		setFailure( '' );
		try {
			const { export_id: id } = await api( '/activity/approval-records', {
				method: 'POST',
				data: {
					from: range.from,
					to: range.to,
					format,
					campaign: campaign ? Number( campaign ) : undefined,
					label: label || undefined,
					include: [ 'checks', 'ai_use' ],
				},
			} );
			toast.show( {
				variant: 'info',
				message: __(
					'We’re building your file. It’ll be on this page in a few minutes.',
					'editorialorbit'
				),
			} );
			loadFiles();
			follow( id );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			} else {
				setFailure( errorMessage( error ) );
			}
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Export approval records', 'editorialorbit' ) }
			description={ __(
				'One row per decision for every task decided in these dates. Files stay here for 7 days.',
				'editorialorbit'
			) }
			size="md"
			primaryAction={ {
				label: __( 'Start export', 'editorialorbit' ),
				onAction: start,
			} }
		>
			<div className="eo-approval-export">
				{ failure && <Banner kind="error">{ failure }</Banner> }
				<FormField
					label={ __( 'Dates', 'editorialorbit' ) }
					error={ errors.from || errors.to }
				>
					<DatePicker
						mode="range"
						value={ { start: range.from, end: range.to } }
						onChange={ ( next ) =>
							setRange( {
								from: next?.start || '',
								to: next?.end || '',
							} )
						}
					/>
				</FormField>
				<FormField
					label={ __(
						'Only tasks in this campaign',
						'editorialorbit'
					) }
					optional
				>
					<Select
						value={ campaign }
						placeholder={ __( 'Any campaign', 'editorialorbit' ) }
						options={ [
							{
								value: '',
								label: __( 'Any campaign', 'editorialorbit' ),
							},
							...campaigns,
						] }
						onChange={ setCampaign }
					/>
				</FormField>
				<FormField
					label={ __(
						'Only tasks with this label',
						'editorialorbit'
					) }
					optional
					error={ errors.label }
				>
					<Select
						value={ label }
						placeholder={ __( 'Any label', 'editorialorbit' ) }
						options={ [
							{
								value: '',
								label: __( 'Any label', 'editorialorbit' ),
							},
							...labels,
						] }
						onChange={ setLabel }
					/>
				</FormField>
				<FormField
					label={ __( 'Format', 'editorialorbit' ) }
					help={ __(
						'The zip holds the CSV and one PDF per task, up to 500 tasks.',
						'editorialorbit'
					) }
				>
					<SegmentedControl
						label={ __( 'Format', 'editorialorbit' ) }
						value={ format }
						onChange={ setFormat }
						options={ [
							{
								value: 'csv',
								label: __( 'CSV', 'editorialorbit' ),
							},
							{
								value: 'pdf_zip',
								label: __(
									'CSV and PDFs (zip)',
									'editorialorbit'
								),
							},
						] }
					/>
				</FormField>
				{ files.length > 0 && (
					<section className="eo-approval-export__files">
						<h3>{ __( 'Your files', 'editorialorbit' ) }</h3>
						<ul>
							{ files.map( ( file ) => (
								<li key={ file.id }>
									<span>{ file.name }</span>
									{ file.download_url ? (
										<Button
											size="sm"
											variant="tertiary"
											render={
												// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
												<a href={ file.download_url } />
											}
										>
											{ __(
												'Download',
												'editorialorbit'
											) }
										</Button>
									) : (
										<span className="eo-approval-export__state">
											{ file.status === 'failed'
												? __(
														'Couldn’t build the file.',
														'editorialorbit'
												  )
												: __(
														'Building…',
														'editorialorbit'
												  ) }
										</span>
									) }
								</li>
							) ) }
						</ul>
					</section>
				) }
			</div>
		</Dialog>
	);
}
