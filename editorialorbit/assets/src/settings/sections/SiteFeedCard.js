/**
 * Settings › General › Site feed (settings-schema.md §7, M4-T11…T13; EO-FEED-001, EO-FEED-002,
 * EO-FEED-004): which post types the site's JSON Feed holds, the discovery link and whether
 * campaigns are included. Saved on its own through `GET|PUT /settings/feeds`, so the General
 * save bar stays as it is. Hidden when the Feeds module is off (the route answers an error).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	SettingsRow,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { useSettings } from '../context';
import { errorMessage, fieldErrors } from '../api';
import { asObject, eligibleTypes } from './steps-utils';
import { feedSettingsChanged, siteFeedUrl } from './site-feed-utils';

/**
 * The card.
 *
 * @return {import('react').ReactElement|null} Card, or nothing while Feeds is off.
 */
export function SiteFeedCard() {
	const { api, boot } = useSettings();
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ types, setTypes ] = useState( {} );
	const [ saving, setSaving ] = useState( false );

	const load = useCallback( async () => {
		try {
			const response = await api( '/settings/feeds' );
			setSaved( response.values || {} );
			setValues( response.values || {} );
		} catch {
			setSaved( false );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		let live = true;
		const root = String( boot?.restRoot || '' ).replace( /\/+$/, '' );
		apiFetch( {
			url: root.replace( /editorialorbit\/v1$/, 'wp/v2' ) + '/types',
			headers: boot?.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
		} )
			.catch( () => null )
			.then( ( data ) => live && setTypes( asObject( data ) ) );
		return () => {
			live = false;
		};
	}, [ boot ] );

	const rows = useMemo(
		() => eligibleTypes( types, values?.post_types || [] ),
		[ types, values ]
	);

	if ( ! saved || ! values ) {
		return null;
	}

	const set = ( key, value ) => {
		setValues( { ...values, [ key ]: value } );
		setErrors( {} );
	};

	const save = async () => {
		setSaving( true );
		try {
			const response = await api( '/settings/feeds', {
				method: 'PUT',
				data: { values },
			} );
			setSaved( response.values || values );
			setValues( response.values || values );
			toast.show( {
				variant: 'success',
				message: __( 'Site feed saved', 'editorialorbit' ),
			} );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			} else {
				toast.show( {
					variant: 'error',
					message: errorMessage( error ),
				} );
			}
		} finally {
			setSaving( false );
		}
	};

	const url = siteFeedUrl( boot?.restRoot );
	const dirty = feedSettingsChanged( values, saved );

	return (
		<Card
			as="section"
			title={ __( 'Site feed', 'editorialorbit' ) }
			headingLevel={ 2 }
			actions={
				dirty ? (
					<Button
						variant="secondary"
						size="sm"
						loading={ saving }
						onClick={ save }
					>
						{ __( 'Save site feed', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		>
			{ url && (
				<p className="eo-general__feed-url">
					{ sprintf(
						/* translators: %s: the site feed's address. */
						__( 'Your site’s feed is at %s', 'editorialorbit' ),
						url
					) }
				</p>
			) }
			<SettingsRow
				label={ __( 'Post types', 'editorialorbit' ) }
				help={ __(
					'Published posts of these types are in the feed.',
					'editorialorbit'
				) }
				error={ errors.post_types }
			>
				<CheckboxGroup
					label={ __( 'Post types', 'editorialorbit' ) }
					value={ values.post_types || [] }
					onChange={ ( value ) => set( 'post_types', value ) }
				>
					{ rows.map( ( row ) => (
						<Checkbox
							key={ row.slug }
							value={ row.slug }
							label={ row.label }
						/>
					) ) }
				</CheckboxGroup>
			</SettingsRow>
			<SettingsRow
				label={ __(
					'Show the feed link in your site’s head',
					'editorialorbit'
				) }
				help={ __(
					'Feed readers find the feed from any page.',
					'editorialorbit'
				) }
			>
				<Toggle
					label={
						values.discovery_link
							? __( 'On', 'editorialorbit' )
							: __( 'Off', 'editorialorbit' )
					}
					checked={ Boolean( values.discovery_link ) }
					onChange={ ( on ) => set( 'discovery_link', on ) }
				/>
			</SettingsRow>
			<SettingsRow
				label={ __(
					'Include campaigns (ID and name) in feeds',
					'editorialorbit'
				) }
				help={ __(
					'Lets readers filter by campaign. Campaign names can be internal. Default: off.',
					'editorialorbit'
				) }
			>
				<Toggle
					label={
						values.expose_campaigns
							? __( 'On', 'editorialorbit' )
							: __( 'Off', 'editorialorbit' )
					}
					checked={ Boolean( values.expose_campaigns ) }
					onChange={ ( on ) => set( 'expose_campaigns', on ) }
				/>
			</SettingsRow>
		</Card>
	);
}

export default SiteFeedCard;
