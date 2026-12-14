/**
 * Settings › General › Related posts and Updated date (settings-schema.md §7a, M9-T06;
 * EO-CORE-023, EO-CORE-024, R915): what readers see around an article. Saved on its own
 * through `GET|PUT /settings/articles`, so the General save bar stays as it is (like Site
 * feed, R490).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	Input,
	SegmentedControl,
	Select,
	SettingsRow,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { useSettings } from '../context';
import { errorMessage, fieldErrors } from '../api';
import { asObject, eligibleTypes } from './steps-utils';
import {
	articlesChanged,
	countOptions,
	thresholdOptions,
} from './articles-utils';

/**
 * On/off label of a Toggle.
 *
 * @param {boolean} on State.
 * @return {string} Label.
 */
const onOff = ( on ) =>
	on ? __( 'On', 'editorialorbit' ) : __( 'Off', 'editorialorbit' );

/**
 * Both cards.
 *
 * @return {import('react').ReactElement|null} Cards, or nothing until loaded.
 */
export function ArticlesCards() {
	const { api, boot } = useSettings();
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ types, setTypes ] = useState( {} );
	const [ saving, setSaving ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const response = await api( '/settings/articles' );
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
		() =>
			eligibleTypes( types, [
				...( values?.related_post_types || [] ),
				...( values?.updated_post_types || [] ),
			] ),
		[ types, values ]
	);

	if ( ! saved || ! values ) {
		return null;
	}

	const set = ( key, value ) => {
		setValues( { ...values, [ key ]: value } );
		setErrors( {} );
	};

	const save = async ( which ) => {
		setSaving( which );
		try {
			const response = await api( '/settings/articles', {
				method: 'PUT',
				data: { values },
			} );
			setSaved( response.values || values );
			setValues( response.values || values );
			toast.show( {
				variant: 'success',
				message:
					which === 'related'
						? __( 'Related posts saved', 'editorialorbit' )
						: __( 'Updated date saved', 'editorialorbit' ),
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
			setSaving( '' );
		}
	};

	const dirty = articlesChanged( values, saved );
	const saveButton = ( which, label ) =>
		dirty ? (
			<Button
				variant="secondary"
				size="sm"
				loading={ saving === which }
				disabled={ Boolean( saving ) && saving !== which }
				onClick={ () => save( which ) }
			>
				{ label }
			</Button>
		) : undefined;

	const typeChoices = ( key, label ) => (
		<CheckboxGroup
			label={ label }
			value={ values[ key ] || [] }
			onChange={ ( value ) => set( key, value ) }
		>
			{ rows.map( ( row ) => (
				<Checkbox
					key={ row.slug }
					value={ row.slug }
					label={ row.label }
				/>
			) ) }
		</CheckboxGroup>
	);

	return (
		<>
			<Card
				as="section"
				title={ __( 'Related posts', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-general__articles"
				actions={ saveButton(
					'related',
					__( 'Save related posts', 'editorialorbit' )
				) }
			>
				<p className="eo-general__lead">
					{ __(
						'Links to similar posts at the end of an article. Picks made on a task or post come first; the rest share categories and tags. Add the Related posts block or [eorb_related_posts] anywhere, or show them automatically below.',
						'editorialorbit'
					) }
				</p>
				<SettingsRow
					label={ __( 'Show after every article', 'editorialorbit' ) }
					help={ __(
						'Adds related posts after the text on the post types you choose. Off: they show only where you add the block or shortcode.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff( values.related_auto ) }
						checked={ Boolean( values.related_auto ) }
						onChange={ ( on ) => set( 'related_auto', on ) }
					/>
				</SettingsRow>
				{ values.related_auto && (
					<SettingsRow
						label={ __( 'On these post types', 'editorialorbit' ) }
						error={ errors.related_post_types }
					>
						{ typeChoices(
							'related_post_types',
							__(
								'Post types with related posts',
								'editorialorbit'
							)
						) }
					</SettingsRow>
				) }
				<SettingsRow
					label={ __( 'Heading', 'editorialorbit' ) }
					help={ __(
						'Leave empty for no heading; screen readers still hear “Related posts”.',
						'editorialorbit'
					) }
					error={ errors.related_heading }
				>
					<Input
						aria-label={ __( 'Heading', 'editorialorbit' ) }
						value={ values.related_heading || '' }
						maxLength={ 100 }
						invalid={ Boolean( errors.related_heading ) }
						onChange={ ( value ) =>
							set( 'related_heading', value )
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'How many', 'editorialorbit' ) }
					error={ errors.related_count }
				>
					<Select
						aria-label={ __( 'How many', 'editorialorbit' ) }
						value={ String( values.related_count || 3 ) }
						options={ countOptions() }
						onChange={ ( value ) =>
							set( 'related_count', Number( value ) )
						}
					/>
				</SettingsRow>
				<SettingsRow label={ __( 'Layout', 'editorialorbit' ) }>
					<SegmentedControl
						label={ __( 'Layout', 'editorialorbit' ) }
						value={ values.related_layout || 'grid' }
						options={ [
							{
								value: 'grid',
								label: __( 'Grid', 'editorialorbit' ),
							},
							{
								value: 'list',
								label: __( 'List', 'editorialorbit' ),
							},
						] }
						onChange={ ( value ) => set( 'related_layout', value ) }
					/>
				</SettingsRow>
				<SettingsRow label={ __( 'Show', 'editorialorbit' ) }>
					<div className="eo-general__checks">
						<Checkbox
							label={ __( 'Image', 'editorialorbit' ) }
							checked={ Boolean( values.related_show_image ) }
							onChange={ ( on ) =>
								set( 'related_show_image', Boolean( on ) )
							}
						/>
						<Checkbox
							label={ __( 'Date', 'editorialorbit' ) }
							checked={ Boolean( values.related_show_date ) }
							onChange={ ( on ) =>
								set( 'related_show_date', Boolean( on ) )
							}
						/>
						<Checkbox
							label={ __( 'Excerpt', 'editorialorbit' ) }
							checked={ Boolean( values.related_show_excerpt ) }
							onChange={ ( on ) =>
								set( 'related_show_excerpt', Boolean( on ) )
							}
						/>
					</div>
				</SettingsRow>
				<SettingsRow
					label={ __(
						'Prefer posts from the same campaign',
						'editorialorbit'
					) }
					help={ __(
						'Posts whose tasks share a campaign rank higher.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff( values.related_same_campaign ) }
						checked={ Boolean( values.related_same_campaign ) }
						onChange={ ( on ) =>
							set( 'related_same_campaign', on )
						}
					/>
				</SettingsRow>
			</Card>

			<Card
				as="section"
				title={ __( 'Updated date', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-general__articles"
				actions={ saveButton(
					'updated',
					__( 'Save updated date', 'editorialorbit' )
				) }
			>
				<p className="eo-general__lead">
					{ __(
						'Readers see “Updated” and a date only after someone turns on Meaningful update when publishing a change. Typo fixes don’t change it.',
						'editorialorbit'
					) }
				</p>
				<SettingsRow
					label={ __(
						'Show before every article',
						'editorialorbit'
					) }
					help={ __(
						'Adds “Updated” and the date before the text. Off: it shows only where you add the Updated date block or your theme shows it.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff( values.updated_auto ) }
						checked={ Boolean( values.updated_auto ) }
						onChange={ ( on ) => set( 'updated_auto', on ) }
					/>
				</SettingsRow>
				{ values.updated_auto && (
					<SettingsRow
						label={ __( 'On these post types', 'editorialorbit' ) }
						error={ errors.updated_post_types }
					>
						{ typeChoices(
							'updated_post_types',
							__(
								'Post types with the updated date',
								'editorialorbit'
							)
						) }
					</SettingsRow>
				) }
				<SettingsRow
					label={ __( 'Time after publishing', 'editorialorbit' ) }
					help={ __(
						'“Updated” shows only for changes at least this long after the publish date, so a fix on publishing day stays quiet.',
						'editorialorbit'
					) }
					error={ errors.updated_threshold_hours }
				>
					<Select
						aria-label={ __(
							'Time after publishing',
							'editorialorbit'
						) }
						value={ String( values.updated_threshold_hours ?? 24 ) }
						options={ thresholdOptions(
							values.updated_threshold_hours
						) }
						onChange={ ( value ) =>
							set( 'updated_threshold_hours', Number( value ) )
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Tell search engines', 'editorialorbit' ) }
					help={ __(
						'Uses this date as the modified date in your SEO plugin’s structured data (Yoast SEO or Rank Math), or adds a small one when you have neither.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff( values.updated_schema ) }
						checked={ Boolean( values.updated_schema ) }
						onChange={ ( on ) => set( 'updated_schema', on ) }
					/>
				</SettingsRow>
			</Card>
		</>
	);
}

export default ArticlesCards;
