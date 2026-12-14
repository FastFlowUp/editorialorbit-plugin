/**
 * One Details tab row's control, by type (EO-SET-007 types; label types as pickers).
 * Choices save at once; typed text saves 800 ms after the last key and when the field
 * loses focus (SCR-WF-09 "debounced"). Text with a character limit stops at the limit
 * and shows a counter (EO-PLAN-034 AC2, EO-SET-007 AC2).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Checkbox,
	Combobox,
	Input,
	Select,
	Textarea,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { charCount, clampText } from './model';

/** Wait after the last key before saving typed text. */
export const TYPE_DELAY = 800;

/**
 * Typed text: kept here while typing, saved after a pause and on blur.
 *
 * @param {Object}   props
 * @param {Object}   props.row      Row.
 * @param {any}      props.value    Saved value.
 * @param {Function} props.onSave   `( value ) => void`.
 * @param {Function} props.onCount  `( count ) => void`, for the counter.
 * @param {boolean}  props.disabled Read-only.
 * @param {Object}   props.rest     FormField's props (id, aria-*).
 */
function TextControl( { row, value, onSave, onCount, disabled, ...rest } ) {
	const saved = value === null || value === undefined ? '' : String( value );
	const [ draft, setDraft ] = useState( saved );
	const focused = useRef( false );
	const timer = useRef( null );
	const last = useRef( saved );

	// A value saved elsewhere (or a reload) shows unless they're typing here.
	useEffect( () => {
		if ( ! focused.current ) {
			setDraft( saved );
			last.current = saved;
		}
	}, [ saved ] );

	useEffect( () => {
		onCount?.( charCount( draft ) );
	}, [ draft, onCount ] );

	useEffect( () => () => window.clearTimeout( timer.current ), [] );

	const flush = ( text ) => {
		window.clearTimeout( timer.current );
		if ( text !== last.current ) {
			last.current = text;
			onSave( text );
		}
	};

	const change = ( next ) => {
		const text = clampText( next, row.limit );
		setDraft( text );
		window.clearTimeout( timer.current );
		timer.current = window.setTimeout( () => flush( text ), TYPE_DELAY );
	};

	const shared = {
		...rest,
		value: draft,
		disabled,
		maxLength: row.limit || undefined,
		onChange: change,
		onFocus: () => {
			focused.current = true;
		},
		onBlur: () => {
			focused.current = false;
			flush( draft );
		},
	};

	if ( row.type === 'textarea' ) {
		return <Textarea rows={ 3 } maxRows={ 10 } { ...shared } />;
	}
	return (
		<Input
			{ ...shared }
			type={ row.type === 'url' ? 'url' : 'text' }
			width="full"
			onKeyDown={ ( event ) => {
				if ( event.key === 'Enter' ) {
					flush( draft );
				}
			} }
		/>
	);
}

/**
 * A number, saved on blur.
 *
 * @param {Object}   props
 * @param {any}      props.value    Saved value.
 * @param {Function} props.onSave   `( value ) => void`.
 * @param {boolean}  props.disabled Read-only.
 */
function NumberControl( { value, onSave, disabled, ...rest } ) {
	const saved = value === null || value === undefined ? '' : String( value );
	const [ draft, setDraft ] = useState( saved );
	useEffect( () => setDraft( saved ), [ saved ] );
	return (
		<Input
			{ ...rest }
			type="number"
			variant="number"
			value={ draft }
			disabled={ disabled }
			onChange={ ( next ) => setDraft( next ) }
			onBlur={ () => {
				if ( draft !== saved && ! Number.isNaN( Number( draft ) ) ) {
					onSave( draft );
				}
			} }
		/>
	);
}

/**
 * An image from the Media Library (attachment ID), when the Media frame is on the page.
 *
 * @param {Object}   props
 * @param {Object}   props.row      Row.
 * @param {any}      props.value    Attachment ID.
 * @param {Function} props.onSave   `( value ) => void`.
 * @param {boolean}  props.disabled Read-only.
 */
function ImageControl( { row, value, onSave, disabled, ...rest } ) {
	const media = typeof window !== 'undefined' ? window.wp?.media : null;
	const choose = () => {
		const frame = media( {
			title: row.label,
			library: { type: 'image' },
			multiple: false,
		} );
		frame.on( 'select', () => {
			const picked = frame.state().get( 'selection' ).first();
			if ( picked?.id ) {
				onSave( picked.id );
			}
		} );
		frame.open();
	};
	return (
		<div className="eo-details__image" { ...rest }>
			<span className="eo-details__image-text">
				{ value
					? __( 'Image chosen', 'editorialorbit' )
					: __( 'No image yet', 'editorialorbit' ) }
			</span>
			{ media && ! disabled && (
				<Button size="sm" variant="secondary" onClick={ choose }>
					{ value
						? __( 'Replace', 'editorialorbit' )
						: __( 'Choose image', 'editorialorbit' ) }
				</Button>
			) }
			{ value && ! disabled && (
				<Button
					size="sm"
					variant="tertiary"
					onClick={ () => onSave( null ) }
				>
					{ __( 'Remove', 'editorialorbit' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.row       Row (see model.buildRows()).
 * @param {any}      props.value     Saved value.
 * @param {Function} props.onSave    `( value ) => void`.
 * @param {Function} [props.onCount] Character count while typing (text types).
 * @param {boolean}  props.disabled  Read-only.
 */
export function FieldControl( {
	row,
	value,
	onSave,
	onCount,
	disabled,
	...rest
} ) {
	const none = __( 'None', 'editorialorbit' );
	switch ( row.type ) {
		case 'label':
			return (
				<Combobox
					{ ...rest }
					variant={ row.single ? 'single' : 'multiple' }
					multiple={ ! row.single }
					value={ row.single ? value[ 0 ] || '' : value }
					options={ row.choices }
					disabled={ disabled }
					placeholder={ __( 'Add…', 'editorialorbit' ) }
					onChange={ ( next ) => {
						let list = [];
						if ( Array.isArray( next ) ) {
							list = next;
						} else if ( next ) {
							list = [ next ];
						}
						onSave( list );
					} }
				/>
			);
		case 'multi_select':
			return (
				<Combobox
					{ ...rest }
					variant="multiple"
					multiple
					value={ Array.isArray( value ) ? value : [] }
					options={ row.choices }
					disabled={ disabled }
					placeholder={ __( 'Choose…', 'editorialorbit' ) }
					onChange={ ( next ) =>
						onSave( Array.isArray( next ) ? next : [] )
					}
				/>
			);
		case 'dropdown':
			return (
				<Select
					{ ...rest }
					value={ value ? String( value ) : '' }
					options={ [ { value: '', label: none }, ...row.choices ] }
					disabled={ disabled }
					onChange={ ( next ) => onSave( next || null ) }
				/>
			);
		case 'checkbox':
			return (
				<Checkbox
					{ ...rest }
					label={ __( 'Yes', 'editorialorbit' ) }
					checked={ Boolean( value ) }
					disabled={ disabled }
					onChange={ ( checked ) => onSave( checked ) }
				/>
			);
		case 'date':
			return (
				<DatePicker
					{ ...rest }
					mode="date"
					value={ value || null }
					clearable
					disabled={ disabled }
					onChange={ ( next ) =>
						onSave( typeof next === 'string' ? next : null )
					}
				/>
			);
		case 'number':
			return (
				<NumberControl
					{ ...rest }
					value={ value }
					onSave={ onSave }
					disabled={ disabled }
				/>
			);
		case 'image':
			return (
				<ImageControl
					{ ...rest }
					row={ row }
					value={ value }
					onSave={ onSave }
					disabled={ disabled }
				/>
			);
		default:
			return (
				<TextControl
					{ ...rest }
					row={ row }
					value={ value }
					onSave={ onSave }
					onCount={ onCount }
					disabled={ disabled }
				/>
			);
	}
}
