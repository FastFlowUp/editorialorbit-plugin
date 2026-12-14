/**
 * Defaults for new sites (M2-T46, EO-SET-013): what a site starts with when it's added. Each
 * site can change its own on its settings page. Saved through `PUT /settings/sites`.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, FormField, Select, useToast } from '@editorialorbit/ui';

const STATUS = () => [
	{
		value: 'publish',
		label: __( 'Publish at the task’s scheduled time', 'editorialorbit' ),
	},
	{
		value: 'draft',
		label: __( 'Save as a draft there', 'editorialorbit' ),
	},
	{
		value: 'pending',
		label: __( 'Save as pending review there', 'editorialorbit' ),
	},
];
const MEDIA = () => [
	{
		value: 'sideload',
		label: __( 'Copy images to the site', 'editorialorbit' ),
	},
	{
		value: 'link',
		label: __( 'Use images from this site’s address', 'editorialorbit' ),
	},
];
const CANONICAL = () => [
	{
		value: 'self',
		label: __( 'This site’s own address', 'editorialorbit' ),
	},
	{
		value: 'master',
		label: __( 'The main site’s address', 'editorialorbit' ),
	},
	{ value: 'custom', label: __( 'Set on each task', 'editorialorbit' ) },
];

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export function DefaultsCard( { api } ) {
	const toast = useToast();
	const [ values, setValues ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		api( '/settings/sites' )
			.then( ( answer ) => setValues( answer?.values?.defaults || null ) )
			.catch( () => setValues( null ) );
	}, [ api ] );

	if ( ! values ) {
		return null;
	}

	const field = ( key, label, options ) => (
		<FormField label={ label }>
			<Select
				value={ values[ key ] }
				options={ options }
				onChange={ ( next ) =>
					setValues( { ...values, [ key ]: next } )
				}
			/>
		</FormField>
	);

	const save = async () => {
		setBusy( true );
		try {
			await api( '/settings/sites', {
				method: 'PUT',
				data: { values: { defaults: values } },
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
		} catch ( failed ) {
			toast.show( {
				variant: 'error',
				message:
					failed?.message ||
					__( 'That didn’t save. Try again.', 'editorialorbit' ),
			} );
		}
		setBusy( false );
	};

	return (
		<Card
			as="section"
			className="eo-sites__defaults"
			title={ __( 'Defaults for new sites', 'editorialorbit' ) }
		>
			<p className="eo-sites__hint">
				{ __(
					'A site you add starts with these. Each site can change its own.',
					'editorialorbit'
				) }
			</p>
			{ field(
				'default_status',
				__( 'When a task is approved', 'editorialorbit' ),
				STATUS()
			) }
			{ field( 'media_mode', __( 'Images', 'editorialorbit' ), MEDIA() ) }
			{ field(
				'canonical',
				__( 'Original page address', 'editorialorbit' ),
				CANONICAL()
			) }
			<div className="eo-sites__defaults-actions">
				<Button variant="secondary" onClick={ save } disabled={ busy }>
					{ __( 'Save defaults', 'editorialorbit' ) }
				</Button>
			</div>
		</Card>
	);
}
