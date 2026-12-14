/**
 * Reports through EditorialOrbit Cloud (SCR-CLD-06, M8-T20, EO-CLD-029): connect Google at the
 * cloud, choose the GA4 property and Search Console site, see the last good day.
 *
 * Routes: `GET /cloud/reports?choices=1`, `PUT /cloud/reports`, `POST /cloud/reports/connect`,
 * `DELETE /cloud/reports` (rest-api.md §13c).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	DescriptionList,
	FormField,
	Select,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { formatDate } from './model';
import { reportsStatus, returnMessage } from './data-services';
import './data-services.scss';

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export default function ReportsCard( { api } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ choice, setChoice ] = useState( {} );

	const load = useCallback( async () => {
		try {
			const next = await api( '/cloud/reports?choices=1' );
			setData( next );
			setChoice( {
				ga4_property: next.google?.ga4_property || '',
				gsc_site: next.google?.gsc_site || '',
			} );
			setError( '' );
		} catch ( failed ) {
			setError( errorMessage( failed ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
		const params = new URLSearchParams( window.location.search );
		const message = returnMessage( params.get( 'eorb_cloud_reports' ) );
		if ( message ) {
			toast.show( message );
			params.delete( 'eorb_cloud_reports' );
			window.history.replaceState(
				null,
				'',
				`${ window.location.pathname }?${ params.toString() }${
					window.location.hash
				}`
			);
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once on open.
	}, [ load ] );

	const connect = async () => {
		setBusy( 'connect' );
		try {
			const { url } = await api( '/cloud/reports/connect', {
				method: 'POST',
			} );
			window.location.assign( url );
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
			setBusy( '' );
		}
	};

	const save = async () => {
		setBusy( 'save' );
		try {
			setData( {
				...( await api( '/cloud/reports', {
					method: 'PUT',
					data: {
						ga4_property: choice.ga4_property || null,
						gsc_site: choice.gsc_site || null,
					},
				} ) ),
				choices: data?.choices,
			} );
			toast.show( {
				message: __( 'Reports settings saved', 'editorialorbit' ),
				variant: 'success',
			} );
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
		setBusy( '' );
	};

	const disconnect = async () => {
		setBusy( 'disconnect' );
		try {
			setData( await api( '/cloud/reports', { method: 'DELETE' } ) );
		} catch ( failed ) {
			toast.show( { message: errorMessage( failed ), variant: 'error' } );
		}
		setBusy( '' );
	};

	const google = data?.google;
	const status = reportsStatus( google );
	const choices = data?.choices || { properties: [], sites: [] };

	return (
		<Card
			as="section"
			title={ __( 'Reports', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-cloud__card eo-cloud__reports"
			id="eo-cloud-reports"
			actions={
				data && (
					<Badge variant="result" tone={ status.tone }>
						{ status.text }
					</Badge>
				)
			}
		>
			<p className="eo-cloud__lead">
				{ __(
					'EditorialOrbit Cloud pulls Google Analytics and Search Console every day and rolls the numbers up per page. To use them, choose EditorialOrbit Cloud under Settings › Analytics › Where the numbers come from.',
					'editorialorbit'
				) }
			</p>
			{ error && (
				<Banner kind="error" dismissible={ false }>
					{ error }
				</Banner>
			) }
			{ ! data && ! error && <SkeletonText lines={ 3 } /> }
			{ google?.connected &&
				[ 'failing', 'revoked' ].includes( google.status ) && (
					<Banner kind="warning" dismissible={ false }>
						{ google.status === 'revoked'
							? __(
									'Google access was removed, so reports stopped updating. Connect Google again; the numbers you have stay.',
									'editorialorbit'
							  )
							: sprintf(
									/* translators: %s: date. */
									__(
										'Reports haven’t updated since %s. EditorialOrbit Cloud tries again every day.',
										'editorialorbit'
									),
									formatDate( google.last_good_date ) ||
										__( 'the start', 'editorialorbit' )
							  ) }
					</Banner>
				) }
			{ data && google?.connected && (
				<>
					<DescriptionList
						items={ [
							{
								term: __( 'Google account', 'editorialorbit' ),
								description: google.google_email || '—',
							},
							{
								term: __( 'Data up to', 'editorialorbit' ),
								description:
									formatDate( google.last_good_date ) ||
									__( 'Not pulled yet', 'editorialorbit' ),
							},
						] }
					/>
					<FormField
						label={ __(
							'Google Analytics property',
							'editorialorbit'
						) }
					>
						<Select
							value={ choice.ga4_property || '' }
							placeholder={ __(
								'Choose a property',
								'editorialorbit'
							) }
							onChange={ ( value ) =>
								setChoice( { ...choice, ga4_property: value } )
							}
							options={ ( choices.properties || [] ).map(
								( p ) => ( {
									value: p.id,
									label: p.name,
									description: p.account,
								} )
							) }
						/>
					</FormField>
					<FormField
						label={ __( 'Search Console site', 'editorialorbit' ) }
					>
						<Select
							value={ choice.gsc_site || '' }
							placeholder={ __(
								'Choose a site',
								'editorialorbit'
							) }
							onChange={ ( value ) =>
								setChoice( { ...choice, gsc_site: value } )
							}
							options={ ( choices.sites || [] ).map( ( s ) => ( {
								value: s.id,
								label: s.id,
							} ) ) }
						/>
					</FormField>
				</>
			) }
			{ data && (
				<div className="eo-cloud__actions">
					{ google?.connected && (
						<Button
							variant="primary"
							onClick={ save }
							loading={ busy === 'save' }
						>
							{ __( 'Save', 'editorialorbit' ) }
						</Button>
					) }
					<Button
						variant={ google?.connected ? 'secondary' : 'primary' }
						onClick={ connect }
						loading={ busy === 'connect' }
						disabled={ data.available === false }
					>
						{ google?.connected
							? __( 'Connect Google again', 'editorialorbit' )
							: __( 'Connect Google', 'editorialorbit' ) }
					</Button>
					{ google?.connected && (
						<Button
							variant="danger-secondary"
							onClick={ disconnect }
							loading={ busy === 'disconnect' }
						>
							{ __( 'Disconnect Google', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
		</Card>
	);
}
