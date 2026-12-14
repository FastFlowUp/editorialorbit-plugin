/**
 * ⋯ More › Approval record (SCR-WF-21; EO-WF-038, M3-T44): format, what to include, a preview
 * of the decisions, and Export (`GET /tasks/{id}/approval-record`).
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Checkbox,
	Dialog,
	FormField,
	SegmentedControl,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { decisionLine, includeOptions, recordUrl } from './model';
import { download } from './download';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.task         `{id, title}`.
 * @param {Function} props.api          REST client.
 * @param {Object}   props.boot         `{restRoot, restNonce}`.
 */
export function ApprovalRecordDialog( {
	open,
	onOpenChange,
	task,
	api,
	boot,
} ) {
	const toast = useToast();
	const [ format, setFormat ] = useState( 'pdf' );
	const [ parts, setParts ] = useState( [ 'comments', 'checks', 'ai_use' ] );
	const [ preview, setPreview ] = useState( null );
	const [ failure, setFailure ] = useState( '' );

	useEffect( () => {
		if ( ! open || ! task?.id ) {
			return;
		}
		setPreview( null );
		setFailure( '' );
		api( `/tasks/${ task.id }/approval-record?format=json` )
			.then( ( record ) => setPreview( record?.decisions || [] ) )
			.catch( ( error ) => {
				setPreview( [] );
				setFailure( errorMessage( error ) );
			} );
	}, [ open, task, api ] );

	const toggle = ( value, checked ) =>
		setParts( ( current ) =>
			checked
				? [ ...new Set( [ ...current, value ] ) ]
				: current.filter( ( part ) => part !== value )
		);

	const exportFile = async () => {
		setFailure( '' );
		try {
			await download(
				recordUrl(
					boot.restRoot,
					boot.restNonce,
					task.id,
					format,
					parts
				),
				`approval-record.${ format }`
			);
			onOpenChange( false );
			toast.show( {
				variant: 'success',
				message: __( 'Approval record downloaded.', 'editorialorbit' ),
			} );
		} catch ( error ) {
			setFailure(
				__( 'Couldn’t build the file. Try again.', 'editorialorbit' )
			);
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Approval record', 'editorialorbit' ) }
			description={ __(
				'Who approved which version, and when. Made from the Activity log, so it can’t be edited.',
				'editorialorbit'
			) }
			size="md"
			primaryAction={ {
				label: __( 'Export', 'editorialorbit' ),
				onAction: exportFile,
			} }
		>
			<div className="eo-approval-record">
				{ failure && <Banner kind="error">{ failure }</Banner> }
				<FormField label={ __( 'Format', 'editorialorbit' ) }>
					<SegmentedControl
						label={ __( 'Format', 'editorialorbit' ) }
						value={ format }
						onChange={ setFormat }
						options={ [
							{
								value: 'pdf',
								label: __( 'PDF', 'editorialorbit' ),
							},
							{
								value: 'csv',
								label: __( 'CSV', 'editorialorbit' ),
							},
						] }
					/>
				</FormField>
				<fieldset className="eo-approval-record__include">
					<legend>{ __( 'Include', 'editorialorbit' ) }</legend>
					<Checkbox
						label={ __(
							'Steps and decisions (always)',
							'editorialorbit'
						) }
						checked
						disabled
					/>
					{ includeOptions().map( ( option ) => (
						<Checkbox
							key={ option.value }
							label={ option.label }
							checked={ parts.includes( option.value ) }
							onChange={ ( checked ) =>
								toggle( option.value, checked )
							}
						/>
					) ) }
				</fieldset>
				<section
					className="eo-approval-record__preview"
					aria-live="polite"
				>
					<h3>{ __( 'In this record', 'editorialorbit' ) }</h3>
					{ preview === null && <SkeletonText lines={ 3 } /> }
					{ preview !== null && preview.length === 0 && (
						<p>
							{ __(
								'Nothing has been approved on this task yet.',
								'editorialorbit'
							) }
						</p>
					) }
					{ preview !== null && preview.length > 0 && (
						<ul>
							{ preview.map( ( decision, index ) => (
								<li key={ index }>
									{ decisionLine( decision ) }
								</li>
							) ) }
						</ul>
					) }
				</section>
			</div>
		</Dialog>
	);
}
