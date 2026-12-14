/**
 * SCR-CORE-08 dialogs: **Add an instance…** (name, address, environment) and **Edit list…**
 * (rename, reorder by drag or Move up / Move down, remove; starting-list rows show "Added by
 * your admin" and stay). Both save the person's own list with `PUT /me/instances`; nothing is
 * fetched from the addresses.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Dialog,
	FormField,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconClose,
	Input,
	Select,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import {
	environmentLabel,
	environmentOptions,
	MAX_INSTANCES,
	move,
	NAME_MAX,
	rowErrors,
	shortAddress,
} from './model';

/** Pill colours: Production neutral, Staging amber, Development blue, Local grey. */
const PILL_COLOURS = {
	production: '#6b7280',
	staging: '#b7791f',
	development: '#2f6fc4',
	local: '#8b919c',
};

/**
 * The environment pill (text, not colour only).
 *
 * @param {Object} props             Props.
 * @param {string} props.environment Slug.
 * @return {Element} Pill.
 */
export function EnvironmentPill( { environment } ) {
	return (
		<StatusPill
			status={ `env-${ environment }` }
			variant="custom"
			label={ environmentLabel( environment ) }
			color={ PILL_COLOURS[ environment ] || PILL_COLOURS.production }
			size="sm"
			className={ `eo-instances-pill eo-instances-pill--${ environment }` }
		/>
	);
}

/**
 * Field errors from a REST error (`eorb_invalid_instance_url` / `_name`, `data.index`).
 *
 * @param {Object} error apiFetch error.
 * @return {{index: number, field: string, message: string}|null} Field error.
 */
export function fieldError( error ) {
	const code = error?.code;
	if (
		code !== 'eorb_invalid_instance_url' &&
		code !== 'eorb_invalid_instance_name'
	) {
		return null;
	}
	return {
		index: Number( error?.data?.index ?? -1 ),
		field: code === 'eorb_invalid_instance_url' ? 'url' : 'name',
		message: error.message,
	};
}

const SAVE_FAILED = () =>
	__( "Couldn't save your list. Try again.", 'editorialorbit' );

/**
 * Add an instance.
 *
 * @param {Object}   props            Props.
 * @param {boolean}  props.open       Open.
 * @param {Function} props.onClose    Close.
 * @param {Array}    props.saved      The person's list.
 * @param {Function} props.save       `( rows ) => Promise<data>`.
 * @param {Object}   props.finalFocus Ref of the menu item to return to.
 * @return {Element} Dialog.
 */
export function AddInstanceDialog( {
	open,
	onClose,
	saved,
	save,
	finalFocus,
} ) {
	const toast = useToast();
	const [ row, setRow ] = useState( {
		name: '',
		url: 'https://',
		environment: 'production',
	} );
	const [ errors, setErrors ] = useState( {} );
	const nameRef = useRef( null );

	useEffect( () => {
		if ( open ) {
			setRow( { name: '', url: 'https://', environment: 'production' } );
			setErrors( {} );
		}
	}, [ open ] );

	const full = saved.length >= MAX_INSTANCES;
	const set = ( key, value ) => {
		setRow( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => ( { ...current, [ key ]: undefined } ) );
	};

	const add = async () => {
		const found = rowErrors( row );
		if ( found.name || found.url ) {
			setErrors( found );
			throw new Error(
				__( 'Check the fields marked below.', 'editorialorbit' )
			);
		}
		try {
			await save( [ ...saved, row ] );
		} catch ( error ) {
			const field = fieldError( error );
			if ( field && field.index === saved.length ) {
				setErrors( { [ field.field ]: field.message } );
				throw new Error(
					__( 'Check the fields marked below.', 'editorialorbit' )
				);
			}
			toast.show( { variant: 'error', message: SAVE_FAILED() } );
			throw new Error( error?.message || SAVE_FAILED() );
		}
		toast.show( {
			variant: 'success',
			message: __( 'Instance added', 'editorialorbit' ),
		} );
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Add an instance', 'editorialorbit' ) }
			description={ __(
				'Another EditorialOrbit site you work on. Only you see your list.',
				'editorialorbit'
			) }
			size="sm"
			initialFocus={ nameRef }
			finalFocus={ finalFocus }
			className="eo-instances-dialog"
			primaryAction={ {
				label: __( 'Add', 'editorialorbit' ),
				onAction: add,
				disabledReason: full
					? sprintf(
							/* translators: %d: the most instances a list can hold (20). */
							__(
								'Your list can hold up to %d instances. Remove one first.',
								'editorialorbit'
							),
							MAX_INSTANCES
					  )
					: undefined,
			} }
		>
			<div className="eo-instances-dialog__fields">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					error={ errors.name }
					counter={ { value: row.name.length, max: NAME_MAX } }
					required
				>
					<Input
						ref={ nameRef }
						value={ row.name }
						maxLength={ NAME_MAX }
						onChange={ ( text ) => set( 'name', text ) }
						placeholder={ __( 'Northwind', 'editorialorbit' ) }
						width="full"
					/>
				</FormField>
				<FormField
					label={ __( 'Address', 'editorialorbit' ) }
					help={ __(
						'The site’s address. Links open its EditorialOrbit Home.',
						'editorialorbit'
					) }
					error={ errors.url }
					required
				>
					<Input
						type="url"
						value={ row.url }
						onChange={ ( text ) => set( 'url', text ) }
						placeholder="https://northwind.co"
						width="full"
					/>
				</FormField>
				<FormField label={ __( 'Environment', 'editorialorbit' ) }>
					<Select
						value={ row.environment }
						options={ environmentOptions() }
						onChange={ ( value ) => set( 'environment', value ) }
					/>
				</FormField>
			</div>
		</Dialog>
	);
}

/**
 * Edit your instances.
 *
 * @param {Object}   props            Props.
 * @param {boolean}  props.open       Open.
 * @param {Function} props.onClose    Close.
 * @param {Array}    props.saved      The person's list.
 * @param {Array}    props.starting   The admins' starting list.
 * @param {Function} props.save       `( rows ) => Promise<data>`.
 * @param {Object}   props.finalFocus Ref of the menu item to return to.
 * @return {Element} Dialog.
 */
export function EditListDialog( {
	open,
	onClose,
	saved,
	starting,
	save,
	finalFocus,
} ) {
	const toast = useToast();
	const [ rows, setRows ] = useState( saved );
	const [ errors, setErrors ] = useState( {} );
	const [ dragging, setDragging ] = useState( null );

	useEffect( () => {
		if ( open ) {
			setRows( saved.map( ( row ) => ( { ...row } ) ) );
			setErrors( {} );
		}
	}, [ open, saved ] );

	const rename = ( index, name ) => {
		setRows( ( current ) =>
			current.map( ( row, i ) =>
				i === index ? { ...row, name } : row
			)
		);
		setErrors( ( current ) => ( { ...current, [ index ]: undefined } ) );
	};
	const reorder = ( index, step ) => {
		setRows( ( current ) => move( current, index, step ) );
		setErrors( {} );
	};
	const remove = ( index ) => {
		setRows( ( current ) => current.filter( ( _row, i ) => i !== index ) );
		setErrors( {} );
	};

	const submit = async () => {
		const found = {};
		rows.forEach( ( row, index ) => {
			const rowError = rowErrors( row );
			if ( rowError.name ) {
				found[ index ] = rowError.name;
			}
		} );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Check the names marked below.', 'editorialorbit' )
			);
		}
		try {
			await save( rows );
		} catch ( error ) {
			const field = fieldError( error );
			if ( field && field.index >= 0 ) {
				setErrors( { [ field.index ]: field.message } );
				throw new Error( field.message );
			}
			toast.show( { variant: 'error', message: SAVE_FAILED() } );
			throw new Error( error?.message || SAVE_FAILED() );
		}
		toast.show( {
			variant: 'success',
			message: __( 'List saved', 'editorialorbit' ),
		} );
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Edit your instances', 'editorialorbit' ) }
			description={ __(
				'Rename, reorder or remove the sites in your list. Only you see these changes.',
				'editorialorbit'
			) }
			size="md"
			finalFocus={ finalFocus }
			className="eo-instances-dialog"
			primaryAction={ {
				label: __( 'Save', 'editorialorbit' ),
				onAction: submit,
			} }
		>
			<ul
				className="eo-instances-edit"
				aria-label={ __( 'Your instances', 'editorialorbit' ) }
			>
				{ starting.map( ( row ) => (
					<li
						key={ `starting-${ row.url }` }
						className="eo-instances-edit__row eo-instances-edit__row--starting"
					>
						<span className="eo-instances-edit__name">
							{ row.name }
						</span>
						<span className="eo-instances-edit__host">
							{ shortAddress( row.url ) }
						</span>
						<EnvironmentPill environment={ row.environment } />
						<span className="eo-instances-edit__note">
							{ __( 'Added by your admin', 'editorialorbit' ) }
						</span>
					</li>
				) ) }
				{ rows.map( ( row, index ) => (
					<li
						key={ row.url }
						className={ `eo-instances-edit__row${
							dragging === index
								? ' eo-instances-edit__row--dragging'
								: ''
						}` }
						draggable
						onDragStart={ ( event ) => {
							setDragging( index );
							event.dataTransfer.effectAllowed = 'move';
						} }
						onDragOver={ ( event ) => event.preventDefault() }
						onDrop={ ( event ) => {
							event.preventDefault();
							if ( dragging !== null && dragging !== index ) {
								reorder( dragging, index - dragging );
							}
							setDragging( null );
						} }
						onDragEnd={ () => setDragging( null ) }
					>
						<span
							className="eo-instances-edit__grip"
							aria-hidden="true"
						>
							⋮⋮
						</span>
						<div className="eo-instances-edit__field">
							<FormField
								label={ sprintf(
									/* translators: %s: the instance's address. */
									__( 'Name of %s', 'editorialorbit' ),
									shortAddress( row.url )
								) }
								hideLabel
								error={ errors[ index ] }
							>
								<Input
									value={ row.name }
									maxLength={ NAME_MAX }
									onChange={ ( text ) =>
										rename( index, text )
									}
									size="sm"
									width="full"
								/>
							</FormField>
						</div>
						<span className="eo-instances-edit__host">
							{ shortAddress( row.url ) }
						</span>
						<EnvironmentPill environment={ row.environment } />
						<span className="eo-instances-edit__buttons">
							<IconButton
								icon={ IconChevronUp }
								label={ sprintf(
									/* translators: %s: the instance's name. */
									__( 'Move %s up', 'editorialorbit' ),
									row.name
								) }
								size="sm"
								disabled={ index === 0 }
								onClick={ () => reorder( index, -1 ) }
							/>
							<IconButton
								icon={ IconChevronDown }
								label={ sprintf(
									/* translators: %s: the instance's name. */
									__( 'Move %s down', 'editorialorbit' ),
									row.name
								) }
								size="sm"
								disabled={ index === rows.length - 1 }
								onClick={ () => reorder( index, 1 ) }
							/>
							<IconButton
								icon={ IconClose }
								label={ sprintf(
									/* translators: %s: the instance's name. */
									__( 'Remove %s', 'editorialorbit' ),
									row.name
								) }
								size="sm"
								onClick={ () => remove( index ) }
							/>
						</span>
					</li>
				) ) }
				{ ! rows.length && ! starting.length && (
					<li className="eo-instances-edit__empty">
						{ __( 'Your list is empty.', 'editorialorbit' ) }
					</li>
				) }
			</ul>
		</Dialog>
	);
}
