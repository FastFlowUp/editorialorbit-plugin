/**
 * General › Statuses (SCR-SET-01 "Statuses" fold; EO-SET-002; M1-T17).
 *
 * The six built-ins (R51a) can be renamed and recoloured, not deleted; Needs changes is
 * set only by Ask for changes. Custom statuses get a name, a key (`a-z0-9-`, at most 15
 * characters, R28/R70) and a colour. Adding, renaming, recolouring and reordering wait
 * for the page's Save changes (`PUT /statuses`); deleting a saved custom status happens
 * in its own dialog (`DELETE /statuses/{slug}`), moving its tasks to a replacement.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	ColorPicker,
	Dialog,
	Fold,
	FormField,
	Input,
	Select,
	SkeletonText,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import { useSettings } from '../context';
import { errorMessage, fieldErrors } from '../api';
import { useFormSlot } from './form-group';
import {
	DEFAULT_COLORS,
	DERIVED,
	errorsByStatus,
	keyFromName,
	meaningOf,
	moveRow,
	replacementOptions,
	statusesChanged,
	toPayload,
	usesTokenColor,
	validateStatus,
} from './statuses-utils';
import './statuses.scss';

const NEW_COLOR = '#6D3FD6';

/**
 * The status as a pill: token look for untouched built-ins, the chosen colour otherwise.
 *
 * @param {Object} props
 * @param {Object} props.row Status.
 */
function Pill( { row } ) {
	return (
		<StatusPill
			status={ row.slug }
			label={ row.label || row.slug }
			color={ usesTokenColor( row ) ? undefined : row.color }
		/>
	);
}

/**
 * Add or change a status.
 *
 * @param {Object}        props
 * @param {Object}        props.editing `{ row, isNew }`.
 * @param {Array<Object>} props.rows    Every status.
 * @param {Function}      props.onClose Close.
 * @param {Function}      props.onDone  `( row ) => void`.
 */
function StatusDialog( { editing, rows, onClose, onDone } ) {
	const [ draft, setDraft ] = useState( () => ( { ...editing.row } ) );
	const [ keyTouched, setKeyTouched ] = useState( ! editing.isNew );
	const [ errors, setErrors ] = useState( {} );

	const isNew = Boolean( editing?.isNew );
	const builtin = Boolean( draft.builtin );
	const others = rows.filter( ( row ) => row.slug !== editing?.row.slug );

	const change = ( patch ) => {
		setDraft( ( current ) => ( { ...current, ...patch } ) );
		setErrors( ( current ) => {
			const next = { ...current };
			Object.keys( patch ).forEach( ( key ) => delete next[ key ] );
			return next;
		} );
	};

	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				isNew
					? __( 'Add a status', 'editorialorbit' )
					: sprintf(
							/* translators: %s: status name, e.g. "In review". */
							__( 'Change “%s”', 'editorialorbit' ),
							editing.row.label
					  )
			}
			size="md"
			primaryAction={ {
				label: isNew
					? __( 'Add status', 'editorialorbit' )
					: __( 'Done', 'editorialorbit' ),
				onAction: () => {
					const found = validateStatus( draft, others, isNew );
					if ( Object.keys( found ).length ) {
						setErrors( found );
						throw new Error(
							__(
								'Fix the marked fields to continue.',
								'editorialorbit'
							)
						);
					}
					onDone( {
						...draft,
						label: String( draft.label ).trim(),
					} );
				},
			} }
		>
			<div className="eo-statuses__form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ __(
						'The word people see on tasks, the board and reports.',
						'editorialorbit'
					) }
					error={ errors.label }
					counter={ {
						value: String( draft.label || '' ).length,
						max: 40,
					} }
					required
				>
					<Input
						value={ draft.label || '' }
						maxLength={ 40 }
						width="full"
						onChange={ ( text ) =>
							change(
								isNew && ! keyTouched
									? { label: text, slug: keyFromName( text ) }
									: { label: text }
							)
						}
					/>
				</FormField>
				{ isNew ? (
					<FormField
						label={ __( 'Key', 'editorialorbit' ) }
						help={ __(
							'Up to 15 lower-case letters, numbers or hyphens. Plugins and exports use it. It can’t change later.',
							'editorialorbit'
						) }
						error={ errors.slug }
						required
					>
						<Input
							variant="mono"
							value={ draft.slug || '' }
							maxLength={ 15 }
							onChange={ ( text ) => {
								setKeyTouched( true );
								change( { slug: text.trim().toLowerCase() } );
							} }
						/>
					</FormField>
				) : (
					<FormField
						label={ __( 'Key', 'editorialorbit' ) }
						help={ __(
							'Plugins and exports use it. It can’t change.',
							'editorialorbit'
						) }
					>
						<Input
							variant="readonly"
							value={ draft.slug }
							readOnly
						/>
					</FormField>
				) }
				<FormField
					label={ __( 'Colour', 'editorialorbit' ) }
					help={
						draft.slug === DERIVED
							? __(
									'Tasks show it after an approver asks for changes. You can’t pick it by hand.',
									'editorialorbit'
							  )
							: __(
									'Shown as a tint behind the word, so the word stays readable.',
									'editorialorbit'
							  )
					}
					error={ errors.color }
					layout="group"
				>
					<ColorPicker
						variant="palette-custom"
						value={ draft.color }
						onChange={ ( hex ) => change( { color: hex } ) }
						previewLabel={
							draft.label || __( 'Status', 'editorialorbit' )
						}
					/>
				</FormField>
				{ builtin && ! usesTokenColor( draft ) && (
					<div className="eo-statuses__preview">
						<Button
							variant="link"
							size="sm"
							onClick={ () =>
								change( {
									color: DEFAULT_COLORS[ draft.slug ],
								} )
							}
						>
							{ __(
								'Use the original colour',
								'editorialorbit'
							) }
						</Button>
					</div>
				) }
			</div>
		</Dialog>
	);
}

/**
 * Delete a saved custom status, moving its tasks first when some use it.
 *
 * @param {Object}        props
 * @param {Object}        props.row       Status to delete.
 * @param {Array<Object>} props.saved     Saved statuses (replacements).
 * @param {Function}      props.onClose   Close.
 * @param {Function}      props.onDeleted `( slug, moved, replacement ) => void`; replacement is `{value, label}` or undefined.
 * @param {Function}      props.onCount   `( slug, count ) => void` when the count changed.
 */
function DeleteDialog( { row, saved, onClose, onDeleted, onCount } ) {
	const { api } = useSettings();
	const [ replacement, setReplacement ] = useState( 'draft' );
	const count = Number( row.task_count || 0 );
	const options = replacementOptions( saved, row.slug );
	const target =
		options.find( ( option ) => option.value === replacement ) ||
		options[ 0 ];

	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ sprintf(
				/* translators: %s: status name, e.g. "Legal check". */
				__( 'Delete “%s”?', 'editorialorbit' ),
				row.label
			) }
			description={
				count > 0
					? sprintf(
							/* translators: %d: number of tasks. */
							_n(
								'%d task uses this status. Choose where it goes.',
								'%d tasks use this status. Choose where they go.',
								count,
								'editorialorbit'
							),
							count
					  )
					: __(
							'No tasks use it. Board columns and filters stop showing it.',
							'editorialorbit'
					  )
			}
			size="sm"
			primaryAction={ {
				tone: 'danger',
				label:
					count > 0 && target
						? sprintf(
								/* translators: 1: number of tasks, 2: status name, e.g. "Draft". */
								_n(
									'Move %1$d task to %2$s and delete',
									'Move %1$d tasks to %2$s and delete',
									count,
									'editorialorbit'
								),
								count,
								target.label
						  )
						: __( 'Delete status', 'editorialorbit' ),
				onAction: async () => {
					try {
						const response = await api(
							`/statuses/${ encodeURIComponent( row.slug ) }`,
							{
								method: 'DELETE',
								data:
									count > 0 && target
										? { replacement: target.value }
										: {},
							}
						);
						onDeleted(
							row.slug,
							Number( response?.moved || 0 ),
							target
						);
					} catch ( error ) {
						if (
							error?.code === 'eorb_replacement_required' &&
							error?.data?.task_count
						) {
							onCount( row.slug, error.data.task_count );
						}
						throw new Error( errorMessage( error ) );
					}
				},
			} }
		>
			{ count > 0 && (
				<FormField
					label={ __( 'Move its tasks to', 'editorialorbit' ) }
					help={ __(
						'Approved, Scheduled and Published are set by the approval check, so they aren’t offered.',
						'editorialorbit'
					) }
				>
					<Select
						options={ options }
						value={ target?.value }
						onChange={ setReplacement }
					/>
				</FormField>
			) }
		</Dialog>
	);
}

/**
 * The statuses as a form for the page's save bar.
 *
 * @return {Object} State and actions.
 */
function useStatusesForm() {
	const { api } = useSettings();
	const setForm = useFormSlot( 'statuses' );
	const toast = useToast();
	const [ state, setState ] = useState( {
		status: 'loading',
		rows: [],
		saved: [],
		loadError: '',
		errors: { rows: {}, general: [] },
		saving: false,
	} );

	const load = useCallback( async () => {
		setState( ( current ) => ( { ...current, status: 'loading' } ) );
		try {
			const list = await api( '/statuses' );
			const rows = Array.isArray( list ) ? list : [];
			setState( {
				status: 'ready',
				rows,
				saved: rows,
				loadError: '',
				errors: { rows: {}, general: [] },
				saving: false,
			} );
		} catch ( error ) {
			setState( ( current ) => ( {
				...current,
				status: 'error',
				loadError: errorMessage( error ),
			} ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const dirty =
		state.status === 'ready' && statusesChanged( state.rows, state.saved );

	const setRows = useCallback( ( update ) => {
		setState( ( current ) => ( {
			...current,
			rows:
				typeof update === 'function' ? update( current.rows ) : update,
			errors: { rows: {}, general: [] },
		} ) );
	}, [] );

	const save = async ( { quiet = false } = {} ) => {
		if ( ! dirty || state.saving ) {
			return ! dirty;
		}
		const sent = state.rows;
		setState( ( current ) => ( { ...current, saving: true } ) );
		try {
			const list = await api( '/statuses', {
				method: 'PUT',
				data: { statuses: toPayload( sent ) },
			} );
			const rows = Array.isArray( list ) ? list : [];
			setState( ( current ) => ( {
				...current,
				rows,
				saved: rows,
				errors: { rows: {}, general: [] },
				saving: false,
			} ) );
			if ( ! quiet ) {
				toast.show( {
					variant: 'success',
					message: __( 'Settings saved', 'editorialorbit' ),
				} );
			}
			return true;
		} catch ( error ) {
			const found = errorsByStatus( fieldErrors( error ), sent );
			if (
				! found.general.length &&
				! Object.keys( found.rows ).length
			) {
				found.general.push( errorMessage( error ) );
			}
			setState( ( current ) => ( {
				...current,
				errors: found,
				saving: false,
			} ) );
			return false;
		}
	};

	const discard = () =>
		setState( ( current ) => ( {
			...current,
			rows: current.saved,
			errors: { rows: {}, general: [] },
		} ) );

	const latest = useRef( { save, discard } );
	latest.current = { save, discard };
	const ready = state.status !== 'loading';

	useEffect( () => {
		setForm( {
			dirty,
			saving: state.saving,
			ready,
			save: ( options ) => latest.current.save( options ),
			discard: () => latest.current.discard(),
		} );
	}, [ setForm, dirty, state.saving, ready ] );

	useEffect( () => () => setForm( null ), [ setForm ] );

	/**
	 * After a delete: drop the status from both lists, keep other unsaved changes.
	 *
	 * @param {string} slug Deleted status.
	 */
	const removeSaved = ( slug ) =>
		setState( ( current ) => ( {
			...current,
			rows: current.rows.filter( ( row ) => row.slug !== slug ),
			saved: current.saved.filter( ( row ) => row.slug !== slug ),
		} ) );

	/**
	 * Correct a status's task count (the server knows better).
	 *
	 * @param {string} slug  Status.
	 * @param {number} count Tasks.
	 */
	const setCount = ( slug, count ) => {
		const update = ( list ) =>
			list.map( ( row ) =>
				row.slug === slug ? { ...row, task_count: count } : row
			);
		setState( ( current ) => ( {
			...current,
			rows: update( current.rows ),
			saved: update( current.saved ),
		} ) );
	};

	return { ...state, dirty, load, setRows, removeSaved, setCount };
}

/**
 * The fold.
 */
export function StatusesFold() {
	const form = useStatusesForm();
	const toast = useToast();
	const [ editing, setEditing ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ dragFrom, setDragFrom ] = useState( null );
	const [ dragOver, setDragOver ] = useState( null );
	const [ announcement, setAnnouncement ] = useState( '' );
	const { rows, saved } = form;
	const savedSlugs = saved.map( ( row ) => row.slug );
	const ownCount = rows.filter( ( row ) => ! row.builtin ).length;
	const builtinCount = rows.filter( ( row ) => row.builtin ).length;

	const summary =
		ownCount > 0
			? sprintf(
					/* translators: 1: number of built-in statuses, 2: number of custom statuses. */
					_n(
						'%1$d built in · %2$d of your own',
						'%1$d built in · %2$d of your own',
						ownCount,
						'editorialorbit'
					),
					builtinCount,
					ownCount
			  )
			: sprintf(
					/* translators: %d: number of built-in statuses. */
					__( '%d built in', 'editorialorbit' ),
					builtinCount
			  );

	const move = ( from, to ) => {
		if ( to < 0 || to >= rows.length || from === to ) {
			return;
		}
		const row = rows[ from ];
		form.setRows( ( current ) => moveRow( current, from, to ) );
		setAnnouncement(
			sprintf(
				/* translators: 1: status name, 2: new position, 3: number of statuses. */
				__( '%1$s moved to position %2$d of %3$d.', 'editorialorbit' ),
				row.label,
				to + 1,
				rows.length
			)
		);
	};

	const done = ( row ) => {
		if ( editing?.isNew ) {
			form.setRows( ( current ) => [
				...current,
				{ ...row, builtin: false, derived: false, task_count: 0 },
			] );
		} else {
			form.setRows( ( current ) =>
				current.map( ( item ) =>
					item.slug === row.slug
						? { ...item, label: row.label, color: row.color }
						: item
				)
			);
		}
		setEditing( null );
	};

	const remove = ( row ) => {
		if ( ! savedSlugs.includes( row.slug ) ) {
			// Added but not saved yet: just take it out.
			form.setRows( ( current ) =>
				current.filter( ( item ) => item.slug !== row.slug )
			);
			return;
		}
		setDeleting( row );
	};

	let body;
	if ( form.status === 'loading' ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading statuses', 'editorialorbit' ) }
			/>
		);
	} else if ( form.status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ form.load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError }
			</Banner>
		);
	} else {
		const rowErrors = Object.entries( form.errors.rows );
		body = (
			<>
				{ ( form.errors.general.length > 0 ||
					rowErrors.length > 0 ) && (
					<Banner kind="error" className="eo-statuses__errors">
						<ul>
							{ form.errors.general.map( ( message ) => (
								<li key={ message }>{ message }</li>
							) ) }
							{ rowErrors.map( ( [ slug, messages ] ) => (
								<li key={ slug }>
									{ sprintf(
										/* translators: 1: status name, 2: what's wrong. */
										__( '%1$s: %2$s', 'editorialorbit' ),
										rows.find(
											( row ) => row.slug === slug
										)?.label || slug,
										messages.join( ' ' )
									) }
								</li>
							) ) }
						</ul>
					</Banner>
				) }
				<div className="eo-statuses__scroll">
					<table className="eo-statuses__table">
						<caption className="eo-statuses__caption">
							{ __(
								'Statuses, in the order the board and menus use. Drag a row, or focus its handle and use the arrow keys, to move it.',
								'editorialorbit'
							) }
						</caption>
						<thead>
							<tr>
								<th
									scope="col"
									className="eo-statuses__handle-col"
								>
									<span className="eo-statuses__sr">
										{ __( 'Order', 'editorialorbit' ) }
									</span>
								</th>
								<th scope="col">
									{ __( 'Status', 'editorialorbit' ) }
								</th>
								<th
									scope="col"
									className="eo-statuses__meaning"
								>
									{ __( 'What it means', 'editorialorbit' ) }
								</th>
								<th scope="col" className="eo-statuses__type">
									{ __( 'Type', 'editorialorbit' ) }
								</th>
								<th scope="col" className="eo-statuses__count">
									{ __( 'Tasks', 'editorialorbit' ) }
								</th>
								<th scope="col">
									<span className="eo-statuses__sr">
										{ __( 'Actions', 'editorialorbit' ) }
									</span>
								</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( row, index ) => {
								const unsaved = ! savedSlugs.includes(
									row.slug
								);
								return (
									<tr
										key={ row.slug }
										className={ [
											'eo-statuses__row',
											dragFrom === index &&
												'eo-statuses__row--dragging',
											dragOver === index &&
												dragFrom !== index &&
												'eo-statuses__row--over',
											form.errors.rows[ row.slug ] &&
												'eo-statuses__row--invalid',
										]
											.filter( Boolean )
											.join( ' ' ) }
										draggable
										onDragStart={ ( event ) => {
											setDragFrom( index );
											event.dataTransfer.effectAllowed =
												'move';
											event.dataTransfer.setData(
												'text/plain',
												row.slug
											);
										} }
										onDragOver={ ( event ) => {
											event.preventDefault();
											setDragOver( index );
										} }
										onDrop={ ( event ) => {
											event.preventDefault();
											if ( dragFrom !== null ) {
												move( dragFrom, index );
											}
											setDragFrom( null );
											setDragOver( null );
										} }
										onDragEnd={ () => {
											setDragFrom( null );
											setDragOver( null );
										} }
									>
										<td className="eo-statuses__handle-col">
											<button
												type="button"
												className="eo-statuses__handle"
												aria-label={ sprintf(
													/* translators: 1: status name, 2: position, 3: number of statuses. */
													__(
														'Move %1$s, position %2$d of %3$d',
														'editorialorbit'
													),
													row.label,
													index + 1,
													rows.length
												) }
												aria-keyshortcuts="ArrowUp ArrowDown"
												onKeyDown={ ( event ) => {
													if (
														event.key === 'ArrowUp'
													) {
														event.preventDefault();
														move(
															index,
															index - 1
														);
													} else if (
														event.key ===
														'ArrowDown'
													) {
														event.preventDefault();
														move(
															index,
															index + 1
														);
													}
												} }
											>
												<span aria-hidden="true">
													⠿
												</span>
											</button>
										</td>
										<td>
											<Pill row={ row } />
										</td>
										<td className="eo-statuses__meaning">
											{ row.builtin
												? meaningOf( row.slug )
												: __(
														'Your own status.',
														'editorialorbit'
												  ) }
											{ row.slug === DERIVED && (
												<span className="eo-statuses__note">
													{ __(
														'Set by Ask for changes.',
														'editorialorbit'
													) }
												</span>
											) }
										</td>
										<td className="eo-statuses__type">
											{ row.builtin
												? __(
														'Built in',
														'editorialorbit'
												  )
												: __(
														'Yours',
														'editorialorbit'
												  ) }
											{ unsaved && (
												<span className="eo-statuses__note">
													{ __(
														'Not saved yet',
														'editorialorbit'
													) }
												</span>
											) }
										</td>
										<td className="eo-statuses__count">
											{ Number(
												row.task_count || 0
											).toLocaleString() }
										</td>
										<td className="eo-statuses__actions">
											<Button
												variant="link"
												size="sm"
												aria-label={ sprintf(
													/* translators: %s: status name. */
													__(
														'Change %s',
														'editorialorbit'
													),
													row.label
												) }
												onClick={ () =>
													setEditing( {
														row,
														isNew: unsaved,
													} )
												}
											>
												{ __(
													'Change',
													'editorialorbit'
												) }
											</Button>
											{ ! row.builtin && (
												<Button
													variant="link"
													size="sm"
													aria-label={ sprintf(
														/* translators: %s: status name. */
														__(
															'Delete %s',
															'editorialorbit'
														),
														row.label
													) }
													onClick={ () =>
														remove( row )
													}
												>
													{ __(
														'Delete',
														'editorialorbit'
													) }
												</Button>
											) }
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				</div>
				<p className="eo-statuses__sr" aria-live="polite">
					{ announcement }
				</p>
				<div className="eo-statuses__footer">
					<Button
						variant="secondary"
						onClick={ () =>
							setEditing( {
								row: {
									slug: '',
									label: '',
									color: NEW_COLOR,
									builtin: false,
								},
								isNew: true,
							} )
						}
					>
						{ __( 'Add a status', 'editorialorbit' ) }
					</Button>
				</div>
			</>
		);
	}

	return (
		<Fold
			title={ __( 'Statuses', 'editorialorbit' ) }
			summary={ form.status === 'ready' ? summary : undefined }
			persistKey="eorb-settings-general-statuses"
			headingLevel={ 2 }
			className="eo-general__fold eo-statuses"
		>
			<p className="eo-general__lead">
				{ __(
					'Every screen, filter and report uses these words. You can rename and recolour the built-in six, and add your own.',
					'editorialorbit'
				) }
			</p>
			{ body }
			{ editing && (
				<StatusDialog
					key={ editing.row.slug || 'new' }
					editing={ editing }
					rows={ rows }
					onClose={ () => setEditing( null ) }
					onDone={ done }
				/>
			) }
			{ deleting && (
				<DeleteDialog
					key={ deleting.slug }
					row={ deleting }
					saved={ saved }
					onClose={ () => setDeleting( null ) }
					onCount={ form.setCount }
					onDeleted={ ( slug, moved, target ) => {
						const label = deleting?.label || slug;
						const replacement = target?.label || '';
						form.removeSaved( slug );
						if ( moved > 0 && target ) {
							const into = saved.find(
								( row ) => row.slug === target.value
							);
							form.setCount(
								target.value,
								Number( into?.task_count || 0 ) + moved
							);
						}
						setDeleting( null );
						toast.show( {
							variant: 'success',
							message:
								moved > 0
									? sprintf(
											/* translators: 1: status name, 2: number of tasks, 3: status they moved to. */
											_n(
												'“%1$s” deleted. %2$d task moved to %3$s.',
												'“%1$s” deleted. %2$d tasks moved to %3$s.',
												moved,
												'editorialorbit'
											),
											label,
											moved,
											replacement
									  )
									: sprintf(
											/* translators: %s: status name. */
											__(
												'“%s” deleted.',
												'editorialorbit'
											),
											label
									  ),
						} );
					} }
				/>
			) }
		</Fold>
	);
}

export default StatusesFold;
