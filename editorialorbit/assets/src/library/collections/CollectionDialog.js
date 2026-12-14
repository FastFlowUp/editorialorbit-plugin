/**
 * Add or edit a collection (SCR-LIB-02 form; EO-LIB-004, TC-LIB-004, TC-LIB-004b): name
 * (required), description and an optional campaign. Campaigns come from `GET /campaigns`;
 * without the campaigns module the field is left out.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Dialog,
	FormField,
	Input,
	Select,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../../common/api';
import { collectionBody, collectionErrors } from '../model';

/**
 * Active campaigns for the picker; null while loading, [] when there are none or no route.
 *
 * @param {Function} api  REST client.
 * @param {boolean}  open Dialog open.
 * @return {Array|null} Campaigns.
 */
function useCampaigns( api, open ) {
	const [ campaigns, setCampaigns ] = useState( null );
	useEffect( () => {
		if ( ! open || campaigns !== null ) {
			return undefined;
		}
		let live = true;
		api( '/campaigns', { query: { status: 'active', per_page: 500 } } )
			.then( ( rows ) => {
				if ( live ) {
					setCampaigns( Array.isArray( rows ) ? rows : [] );
				}
			} )
			.catch( () => live && setCampaigns( [] ) );
		return () => {
			live = false;
		};
	}, [ api, open, campaigns ] );
	return campaigns;
}

/**
 * @param {Object}      props
 * @param {boolean}     props.open         Shown.
 * @param {Function}    props.onOpenChange Open or close.
 * @param {Function}    props.api          REST client.
 * @param {Object|null} props.collection   The collection to edit, or null to add one.
 * @param {Function}    props.onSaved      Gets the saved collection.
 */
export function CollectionDialog( {
	open,
	onOpenChange,
	api,
	collection,
	onSaved,
} ) {
	const toast = useToast();
	const nameRef = useRef( null );
	const campaigns = useCampaigns( api, open );
	const [ input, setInput ] = useState( {
		name: '',
		description: '',
		campaign_id: '',
	} );
	const [ errors, setErrors ] = useState( {} );

	useEffect( () => {
		if ( open ) {
			setInput( {
				name: collection?.name || '',
				description: collection?.description || '',
				campaign_id: collection?.campaign_id
					? String( collection.campaign_id )
					: '',
			} );
			setErrors( {} );
		}
	}, [ open, collection ] );

	const set = ( key ) => ( value ) => {
		setInput( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => ( { ...current, [ key ]: undefined } ) );
	};

	const save = async () => {
		const problems = collectionErrors( input );
		if ( Object.keys( problems ).length ) {
			setErrors( problems );
			nameRef.current?.focus();
			// Keep the dialog open; the field shows the error.
			throw new Error( '' );
		}
		try {
			const saved = await api(
				collection ? `/collections/${ collection.id }` : '/collections',
				{
					method: collection ? 'PATCH' : 'POST',
					data: collectionBody( input ),
				}
			);
			toast.show( {
				variant: 'success',
				message: collection
					? __( 'Collection saved', 'editorialorbit' )
					: __( 'Collection created', 'editorialorbit' ),
			} );
			onSaved( saved );
		} catch ( failure ) {
			const fields = fieldErrors( failure );
			if ( fields ) {
				setErrors( fields );
				throw new Error( '' );
			}
			// The dialog shows the message above the fields.
			throw new Error( errorMessage( failure ) );
		}
	};

	const campaignOptions = [
		{ value: '', label: __( 'No campaign', 'editorialorbit' ) },
	].concat(
		( campaigns || [] ).map( ( campaign ) => ( {
			value: String( campaign.id ),
			label: campaign.title,
		} ) )
	);
	// Keep a linked campaign that isn't active any more.
	if (
		collection?.campaign &&
		! campaignOptions.some(
			( option ) => option.value === String( collection.campaign.id )
		)
	) {
		campaignOptions.push( {
			value: String( collection.campaign.id ),
			label: collection.campaign.title,
		} );
	}
	const showCampaigns =
		campaigns === null ||
		campaigns.length > 0 ||
		Boolean( collection?.campaign );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={
				collection
					? __( 'Edit collection', 'editorialorbit' )
					: __( 'Add collection', 'editorialorbit' )
			}
			size="md"
			initialFocus={ nameRef }
			primaryAction={ {
				label: collection
					? __( 'Save', 'editorialorbit' )
					: __( 'Add collection', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-library__form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					required
					error={ errors.name }
				>
					<Input
						ref={ nameRef }
						value={ input.name }
						maxLength={ 191 }
						invalid={ Boolean( errors.name ) }
						placeholder={ __(
							'Lumen 3.0 launch kit',
							'editorialorbit'
						) }
						onChange={ set( 'name' ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Description', 'editorialorbit' ) }
					optional
					help={ __(
						'Who it’s for and what’s inside.',
						'editorialorbit'
					) }
					error={ errors.description }
				>
					<Textarea
						value={ input.description }
						rows={ 3 }
						onChange={ set( 'description' ) }
					/>
				</FormField>
				{ showCampaigns && (
					<FormField
						label={ __( 'Campaign', 'editorialorbit' ) }
						optional
						error={ errors.campaign_id }
					>
						<Select
							value={ input.campaign_id }
							options={ campaignOptions }
							loading={ campaigns === null }
							onChange={ set( 'campaign_id' ) }
						/>
					</FormField>
				) }
			</div>
		</Dialog>
	);
}
