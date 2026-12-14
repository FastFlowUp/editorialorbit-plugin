/**
 * ColumnPicker (SCR-PLAN-03 "Columns", EO-PLAN-005): a "Columns" button with a popover
 * checklist to show, hide and reorder table columns. Locked columns (Title) always show.
 * "Reset to default" puts the default set back. The caller saves the choice per user
 * (`PATCH /me/preferences {plan: {list_columns}}`, R42).
 *
 *   <ColumnPicker
 *     columns={ [ { id: 'title', label: 'Title', locked: true }, { id: 'status', label: 'Status' }, … ] }
 *     value={ [ 'title', 'status', 'step', 'due' ] }       // visible, in order
 *     defaultValue={ [ 'title', 'status', 'step', 'due', 'sites' ] }
 *     onChange={ ( next ) => plan.savePrefs( { list_columns: next } ) }
 *   />
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Checkbox,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconColumns,
	Popover,
	PopoverFooter,
} from '@editorialorbit/ui';
import './column-picker.scss';

/**
 * The full order: visible columns first (in their order), then the hidden ones.
 *
 * @param {Array<{id: string}>} columns All columns.
 * @param {string[]}            value   Visible IDs in order.
 * @return {string[]} Every column ID.
 */
export function columnOrder( columns, value ) {
	const known = new Set( columns.map( ( column ) => column.id ) );
	const visible = value.filter( ( id ) => known.has( id ) );
	return [
		...visible,
		...columns
			.map( ( c ) => c.id )
			.filter( ( id ) => ! visible.includes( id ) ),
	];
}

/**
 * Show or hide a column; locked columns stay.
 *
 * @param {Array<Object>} columns All columns.
 * @param {string[]}      value   Visible IDs.
 * @param {string}        id      Column.
 * @param {boolean}       visible Show it.
 * @return {string[]} New visible IDs.
 */
export function toggleColumn( columns, value, id, visible ) {
	const column = columns.find( ( entry ) => entry.id === id );
	if ( ! column || column.locked ) {
		return value;
	}
	if ( visible ) {
		const order = columnOrder( columns, value );
		const next = new Set( [ ...value, id ] );
		return order.filter( ( other ) => next.has( other ) );
	}
	return value.filter( ( other ) => other !== id );
}

/**
 * Move a visible column one place up or down.
 *
 * @param {string[]} value Visible IDs.
 * @param {string}   id    Column.
 * @param {-1|1}     step  Direction.
 * @return {string[]} New order.
 */
export function moveColumn( value, id, step ) {
	const index = value.indexOf( id );
	const target = index + step;
	if ( index < 0 || target < 0 || target >= value.length ) {
		return value;
	}
	const next = [ ...value ];
	[ next[ index ], next[ target ] ] = [ next[ target ], next[ index ] ];
	return next;
}

/**
 * @param {Object}                                               props
 * @param {Array<{id: string, label: string, locked?: boolean}>} props.columns      All columns.
 * @param {string[]}                                             props.value        Visible column IDs, in order.
 * @param {string[]}                                             props.defaultValue The default set.
 * @param {Function}                                             props.onChange     Called with the new visible IDs.
 * @param {string}                                               [props.label]      Button text ("Columns").
 */
export function ColumnPicker( {
	columns,
	value,
	defaultValue,
	onChange,
	label,
} ) {
	const [ open, setOpen ] = useState( false );
	const locked = columns
		.filter( ( column ) => column.locked )
		.map( ( column ) => column.id );
	const visible = [ ...new Set( [ ...locked, ...value ] ) ];
	const order = columnOrder( columns, visible );
	const byId = Object.fromEntries(
		columns.map( ( column ) => [ column.id, column ] )
	);
	const shown = visible.filter( ( id ) => byId[ id ] ).length;

	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Columns', 'editorialorbit' ) }
			size="sm"
			placement="bottom-end"
			className="eo-column-picker"
			trigger={
				<Button icon={ IconColumns } variant="secondary" size="sm">
					{ label || __( 'Columns', 'editorialorbit' ) }
				</Button>
			}
		>
			<p className="eo-column-picker__count">
				{ sprintf(
					/* translators: 1: columns shown, 2: all columns. */
					__( '%1$d of %2$d', 'editorialorbit' ),
					shown,
					columns.length
				) }
			</p>
			<ul className="eo-column-picker__list">
				{ order.map( ( id ) => {
					const column = byId[ id ];
					const isVisible = visible.includes( id );
					const position = visible.indexOf( id );
					return (
						<li key={ id } className="eo-column-picker__row">
							<Checkbox
								label={ column.label }
								checked={ isVisible }
								disabled={ !! column.locked }
								onChange={ ( checked ) =>
									onChange(
										toggleColumn(
											columns,
											visible,
											id,
											checked
										)
									)
								}
							/>
							{ isVisible && ! column.locked && (
								<span className="eo-column-picker__move">
									<IconButton
										icon={ IconChevronUp }
										size="sm"
										label={ sprintf(
											/* translators: %s: column name. */
											__(
												'Move %s up',
												'editorialorbit'
											),
											column.label
										) }
										disabled={ position <= locked.length }
										onClick={ () =>
											onChange(
												moveColumn( visible, id, -1 )
											)
										}
									/>
									<IconButton
										icon={ IconChevronDown }
										size="sm"
										label={ sprintf(
											/* translators: %s: column name. */
											__(
												'Move %s down',
												'editorialorbit'
											),
											column.label
										) }
										disabled={
											position >= visible.length - 1
										}
										onClick={ () =>
											onChange(
												moveColumn( visible, id, 1 )
											)
										}
									/>
								</span>
							) }
						</li>
					);
				} ) }
			</ul>
			<PopoverFooter>
				<Button
					variant="link"
					onClick={ () => onChange( [ ...defaultValue ] ) }
				>
					{ __( 'Reset to default', 'editorialorbit' ) }
				</Button>
				<Button variant="secondary" onClick={ () => setOpen( false ) }>
					{ __( 'Done', 'editorialorbit' ) }
				</Button>
			</PopoverFooter>
		</Popover>
	);
}

export default ColumnPicker;
