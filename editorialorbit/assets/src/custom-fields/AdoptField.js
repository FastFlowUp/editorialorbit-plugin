/**
 * "Use an existing custom field" (SCR-SET-03, EO-SET-019). Lists the custom fields the
 * chosen post types already have, and the ACF field groups when ACF is on; picking one opens
 * the field editor with its name, key and type filled in. Nothing is copied: the field reads
 * and saves the value where it already is.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Checkbox,
	CheckboxGroup,
	Dialog,
	EmptyState,
	Input,
	List,
	ListGroup,
	ListItem,
	SegmentedControl,
} from '@editorialorbit/ui';
import { proBoot } from './FieldEditor';
import {
	errorText,
	matchCandidates,
	postsText,
	presetFromAcf,
	presetFromCustomField,
	typeLabel,
} from './utils';

/**
 * The dialog.
 *
 * @param {Object}   props
 * @param {Object}   props.boot    Settings boot data (`restRoot`).
 * @param {Function} props.api     Settings REST fetcher.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onPick  `( preset ) => void`: open the editor with it.
 */
export default function AdoptField( { boot, api, onClose, onPick } ) {
	const postTypes = proBoot().postTypes || [];
	const [ types, setTypes ] = useState( () =>
		postTypes.some( ( type ) => type.value === 'post' )
			? [ 'post' ]
			: postTypes.slice( 0, 1 ).map( ( type ) => type.value )
	);
	const [ state, setState ] = useState( {
		status: 'loading',
		custom: [],
		acf: { active: false, groups: [] },
		error: '',
	} );
	const [ tab, setTab ] = useState( 'custom' );
	const [ search, setSearch ] = useState( '' );

	useEffect( () => {
		if ( ! types.length ) {
			setState( ( current ) => ( {
				...current,
				status: 'ready',
				custom: [],
				acf: { ...current.acf, groups: [] },
			} ) );
			return undefined;
		}
		let live = true;
		setState( ( current ) => ( { ...current, status: 'loading' } ) );
		const query = new URLSearchParams();
		types.forEach( ( type ) => query.append( 'post_types[]', type ) );
		const glue = String( boot?.restRoot || '' ).includes( '?' ) ? '&' : '?';
		api( `/fields/existing${ glue }${ query.toString() }` )
			.then( ( data ) => {
				if ( live ) {
					setState( {
						status: 'ready',
						custom: Array.isArray( data?.custom_fields )
							? data.custom_fields
							: [],
						acf: data?.acf || { active: false, groups: [] },
						error: '',
					} );
				}
			} )
			.catch( ( error ) => {
				if ( live ) {
					setState( ( current ) => ( {
						...current,
						status: 'error',
						error: errorText( error ),
					} ) );
				}
			} );
		return () => {
			live = false;
		};
	}, [ types, api, boot?.restRoot ] );

	const acfFieldCount = useMemo(
		() =>
			state.acf.groups.reduce(
				( sum, group ) => sum + ( group.fields || [] ).length,
				0
			),
		[ state.acf.groups ]
	);
	const showTabs = state.acf.active;
	const current = showTabs ? tab : 'custom';
	const custom = matchCandidates( state.custom, search );

	let body;
	if ( state.status === 'error' ) {
		body = <Banner kind="error">{ state.error }</Banner>;
	} else if ( current === 'custom' ) {
		body = (
			<List
				label={ __( 'Custom fields on your posts', 'editorialorbit' ) }
				busy={ state.status === 'loading' }
				items={ custom }
				empty={
					<EmptyState
						kind={ search ? 'filtered' : 'first' }
						size="inline"
						message={
							search
								? __(
										'No custom fields match your search.',
										'editorialorbit'
								  )
								: __(
										'These posts have no custom fields EditorialOrbit can use yet.',
										'editorialorbit'
								  )
						}
						onClearFilters={
							search ? () => setSearch( '' ) : undefined
						}
					/>
				}
				renderItem={ ( item ) => (
					<ListItem
						key={ item.key }
						title={
							<code className="eo-custom-fields__key">
								{ item.key }
							</code>
						}
						secondary={
							item.example
								? sprintf(
										/* translators: 1: "On 12 posts", 2: an example value. */
										__(
											'%1$s · for example “%2$s”',
											'editorialorbit'
										),
										postsText( item.posts ),
										item.example
								  )
								: postsText( item.posts )
						}
						meta={
							<Badge variant="tag" size="sm">
								{ typeLabel( item.type ) }
							</Badge>
						}
						actions={
							<Button
								variant="secondary"
								size="sm"
								onClick={ () =>
									onPick(
										presetFromCustomField( item, types )
									)
								}
								aria-label={ sprintf(
									/* translators: %s: custom field name. */
									__( 'Use %s', 'editorialorbit' ),
									item.key
								) }
							>
								{ __( 'Use', 'editorialorbit' ) }
							</Button>
						}
					/>
				) }
			/>
		);
	} else {
		const groups = state.acf.groups
			.map( ( group ) => ( {
				...group,
				fields: matchCandidates( group.fields, search ),
			} ) )
			.filter( ( group ) => group.fields.length );
		body = groups.length ? (
			<div className="eo-custom-fields__groups">
				{ groups.map( ( group ) => (
					<ListGroup
						key={ group.key }
						label={ group.title }
						count={ group.fields.length }
						headingLevel={ 3 }
					>
						<List
							items={ group.fields }
							renderItem={ ( acf ) => {
								let why = '';
								if ( acf.used ) {
									why = __(
										'Already a field',
										'editorialorbit'
									);
								} else if ( ! acf.type ) {
									why = __(
										'Can’t be shown yet',
										'editorialorbit'
									);
								} else if ( ! acf.adoptable ) {
									why = __(
										'Name has characters EditorialOrbit can’t use',
										'editorialorbit'
									);
								}
								return (
									<ListItem
										key={ acf.key }
										title={ acf.label }
										secondary={
											<code className="eo-custom-fields__key">
												{ acf.name }
											</code>
										}
										disabled={ Boolean( why ) }
										meta={
											<Badge
												variant="tag"
												size="sm"
												tone={ why ? 'off' : undefined }
											>
												{ why || typeLabel( acf.type ) }
											</Badge>
										}
										actions={
											why ? null : (
												<Button
													variant="secondary"
													size="sm"
													onClick={ () =>
														onPick(
															presetFromAcf(
																acf,
																types
															)
														)
													}
													aria-label={ sprintf(
														/* translators: %s: ACF field label. */
														__(
															'Use %s',
															'editorialorbit'
														),
														acf.label
													) }
												>
													{ __(
														'Use',
														'editorialorbit'
													) }
												</Button>
											)
										}
									/>
								);
							} }
						/>
					</ListGroup>
				) ) }
			</div>
		) : (
			<EmptyState
				kind={ search ? 'filtered' : 'first' }
				size="inline"
				message={
					search
						? __(
								'No ACF fields match your search.',
								'editorialorbit'
						  )
						: __(
								'No ACF field groups show on these posts.',
								'editorialorbit'
						  )
				}
				onClearFilters={ search ? () => setSearch( '' ) : undefined }
			/>
		);
	}

	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Use an existing custom field', 'editorialorbit' ) }
			description={ __(
				'Show a custom field your posts already have on their tasks. Nothing is copied: the value is read and saved where it is, so your theme and other tools keep working.',
				'editorialorbit'
			) }
			size="lg"
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			<div className="eo-custom-fields__form">
				<CheckboxGroup
					label={ __( 'Look in', 'editorialorbit' ) }
					value={ types }
					onChange={ setTypes }
					className="eo-custom-fields__inline-group"
				>
					{ postTypes.map( ( type ) => (
						<Checkbox
							key={ type.value }
							value={ type.value }
							label={ type.label }
						/>
					) ) }
				</CheckboxGroup>
				<div className="eo-custom-fields__adopt-toolbar">
					{ showTabs && (
						<SegmentedControl
							label={ __( 'Where from', 'editorialorbit' ) }
							value={ current }
							onChange={ setTab }
							size="sm"
							options={ [
								{
									value: 'custom',
									label: sprintf(
										/* translators: %d: number of custom fields. */
										__(
											'Custom fields (%d)',
											'editorialorbit'
										),
										state.custom.length
									),
								},
								{
									value: 'acf',
									label: sprintf(
										/* translators: %d: number of ACF fields. */
										__(
											'ACF fields (%d)',
											'editorialorbit'
										),
										acfFieldCount
									),
								},
							] }
						/>
					) }
					<Input
						variant="search"
						aria-label={ __(
							'Search custom fields',
							'editorialorbit'
						) }
						placeholder={ __(
							'Search custom fields',
							'editorialorbit'
						) }
						value={ search }
						onChange={ setSearch }
						clearable
					/>
				</div>
				{ body }
			</div>
		</Dialog>
	);
}
