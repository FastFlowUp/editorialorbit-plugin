/**
 * Report filters (EO-ANA-022, SCR-ANA-03 "Filters"): campaign (with sub-campaigns), author,
 * post type, workflow, categories, tags, publish dates, word count and AI-assisted (EO-AI-015).
 * The same filters apply to every Reports tab and are kept with a saved view.
 */
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Combobox,
	Drawer,
	FormField,
	Input,
	Toggle,
} from '@editorialorbit/ui';
import { useAllCampaigns } from '../common/parts';

/**
 * Options for a list of `{id, name}` items.
 *
 * @param {Array} items Items.
 * @return {Array<{value: string, label: string}>} Options.
 */
const options = ( items = [] ) =>
	items.map( ( item ) => ( {
		value: String( item.id ?? item.slug ),
		label: item.name ?? item.label ?? item.title,
	} ) );

/**
 * IDs from a Combobox value.
 *
 * @param {string|string[]} value Value.
 * @return {number[]} IDs.
 */
const ids = ( value ) =>
	( Array.isArray( value ) ? value : [ value ] )
		.filter( Boolean )
		.map( Number );

/**
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {boolean}  props.open    Whether it shows.
 * @param {Object}   props.filters Current filters.
 * @param {Function} props.onApply Called with the new filters.
 * @param {Function} props.onClose Close.
 */
export function FiltersDrawer( { api, open, filters, onApply, onClose } ) {
	const [ draft, setDraft ] = useState( filters || {} );
	const [ lists, setLists ] = useState( {
		users: [],
		post_types: [],
		workflows: [],
		categories: [],
		tags: [],
	} );
	const campaigns = useAllCampaigns( api );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setDraft( filters || {} );
		api( '/tasks/filters' )
			.then( ( data ) =>
				setLists( ( current ) => ( { ...current, ...data } ) )
			)
			.catch( () => {} );
		apiFetch( { path: '/wp/v2/tags?per_page=100&_fields=id,name' } )
			.then( ( tags ) =>
				setLists( ( current ) => ( { ...current, tags } ) )
			)
			.catch( () => {} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- refresh when opened.
	}, [ open ] );

	const set = ( key, value ) => setDraft( { ...draft, [ key ]: value } );
	const many = ( key, value ) => set( key, ids( value ) );
	const text = ( key ) => ( value ) => {
		if ( ! /^\d*$/.test( value ) ) {
			return;
		}
		set( key, value === '' ? undefined : Number( value ) );
	};

	return (
		<Drawer
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Filters', 'editorialorbit' ) }
			size="md"
			toolbar={
				<span className="eo-reports__actions">
					<Button
						variant="primary"
						onClick={ () => onApply( draft ) }
					>
						{ __( 'Apply filters', 'editorialorbit' ) }
					</Button>
					<Button variant="ghost" onClick={ () => onApply( {} ) }>
						{ __( 'Clear all', 'editorialorbit' ) }
					</Button>
				</span>
			}
		>
			<div className="eo-reports__filters">
				<FormField label={ __( 'Campaign', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ ( draft.campaign || [] ).map( String ) }
						onChange={ ( value ) => many( 'campaign', value ) }
						options={ campaigns.map( ( item ) => ( {
							value: String( item.id ),
							label: item.title,
						} ) ) }
						placeholder={ __( 'Any campaign', 'editorialorbit' ) }
					/>
				</FormField>
				<Toggle
					size="sm"
					checked={ draft.include_sub_campaigns !== false }
					onChange={ ( on ) => set( 'include_sub_campaigns', on ) }
					label={ __( 'Include sub-campaigns', 'editorialorbit' ) }
				/>
				<FormField label={ __( 'Author', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ ( draft.author || [] ).map( String ) }
						onChange={ ( value ) => many( 'author', value ) }
						options={ options( lists.users ) }
						placeholder={ __( 'Anyone', 'editorialorbit' ) }
					/>
				</FormField>
				<FormField label={ __( 'Post type', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ draft.post_type || [] }
						onChange={ ( value ) =>
							set(
								'post_type',
								Array.isArray( value ) ? value : [ value ]
							)
						}
						options={ ( lists.post_types || [] ).map(
							( type ) => ( {
								value: type.slug,
								label: type.label,
							} )
						) }
						placeholder={ __( 'Any type', 'editorialorbit' ) }
					/>
				</FormField>
				{ lists.workflows?.length > 0 && (
					<FormField label={ __( 'Workflow', 'editorialorbit' ) }>
						<Combobox
							multiple
							value={ ( draft.workflow || [] ).map( String ) }
							onChange={ ( value ) => many( 'workflow', value ) }
							options={ options( lists.workflows ) }
							placeholder={ __(
								'Any workflow',
								'editorialorbit'
							) }
						/>
					</FormField>
				) }
				<FormField label={ __( 'Categories', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ ( draft.category || [] ).map( String ) }
						onChange={ ( value ) => many( 'category', value ) }
						options={ options( lists.categories ) }
						placeholder={ __( 'Any category', 'editorialorbit' ) }
					/>
				</FormField>
				<FormField label={ __( 'Tags', 'editorialorbit' ) }>
					<Combobox
						multiple
						value={ ( draft.tag || [] ).map( String ) }
						onChange={ ( value ) => many( 'tag', value ) }
						options={ options( lists.tags ) }
						placeholder={ __( 'Any tag', 'editorialorbit' ) }
					/>
				</FormField>
				{ lists.ai_assisted && (
					<FormField label={ __( 'AI-assisted', 'editorialorbit' ) }>
						<Combobox
							value={ draft.ai_assisted || '' }
							onChange={ ( value ) =>
								set(
									'ai_assisted',
									value === 'yes' || value === 'no'
										? value
										: undefined
								)
							}
							options={ [
								{
									value: '',
									label: __( 'Either', 'editorialorbit' ),
								},
								{
									value: 'yes',
									label: __( 'Yes', 'editorialorbit' ),
								},
								{
									value: 'no',
									label: __( 'No', 'editorialorbit' ),
								},
							] }
						/>
					</FormField>
				) }
				<div className="eo-reports__filters-pair">
					<FormField
						label={ __( 'Published from', 'editorialorbit' ) }
					>
						<input
							type="date"
							className="eo-reports__date"
							value={ draft.published_from || '' }
							onChange={ ( event ) =>
								set(
									'published_from',
									event.target.value || undefined
								)
							}
						/>
					</FormField>
					<FormField label={ __( 'Published to', 'editorialorbit' ) }>
						<input
							type="date"
							className="eo-reports__date"
							value={ draft.published_to || '' }
							onChange={ ( event ) =>
								set(
									'published_to',
									event.target.value || undefined
								)
							}
						/>
					</FormField>
				</div>
				<div className="eo-reports__filters-pair">
					<FormField
						label={ __( 'Words, at least', 'editorialorbit' ) }
						help={ __(
							'Counted when the content was last saved.',
							'editorialorbit'
						) }
					>
						<Input
							inputMode="numeric"
							value={
								draft.word_count_min === undefined
									? ''
									: String( draft.word_count_min )
							}
							onChange={ text( 'word_count_min' ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Words, at most', 'editorialorbit' ) }
					>
						<Input
							inputMode="numeric"
							value={
								draft.word_count_max === undefined
									? ''
									: String( draft.word_count_max )
							}
							onChange={ text( 'word_count_max' ) }
						/>
					</FormField>
				</div>
			</div>
		</Drawer>
	);
}
