/* eslint-env jest */
/* eslint-disable jsx-a11y/label-has-associated-control -- test doubles wrap their inputs. */
/**
 * Light stand-ins for Orbit UI in the Library tests: plain elements with the same props.
 */
import { forwardRef } from '@wordpress/element';

export const toast = { show: jest.fn() };
export const confirmMock = jest.fn( () => Promise.resolve( true ) );

const Plain = ( { children } ) => <div>{ children }</div>;

export const ui = {
	useToast: () => toast,
	useConfirm: () => confirmMock,
	useAnnounce: () => () => {},
	useDateAdapter: () => ( {
		locale: 'en-GB',
		today: () => '2026-12-06',
		toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
	} ),
	Badge: ( { children } ) => <span>{ children }</span>,
	Banner: ( { children, actions } ) => (
		<div role="alert">
			{ children }
			{ actions }
		</div>
	),
	Button: ( { children, onClick, disabled, render } ) =>
		render ? (
			<a href={ render.props.href }>{ children }</a>
		) : (
			<button type="button" onClick={ onClick } disabled={ disabled }>
				{ children }
			</button>
		),
	Card: Plain,
	Checkbox: ( { label, checked, onChange } ) => (
		<label>
			<input
				type="checkbox"
				checked={ Boolean( checked ) }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			{ label }
		</label>
	),
	Dialog: ( { open, title, children, primaryAction } ) =>
		open ? (
			<div role="dialog" aria-label={ title }>
				{ children }
				{ primaryAction && (
					<button
						type="button"
						onClick={ () =>
							Promise.resolve()
								.then( primaryAction.onAction )
								.catch( () => {} )
						}
					>
						{ primaryAction.label }
					</button>
				) }
			</div>
		) : null,
	EmptyState: ( { message, action } ) => (
		<div>
			<p>{ message }</p>
			{ action }
		</div>
	),
	FormField: ( { label, error, children } ) => (
		<div>
			<span>{ label }</span>
			{ children }
			{ error && <span role="note">{ error }</span> }
		</div>
	),
	IconBack: () => null,
	IconClose: () => null,
	IconFile: () => null,
	IconAudio: () => null,
	IconDocument: () => null,
	IconImage: () => null,
	IconVideo: () => null,
	IconTile: () => null,
	IconPlus: () => null,
	IconButton: ( { label, onClick } ) => (
		<button type="button" onClick={ onClick }>
			{ label }
		</button>
	),
	Input: forwardRef( function Input(
		{ value, onChange, placeholder, 'aria-label': aria },
		ref
	) {
		return (
			<input
				ref={ ref }
				value={ value }
				aria-label={ aria || placeholder }
				placeholder={ placeholder }
				onChange={ ( event ) => onChange?.( event.target.value ) }
			/>
		);
	} ),
	PageHeader: ( { title } ) => <h1>{ title }</h1>,
	ProgressBar: ( { label } ) => (
		<div role="progressbar" aria-label={ label } />
	),
	RadioGroup: ( { options, value, onChange } ) => (
		<div role="radiogroup">
			{ options.map( ( option ) => (
				<label key={ option.value }>
					<input
						type="radio"
						checked={ value === option.value }
						onChange={ () => onChange( option.value ) }
					/>
					{ option.label }
				</label>
			) ) }
		</div>
	),
	Select: ( { value, options, onChange, inlineLabel } ) => (
		<select
			aria-label={ inlineLabel || 'select' }
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	),
	SkeletonText: ( { label } ) => <p>{ label || 'Loading' }</p>,
	StatusPill: ( { label } ) => <span>{ label }</span>,
	Tabs: Plain,
	TabList: ( { children } ) => <div role="tablist">{ children }</div>,
	Tab: ( { children, href } ) =>
		href ? (
			<a role="tab" href={ href }>
				{ children }
			</a>
		) : (
			<span role="tab">{ children }</span>
		),
	TabPanel: Plain,
	Textarea: ( { value, onChange } ) => (
		<textarea
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		/>
	),
};

/**
 * A DataTable that renders headers with sort buttons and each cell.
 *
 * @param {Object}   props                 Props.
 * @param {Array}    props.columns         Columns.
 * @param {Array}    props.data            Rows.
 * @param {*}        props.empty           Empty state.
 * @param {*}        props.error           Error state.
 * @param {boolean}  props.busy            Loading.
 * @param {Array}    props.sorting         Sorting.
 * @param {Function} props.onSortingChange Sort change.
 */
export function DataTable( {
	columns,
	data,
	empty,
	error,
	busy,
	sorting,
	onSortingChange,
} ) {
	if ( error ) {
		return error;
	}
	if ( busy ) {
		return <p>Busy</p>;
	}
	return (
		<table>
			<thead>
				<tr>
					{ columns.map( ( column ) => {
						const sorted = ( sorting || [] ).find(
							( item ) => item.id === column.id
						);
						return (
							<th key={ column.id }>
								<button
									type="button"
									onClick={ () =>
										onSortingChange?.( [
											{
												id: column.id,
												desc: sorted
													? ! sorted.desc
													: false,
											},
										] )
									}
								>
									{ typeof column.header === 'function'
										? column.header()
										: column.header }
								</button>
							</th>
						);
					} ) }
				</tr>
			</thead>
			<tbody>
				{ data.length ? (
					data.map( ( row, index ) => (
						<tr key={ index }>
							{ columns.map( ( column ) => (
								<td key={ column.id }>
									{ column.cell( {
										row: { original: row },
									} ) }
								</td>
							) ) }
						</tr>
					) )
				) : (
					<tr>
						<td>{ empty }</td>
					</tr>
				) }
			</tbody>
		</table>
	);
}

export const dnd = {
	CSS: { Translate: { toString: () => undefined } },
	MoveContext: Plain,
	SortableContext: Plain,
	closestCenter: () => null,
	isKeyboardStart: () => false,
	useSortable: () => ( {
		attributes: {},
		listeners: {},
		setNodeRef: () => {},
		setActivatorNodeRef: () => {},
		transform: null,
		transition: undefined,
		isDragging: false,
	} ),
};

/**
 * A fake REST client with `list`.
 *
 * @param {Function} handler `( path, options ) => value | Promise`.
 * @return {Function} Client.
 */
export function fakeApi( handler ) {
	const api = jest.fn( ( path, options ) =>
		Promise.resolve().then( () => handler( path, options ) )
	);
	api.list = jest.fn( ( path, options ) =>
		Promise.resolve()
			.then( () => handler( path, options ) )
			.then( ( value ) => {
				const data = Array.isArray( value ) ? value : value?.data || [];
				const headers = value?.headers || {};
				return {
					data,
					total: value?.total ?? data.length,
					totalPages: 1,
					headers: { get: ( name ) => headers[ name ] ?? null },
				};
			} )
	);
	return api;
}
