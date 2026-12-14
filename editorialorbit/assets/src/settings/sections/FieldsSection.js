/**
 * Settings › Fields & labels (SCR-SET-03; EO-SET-006, EO-LIB-003; M1-T20): the label
 * fields, each a taxonomy (`eorb_lbl_<slug>`, or an existing one used as it is).
 * Its custom fields join the same list (EO-SET-007, M1-T21) through
 * `editorialOrbit.settings.registerCustomFields()` (see ../slots.js).
 *
 * Each change saves on its own dialog (`POST|PATCH|DELETE /label-types`), so this
 * section has no save bar. Choices are the taxonomy's terms, kept through the
 * `wp/v2/<rest_base>` term routes. Deleting a field keeps its choices.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	useCallback,
	useEffect,
	useMemo,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	Dialog,
	EmptyState,
	FormField,
	Input,
	Menu,
	MenuButton,
	RadioGroup,
	Select,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { useSettings } from '../context';
import { errorMessage, fieldErrors } from '../api';
import { customFieldsSlot } from '../slots';
import {
	categoriesLabelType,
	choicesDiff,
	choicesSummary,
	keyFromName,
	mappableOptions,
	matchesSearch,
	objectTypeOptions,
	offersCategories,
	placesSummary,
	typeWord,
	validateField,
	withQuery,
	wpRoot,
} from './fields-utils';
import './fields.scss';

/**
 * A fetcher for `wp/v2`, next to the plugin's own routes.
 *
 * @param {Object} boot Boot data.
 * @return {Function} `( path, {method, data, query, parse} ) => Promise`.
 */
function createWpApi( boot ) {
	const root = wpRoot( boot.restRoot );
	return ( path, { method = 'GET', data, query = {}, parse = true } = {} ) =>
		apiFetch( {
			url: withQuery( root + path, query ),
			method,
			data,
			parse,
			headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
		} );
}

/**
 * A field's choices: the first 100 terms and the total.
 *
 * @param {Function} wp   wp/v2 fetcher.
 * @param {Object}   type Label type.
 * @return {Promise<{terms: Array<{id: number, name: string, count: number}>, total: number}>} Choices.
 */
async function loadChoices( wp, type ) {
	if ( ! type.rest_base ) {
		return { terms: [], total: 0 };
	}
	try {
		const response = await wp( `/${ type.rest_base }`, {
			query: {
				per_page: '100',
				orderby: 'name',
				_fields: 'id,name,count',
			},
			parse: false,
		} );
		const terms = await response.json();
		const list = Array.isArray( terms ) ? terms : [];
		const total = parseInt(
			response.headers?.get?.( 'X-WP-Total' ) || '',
			10
		);
		return {
			terms: list,
			total: Number.isNaN( total ) ? list.length : total,
		};
	} catch ( error ) {
		return { terms: [], total: 0 };
	}
}

/**
 * Choices as removable tags plus an input. FormField passes its id and ARIA props on.
 *
 * @param {Object}   props
 * @param {Array}    props.value    `{id?, name, count?}` list.
 * @param {Function} props.onChange `( list ) => void`.
 */
function ChoicesField( { value, onChange, ...field } ) {
	const [ draft, setDraft ] = useState( '' );
	const [ problem, setProblem ] = useState( '' );

	const add = () => {
		const name = draft.trim();
		if ( ! name ) {
			return;
		}
		if ( name.length > 200 ) {
			setProblem(
				__( 'Keep each choice to 200 characters.', 'editorialorbit' )
			);
			return;
		}
		setProblem( '' );
		setDraft( '' );
		if (
			! value.some(
				( item ) => item.name.toLowerCase() === name.toLowerCase()
			)
		) {
			onChange( [ ...value, { name } ] );
		}
	};

	return (
		<div className="eo-fields__choices">
			{ value.length > 0 && (
				<ul className="eo-fields__tags">
					{ value.map( ( item ) => (
						<li key={ item.id || `new-${ item.name }` }>
							<Badge
								variant="tag"
								count={ item.count || undefined }
								onRemove={ () =>
									onChange(
										value.filter(
											( other ) => other !== item
										)
									)
								}
							>
								{ item.name }
							</Badge>
						</li>
					) ) }
				</ul>
			) }
			<div className="eo-fields__choices-add">
				<Input
					{ ...field }
					value={ draft }
					onChange={ ( text ) => {
						setDraft( text );
						setProblem( '' );
					} }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							// Enter adds the choice; it must not also save the dialog.
							event.preventDefault();
							event.stopPropagation();
							add();
						}
					} }
					invalid={ Boolean( problem ) || field[ 'aria-invalid' ] }
					placeholder={ __(
						'For example, How-to',
						'editorialorbit'
					) }
				/>
				<Button variant="secondary" onClick={ add }>
					{ __( 'Add', 'editorialorbit' ) }
				</Button>
			</div>
			{ problem && (
				<p className="eo-fields__field-error" role="alert">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * Add or change a label field.
 *
 * @param {Object}        props
 * @param {Object|null}   props.type       The field, or null to add one.
 * @param {Array}         props.terms      Its choices when the dialog opened.
 * @param {Array<Object>} props.types      Every field.
 * @param {Array<Object>} props.places     objectTypeOptions().
 * @param {Array<Object>} props.mappable   mappableOptions().
 * @param {Object}        props.taxonomies `wp/v2/taxonomies` (names of mapped lists).
 * @param {Function}      props.wp         wp/v2 fetcher.
 * @param {Function}      props.onClose    Close.
 * @param {Function}      props.onSaved    `( type, failed ) => void`.
 */
function FieldDialog( {
	type,
	terms,
	types,
	places,
	mappable,
	taxonomies,
	wp,
	onClose,
	onSaved,
} ) {
	const { api } = useSettings();
	const creating = ! type;
	const [ draft, setDraft ] = useState( () =>
		type
			? {
					name: type.name,
					slug: type.slug,
					helper_text: type.helper_text || '',
					single_value: Boolean( type.single_value ),
					required: Boolean( type.required ),
					required_at_upload: Boolean( type.required_at_upload ),
					show_by_default: Boolean( type.show_by_default ),
					include_in_feeds: Boolean( type.include_in_feeds ),
					object_types: type.object_types || [],
					mapping: Boolean( type.is_mapped ),
					map_taxonomy: type.is_mapped ? type.taxonomy : '',
			  }
			: {
					name: '',
					slug: '',
					helper_text: '',
					single_value: false,
					required: false,
					required_at_upload: false,
					show_by_default: false,
					include_in_feeds: false,
					object_types: places.some(
						( place ) => place.value === 'post'
					)
						? [ 'post', 'task' ]
						: [ 'task' ],
					mapping: false,
					map_taxonomy: '',
			  }
	);
	const [ choices, setChoices ] = useState( () =>
		terms.map( ( term ) => ( { ...term } ) )
	);
	const [ keyTouched, setKeyTouched ] = useState( ! creating );
	const [ errors, setErrors ] = useState( {} );

	const change = ( patch ) => {
		setDraft( ( current ) => ( { ...current, ...patch } ) );
		setErrors( ( current ) => {
			const next = { ...current };
			Object.keys( patch ).forEach( ( key ) => delete next[ key ] );
			return next;
		} );
	};

	const { remove } = choicesDiff( terms, choices );
	const removedInUse = remove.filter( ( term ) => term.count > 0 );
	const mappedName =
		type?.is_mapped &&
		( taxonomies?.[ type.taxonomy ]?.name || type.taxonomy );

	const save = async () => {
		const found = validateField( draft, types, creating );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Fix the marked fields to continue.', 'editorialorbit' )
			);
		}

		const body = {
			name: draft.name.trim(),
			helper_text: draft.helper_text.trim(),
			single_value: draft.single_value,
			required: draft.required,
			required_at_upload:
				draft.object_types.includes( 'attachment' ) &&
				draft.required_at_upload,
			show_by_default: draft.show_by_default,
			include_in_feeds: draft.include_in_feeds,
			object_types: draft.object_types,
		};
		if ( creating ) {
			body.slug = draft.slug;
			if ( draft.mapping ) {
				body.map_taxonomy = draft.map_taxonomy;
			}
		}

		let saved;
		try {
			saved = creating
				? await api( '/label-types', { method: 'POST', data: body } )
				: await api( `/label-types/${ type.id }`, {
						method: 'PATCH',
						data: body,
				  } );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			}
			throw new Error(
				fields
					? __(
							'Fix the marked fields to continue.',
							'editorialorbit'
					  )
					: errorMessage( error )
			);
		}

		// The field is saved; choices that fail are reported, not retried.
		const diff = choicesDiff( terms, choices );
		const failed = [];
		for ( const name of diff.add ) {
			try {
				await wp( `/${ saved.rest_base }`, {
					method: 'POST',
					data: { name },
				} );
			} catch ( error ) {
				failed.push( name );
			}
		}
		for ( const term of diff.remove ) {
			try {
				await wp( `/${ saved.rest_base }/${ term.id }`, {
					method: 'DELETE',
					query: { force: 'true' },
				} );
			} catch ( error ) {
				failed.push( term.name );
			}
		}
		onSaved( saved, failed );
	};

	const attachment = draft.object_types.includes( 'attachment' );

	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				creating
					? __( 'Add field', 'editorialorbit' )
					: sprintf(
							/* translators: %s: field name, e.g. "Audience". */
							__( 'Change “%s”', 'editorialorbit' ),
							type.name
					  )
			}
			size="lg"
			primaryAction={ {
				label: creating
					? __( 'Add field', 'editorialorbit' )
					: __( 'Save field', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-fields__form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ __(
						'What people see on the task, for example Audience or Content pillar.',
						'editorialorbit'
					) }
					error={ errors.name }
					required
				>
					<Input
						value={ draft.name }
						maxLength={ 100 }
						width="full"
						onChange={ ( text ) =>
							change(
								creating && ! keyTouched
									? { name: text, slug: keyFromName( text ) }
									: { name: text }
							)
						}
					/>
				</FormField>

				<FormField
					label={ __( 'Key', 'editorialorbit' ) }
					help={
						creating
							? __(
									'Up to 23 lower-case letters, numbers or underscores. Exports and plugins use it. It can’t change later.',
									'editorialorbit'
							  )
							: __(
									'Exports and plugins use it. It can’t change.',
									'editorialorbit'
							  )
					}
					error={ errors.slug }
					required={ creating }
				>
					<Input
						variant={ creating ? 'mono' : 'readonly' }
						value={ draft.slug }
						maxLength={ 23 }
						readOnly={ ! creating }
						onChange={ ( text ) => {
							setKeyTouched( true );
							change( { slug: text.trim().toLowerCase() } );
						} }
					/>
				</FormField>

				<FormField
					label={ __( 'Helper text', 'editorialorbit' ) }
					help={ __(
						'One sentence under the field on the task. Optional.',
						'editorialorbit'
					) }
					error={ errors.helper_text }
					counter={ {
						value: draft.helper_text.length,
						max: 255,
					} }
				>
					<Input
						value={ draft.helper_text }
						maxLength={ 255 }
						width="full"
						onChange={ ( text ) => change( { helper_text: text } ) }
					/>
				</FormField>

				<FormField
					label={ __( 'People can pick', 'editorialorbit' ) }
					layout="group"
				>
					<RadioGroup
						variant="inline"
						value={ draft.single_value ? 'one' : 'several' }
						onChange={ ( value ) =>
							change( { single_value: value === 'one' } )
						}
						options={ [
							{
								value: 'one',
								label: __( 'One choice', 'editorialorbit' ),
							},
							{
								value: 'several',
								label: __(
									'Several choices',
									'editorialorbit'
								),
							},
						] }
					/>
				</FormField>

				{ creating && (
					<FormField
						label={ __(
							'Use labels this site already has',
							'editorialorbit'
						) }
						help={ __(
							'For example Categories or Tags. They are used as they are; nothing is copied.',
							'editorialorbit'
						) }
						error={ errors.map_taxonomy }
						layout="group"
					>
						<div className="eo-fields__mapping">
							<Toggle
								label={
									draft.mapping
										? __( 'On', 'editorialorbit' )
										: __( 'Off', 'editorialorbit' )
								}
								checked={ draft.mapping }
								disabled={ ! mappable.length }
								onChange={ ( on ) =>
									change( {
										mapping: on,
										map_taxonomy: on
											? draft.map_taxonomy ||
											  mappable[ 0 ]?.value ||
											  ''
											: '',
									} )
								}
							/>
							{ draft.mapping && (
								<Select
									aria-label={ __(
										'Labels to use',
										'editorialorbit'
									) }
									options={ mappable }
									value={ draft.map_taxonomy }
									onChange={ ( value ) =>
										change( { map_taxonomy: value } )
									}
								/>
							) }
						</div>
					</FormField>
				) }
				{ mappedName && (
					<p className="eo-fields__note">
						{ sprintf(
							/* translators: %s: existing label list, e.g. "Categories". */
							__(
								'Uses the site’s %s as they are.',
								'editorialorbit'
							),
							mappedName
						) }
					</p>
				) }

				{ ! ( creating && draft.mapping ) && (
					<FormField
						label={ __( 'Choices', 'editorialorbit' ) }
						help={ __(
							'People pick from these. Press Enter to add each one.',
							'editorialorbit'
						) }
					>
						<ChoicesField
							value={ choices }
							onChange={ setChoices }
						/>
					</FormField>
				) }
				{ removedInUse.length > 0 && (
					<Banner kind="warning">
						{ sprintf(
							/* translators: %s: comma-separated choices. */
							_n(
								'Removing %s takes it off the posts and tasks that use it.',
								'Removing %s takes them off the posts and tasks that use them.',
								removedInUse.length,
								'editorialorbit'
							),
							removedInUse
								.map( ( term ) => `“${ term.name }”` )
								.join( ', ' )
						) }
					</Banner>
				) }

				<CheckboxGroup
					label={ __( 'Use it on', 'editorialorbit' ) }
					value={ draft.object_types }
					onChange={ ( value ) => change( { object_types: value } ) }
				>
					{ places.map( ( place ) => (
						<Checkbox
							key={ place.value }
							value={ place.value }
							label={ place.label }
						/>
					) ) }
				</CheckboxGroup>
				{ errors.object_types && (
					<p className="eo-fields__field-error" role="alert">
						{ errors.object_types }
					</p>
				) }

				<div className="eo-fields__flags">
					<Checkbox
						label={ __( 'Needed before review', 'editorialorbit' ) }
						description={ __(
							'A task can’t be submitted for review until it has a choice.',
							'editorialorbit'
						) }
						checked={ draft.required }
						onChange={ ( on ) => change( { required: on } ) }
					/>
					<Checkbox
						label={ __( 'Show by default', 'editorialorbit' ) }
						description={ __(
							'Always show it on a task’s Details tab, even when empty. Otherwise it waits under “Add field” until someone picks a choice.',
							'editorialorbit'
						) }
						checked={ draft.show_by_default }
						onChange={ ( on ) => change( { show_by_default: on } ) }
					/>
					<Checkbox
						label={ __( 'Include in feeds', 'editorialorbit' ) }
						description={ __(
							'Feeds carry each post’s choices as extra data for apps and partner sites.',
							'editorialorbit'
						) }
						checked={ draft.include_in_feeds }
						onChange={ ( on ) =>
							change( { include_in_feeds: on } )
						}
					/>
					{ attachment && (
						<Checkbox
							label={ __(
								'Needed when a file is uploaded',
								'editorialorbit'
							) }
							description={ __(
								'People pick a choice before a file is added to Media.',
								'editorialorbit'
							) }
							checked={ draft.required_at_upload }
							onChange={ ( on ) =>
								change( { required_at_upload: on } )
							}
						/>
					) }
				</div>
			</div>
		</Dialog>
	);
}

/**
 * Delete a field; its choices stay.
 *
 * @param {Object}   props
 * @param {Object}   props.type      The field.
 * @param {Function} props.onClose   Close.
 * @param {Function} props.onDeleted `( type, kept ) => void`.
 */
function DeleteFieldDialog( { type, onClose, onDeleted } ) {
	const { api } = useSettings();
	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ sprintf(
				/* translators: %s: field name, e.g. "Audience". */
				__( 'Delete “%s”?', 'editorialorbit' ),
				type.name
			) }
			description={ __(
				'It stops showing on tasks, in the editor and in filters. Its choices stay on the site, so posts keep them.',
				'editorialorbit'
			) }
			size="sm"
			primaryAction={ {
				tone: 'danger',
				label: __(
					'Delete field (choices are kept)',
					'editorialorbit'
				),
				onAction: async () => {
					try {
						const response = await api(
							`/label-types/${ type.id }`,
							{ method: 'DELETE' }
						);
						onDeleted( type, Number( response?.terms_kept || 0 ) );
					} catch ( error ) {
						throw new Error( errorMessage( error ) );
					}
				},
			} }
		/>
	);
}

/**
 * The section.
 */
export default function FieldsSection() {
	const { boot, api } = useSettings();
	const toast = useToast();
	useSyncExternalStore(
		customFieldsSlot.subscribe,
		customFieldsSlot.getVersion
	);
	const custom = customFieldsSlot.get();
	const wp = useMemo( () => createWpApi( boot ), [ boot ] );
	const [ state, setState ] = useState( {
		status: 'loading',
		types: [],
		fields: [],
		choices: {},
		postTypes: {},
		taxonomies: {},
		loadError: '',
	} );
	const [ search, setSearch ] = useState( '' );
	const [ addingCategories, setAddingCategories ] = useState( false );
	const [ editing, setEditing ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );

	// After a save the list refreshes in place, without skeletons.
	const load = useCallback(
		async ( quiet = false ) => {
			if ( quiet !== true ) {
				setState( ( current ) => ( {
					...current,
					status: 'loading',
				} ) );
			}
			try {
				const [ types, postTypes, taxonomies, fields ] =
					await Promise.all( [
						api( '/label-types' ),
						wp( '/types', { query: { context: 'edit' } } ).catch(
							() => ( {} )
						),
						wp( '/taxonomies', {
							query: { context: 'edit' },
						} ).catch( () => ( {} ) ),
						custom
							? custom.load( api, boot )
							: Promise.resolve( [] ),
					] );
				const list = Array.isArray( types ) ? types : [];
				const choices = Object.fromEntries(
					await Promise.all(
						list.map( async ( type ) => [
							type.id,
							await loadChoices( wp, type ),
						] )
					)
				);
				setState( {
					status: 'ready',
					types: list,
					fields: Array.isArray( fields ) ? fields : [],
					choices,
					postTypes: postTypes || {},
					taxonomies: taxonomies || {},
					loadError: '',
				} );
			} catch ( error ) {
				setState( ( current ) => ( {
					...current,
					status: 'error',
					loadError: errorMessage( error ),
				} ) );
			}
		},
		[ api, wp, custom, boot ]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	const places = useMemo(
		() => objectTypeOptions( state.postTypes ),
		[ state.postTypes ]
	);
	const mappable = useMemo(
		() => mappableOptions( state.taxonomies, state.types ),
		[ state.taxonomies, state.types ]
	);

	const namesOf = useCallback(
		( id ) =>
			( state.choices[ id ]?.terms || [] ).map( ( term ) => term.name ),
		[ state.choices ]
	);

	// Label fields first, then the custom fields; each row knows its kind.
	const rows = [
		...state.types
			.filter( ( type ) =>
				matchesSearch( type, namesOf( type.id ), search )
			)
			.map( ( type ) => ( {
				kind: 'label',
				key: `label-${ type.id }`,
				type,
			} ) ),
		...( custom
			? state.fields
					.map( ( field ) => ( {
						kind: 'custom',
						key: `field-${ field.id }`,
						field,
						text: custom.describe( field, { places } ),
					} ) )
					.filter( ( row ) =>
						matchesSearch(
							{ name: row.text.name, slug: row.field.key },
							[],
							search
						)
					)
			: [] ),
	];
	const hasGroups = rows.some( ( row ) => row.text?.group );

	const columns = useMemo( () => {
		const nameOf = ( row ) =>
			row.kind === 'label' ? row.type.name : row.text.name;
		const edit = ( row ) =>
			setEditing(
				row.kind === 'label'
					? { type: row.type }
					: { kind: 'custom', field: row.field }
			);
		const list = [
			{
				id: 'name',
				header: __( 'Field', 'editorialorbit' ),
				minWidth: 152,
				cell: ( { row } ) => {
					const item = row.original;
					const helper =
						item.kind === 'label'
							? item.type.helper_text
							: item.text.helper;
					return (
						<div className="eo-fields__name">
							<Button
								variant="link"
								className="eo-fields__name-link"
								onClick={ () => edit( item ) }
							>
								{ nameOf( item ) }
							</Button>
							{ item.kind === 'label' && item.type.required && (
								<Badge size="sm">
									{ __(
										'Needed before review',
										'editorialorbit'
									) }
								</Badge>
							) }
							{ item.kind === 'custom' && ! item.text.active && (
								<Badge size="sm">
									{ __( 'Off', 'editorialorbit' ) }
								</Badge>
							) }
							{ helper && (
								<span className="eo-fields__secondary">
									{ helper }
								</span>
							) }
						</div>
					);
				},
			},
			{
				id: 'type',
				header: __( 'Type', 'editorialorbit' ),
				minWidth: 80,
				wrap: true,
				cell: ( { row } ) =>
					row.original.kind === 'label'
						? typeWord( row.original.type )
						: row.original.text.type,
			},
			{
				id: 'choices',
				header: __( 'Choices', 'editorialorbit' ),
				minWidth: 104,
				wrap: true,
				hideBelow: 600,
				cell: ( { row } ) => {
					if ( row.original.kind === 'custom' ) {
						return (
							<span className="eo-fields__muted">
								{ row.original.text.choices || '–' }
							</span>
						);
					}
					const choices = state.choices[ row.original.type.id ];
					return (
						<span className="eo-fields__muted">
							{ choicesSummary(
								( choices?.terms || [] ).map(
									( term ) => term.name
								),
								choices?.total || 0
							) }
						</span>
					);
				},
			},
			{
				id: 'places',
				header: __( 'Used on', 'editorialorbit' ),
				minWidth: 88,
				wrap: true,
				cell: ( { row } ) =>
					row.original.kind === 'label'
						? placesSummary(
								row.original.type.object_types,
								places
						  )
						: row.original.text.places,
			},
		];
		if ( custom ) {
			list.push( {
				id: 'filters',
				header: __( 'Shown in filters', 'editorialorbit' ),
				minWidth: 80,
				wrap: true,
				hideBelow: 740,
				// Every label field is a Plan filter with no setup (R42).
				cell: ( { row } ) =>
					row.original.kind === 'label'
						? __( 'Plan', 'editorialorbit' )
						: row.original.text.filters || '–',
			} );
		}
		if ( hasGroups ) {
			list.push( {
				id: 'group',
				header: __( 'Group', 'editorialorbit' ),
				minWidth: 80,
				wrap: true,
				hideBelow: 600,
				cell: ( { row } ) => row.original.text?.group || '–',
			} );
		}
		list.push( {
			id: 'actions',
			header: () => (
				<span className="eo-fields__sr">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			align: 'end',
			cell: ( { row } ) => (
				<span className="eo-fields__actions">
					<Button
						variant="link"
						size="sm"
						aria-label={ sprintf(
							/* translators: %s: field name. */
							__( 'Change %s', 'editorialorbit' ),
							nameOf( row.original )
						) }
						onClick={ () => edit( row.original ) }
					>
						{ __( 'Change', 'editorialorbit' ) }
					</Button>
					<Button
						variant="link"
						size="sm"
						aria-label={ sprintf(
							/* translators: %s: field name. */
							__( 'Delete %s', 'editorialorbit' ),
							nameOf( row.original )
						) }
						onClick={ () =>
							setDeleting(
								row.original.kind === 'label'
									? row.original.type
									: {
											kind: 'custom',
											field: row.original.field,
									  }
							)
						}
					>
						{ __( 'Delete', 'editorialorbit' ) }
					</Button>
				</span>
			),
		} );
		return list;
	}, [ state.choices, places, custom, hasGroups ] );

	const addButton = custom ? (
		<Menu
			trigger={
				<MenuButton variant="primary">
					{ __( 'Add field', 'editorialorbit' ) }
				</MenuButton>
			}
			items={ [
				{
					label: __( 'Label', 'editorialorbit' ),
					description: __(
						'People pick from shared choices, like Audience.',
						'editorialorbit'
					),
					onSelect: () => setEditing( { type: null } ),
				},
				{
					label: __( 'Custom field', 'editorialorbit' ),
					description: __(
						'Text, number, date, yes or no, a list, an image or a link.',
						'editorialorbit'
					),
					onSelect: () =>
						setEditing( { kind: 'custom', field: null } ),
				},
				...( custom.Adopt
					? [
							{
								label: __(
									'Use an existing custom field',
									'editorialorbit'
								),
								description: __(
									'One your posts already have, from your theme, another plugin or ACF.',
									'editorialorbit'
								),
								onSelect: () => setEditing( { kind: 'adopt' } ),
							},
					  ]
					: [] ),
			] }
		/>
	) : (
		<Button
			variant="primary"
			onClick={ () => setEditing( { type: null } ) }
		>
			{ __( 'Add field', 'editorialorbit' ) }
		</Button>
	);

	let body;
	if ( state.status === 'loading' ) {
		body = (
			<Card>
				<SkeletonText
					lines={ 5 }
					label={ __( 'Loading fields', 'editorialorbit' ) }
				/>
			</Card>
		);
	} else if ( state.status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ () => load() }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ state.loadError }
			</Banner>
		);
	} else if ( ! state.types.length && ! state.fields.length ) {
		body = (
			<Card>
				<EmptyState
					kind="first"
					size="page"
					headingLevel={ 2 }
					message={ __(
						'No fields yet. Add one to sort and filter tasks your way.',
						'editorialorbit'
					) }
					action={ addButton }
				/>
			</Card>
		);
	} else {
		body = (
			<>
				<div className="eo-fields__toolbar">
					<Input
						variant="search"
						aria-label={ __( 'Search fields', 'editorialorbit' ) }
						placeholder={ __( 'Search fields', 'editorialorbit' ) }
						value={ search }
						onChange={ setSearch }
						clearable
					/>
					{ addButton }
				</div>
				<DataTable
					caption={ __( 'Fields', 'editorialorbit' ) }
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => row.key }
					empty={
						<EmptyState
							kind="filtered"
							size="inline"
							message={ __(
								'No fields match your search.',
								'editorialorbit'
							) }
							onClearFilters={ () => setSearch( '' ) }
						/>
					}
				/>
				{ custom && (
					<p className="eo-fields__note eo-fields__rest-note">
						{ __(
							'Other systems read custom field values through the WordPress REST API when they sign in, for example with an application password. Visitors who aren’t signed in don’t see them.',
							'editorialorbit'
						) }
					</p>
				) }
			</>
		);
	}

	// "Use WordPress categories" (R954): offered while no field uses the site's Categories.
	const categories = state.taxonomies?.category;
	const offerCategories =
		state.status === 'ready' &&
		Boolean( categories ) &&
		offersCategories( state.types );
	const useCategories = async () => {
		setAddingCategories( true );
		try {
			await api( '/label-types', {
				method: 'POST',
				data: categoriesLabelType( state.types, categories?.name ),
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Categories are on tasks now.', 'editorialorbit' ),
			} );
			await load( true );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( error ),
			} );
		} finally {
			setAddingCategories( false );
		}
	};

	return (
		<div className="eo-fields">
			{ custom?.Notice && <custom.Notice /> }
			{ offerCategories && (
				<Banner
					kind="info"
					title={ __(
						'Use your WordPress categories on tasks',
						'editorialorbit'
					) }
					actions={
						<Button
							variant="secondary"
							size="sm"
							loading={ addingCategories }
							onClick={ useCategories }
						>
							{ __(
								'Use WordPress categories',
								'editorialorbit'
							) }
						</Button>
					}
				>
					{ __(
						'People pick a post’s categories on its task. They are your site’s own categories; nothing is copied.',
						'editorialorbit'
					) }
				</Banner>
			) }
			{ body }
			{ editing?.kind === 'adopt' && custom?.Adopt && (
				<custom.Adopt
					boot={ boot }
					api={ api }
					onClose={ () => setEditing( null ) }
					onPick={ ( preset ) =>
						setEditing( { kind: 'custom', field: null, preset } )
					}
				/>
			) }
			{ editing?.kind === 'custom' && custom && (
				<custom.Editor
					key={
						editing.field?.id ||
						( editing.preset
							? `adopt-${ editing.preset.key }`
							: 'new-custom' )
					}
					field={ editing.field }
					preset={ editing.preset || null }
					fields={ state.fields }
					boot={ boot }
					api={ api }
					onClose={ () => setEditing( null ) }
					onSaved={ ( saved, created ) => {
						setEditing( null );
						toast.show( {
							variant: 'success',
							message: created
								? __( 'Field added', 'editorialorbit' )
								: __( 'Field saved', 'editorialorbit' ),
						} );
						load( true );
					} }
				/>
			) }
			{ deleting?.kind === 'custom' && custom && (
				<custom.Remove
					key={ `remove-${ deleting.field.id }` }
					field={ deleting.field }
					api={ api }
					onClose={ () => setDeleting( null ) }
					onDeleted={ ( field ) => {
						setDeleting( null );
						setState( ( current ) => ( {
							...current,
							fields: current.fields.filter(
								( item ) => item.id !== field.id
							),
						} ) );
						toast.show( {
							variant: 'success',
							message: sprintf(
								/* translators: %s: field name. */
								__( '“%s” deleted.', 'editorialorbit' ),
								field.label
							),
						} );
					} }
				/>
			) }
			{ editing &&
				editing.kind !== 'custom' &&
				editing.kind !== 'adopt' && (
					<FieldDialog
						key={ editing.type?.id || 'new' }
						type={ editing.type }
						terms={
							editing.type
								? state.choices[ editing.type.id ]?.terms || []
								: []
						}
						types={ state.types }
						places={ places }
						mappable={ mappable }
						taxonomies={ state.taxonomies }
						wp={ wp }
						onClose={ () => setEditing( null ) }
						onSaved={ ( saved, failed ) => {
							setEditing( null );
							toast.show(
								failed.length
									? {
											variant: 'error',
											message: sprintf(
												/* translators: 1: field name, 2: comma-separated choices. */
												__(
													'“%1$s” saved, but these choices didn’t change: %2$s. Try again.',
													'editorialorbit'
												),
												saved.name,
												failed.join( ', ' )
											),
									  }
									: {
											variant: 'success',
											message: sprintf(
												/* translators: %s: field name. */
												__(
													'“%s” saved',
													'editorialorbit'
												),
												saved.name
											),
									  }
							);
							load( true );
						} }
					/>
				) }
			{ deleting && deleting.kind !== 'custom' && (
				<DeleteFieldDialog
					key={ deleting.id }
					type={ deleting }
					onClose={ () => setDeleting( null ) }
					onDeleted={ ( type, kept ) => {
						setDeleting( null );
						setState( ( current ) => ( {
							...current,
							types: current.types.filter(
								( item ) => item.id !== type.id
							),
						} ) );
						toast.show( {
							variant: 'success',
							message:
								kept > 0
									? sprintf(
											/* translators: 1: field name, 2: number of choices kept. */
											_n(
												'“%1$s” deleted. Its %2$d choice is kept.',
												'“%1$s” deleted. Its %2$d choices are kept.',
												kept,
												'editorialorbit'
											),
											type.name,
											kept
									  )
									: sprintf(
											/* translators: %s: field name. */
											__(
												'“%s” deleted.',
												'editorialorbit'
											),
											type.name
									  ),
						} );
					} }
				/>
			) }
		</div>
	);
}
