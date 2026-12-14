/**
 * One collection (SCR-LIB-02 detail; EO-LIB-004, TC-LIB-004d…f): its files in order, drag (or
 * Space and the arrow keys) to reorder, ✕ to remove, Add files, Download zip, Edit and Delete
 * collection (files stay). Every change sends the whole ordered list with
 * `PUT /collections/{id}/items`; a failed save puts the old order back.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	EmptyState,
	IconBack,
	IconButton,
	IconClose,
	IconPlus,
	SkeletonText,
	useAnnounce,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import {
	CSS,
	MoveContext,
	SortableContext,
	closestCenter,
	isKeyboardStart,
	useSortable,
} from '@editorialorbit/ui/dnd';
import { errorMessage } from '../../common/api';
import { ExportButton } from '../ExportButton';
import { addPicked, filesCount, itemIds, moveItem } from '../model';
import { useExport } from '../useExport';
import { CollectionDialog } from './CollectionDialog';
import { FilePickerDialog, openMediaFrame } from './FilePicker';
import { FileTypeTile } from '../FileTypeTile';

/**
 * Six dots: the drag handle's mark.
 */
function GripIcon() {
	return (
		<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true">
			{ [ 4, 8, 12 ].map( ( y ) =>
				[ 6, 10 ].map( ( x ) => (
					<circle
						key={ `${ x }-${ y }` }
						cx={ x }
						cy={ y }
						r="1.2"
						fill="currentColor"
					/>
				) )
			) }
		</svg>
	);
}

/**
 * One file tile.
 *
 * @param {Object}   props
 * @param {Object}   props.item     `{attachment_id, thumb, title, mime}`.
 * @param {number}   props.index    Position, from 0.
 * @param {number}   props.count    Files in the collection.
 * @param {boolean}  props.canEdit  Show the handle and ✕.
 * @param {boolean}  props.held     Picked up with the keyboard.
 * @param {Function} props.onRemove Remove it.
 */
function FileTile( { item, index, count, canEdit, held, onRemove } ) {
	const {
		attributes,
		listeners,
		setNodeRef,
		setActivatorNodeRef,
		transform,
		transition,
		isDragging,
	} = useSortable( { id: item.attachment_id, disabled: ! canEdit } );
	const title =
		item.title ||
		sprintf(
			/* translators: %d: attachment ID. */
			__( 'File #%d', 'editorialorbit' ),
			item.attachment_id
		);
	const isImage = String( item.mime || '' ).startsWith( 'image/' );

	return (
		<li
			ref={ setNodeRef }
			className={ `eo-library__tile${
				isDragging || held ? ' is-moving' : ''
			}` }
			style={ {
				transform: CSS.Translate.toString( transform ),
				transition,
			} }
		>
			<div className="eo-library__tile-thumb">
				{ isImage && item.thumb ? (
					<img src={ item.thumb } alt="" loading="lazy" />
				) : (
					<FileTypeTile
						mime={ item.mime }
						name={ item.title }
						size="lg"
					/>
				) }
			</div>
			<div className="eo-library__tile-foot">
				{ canEdit && (
					<button
						type="button"
						ref={ setActivatorNodeRef }
						className="eo-library__handle"
						aria-label={ sprintf(
							/* translators: 1: file name, 2: position, 3: number of files. */
							__( 'Move %1$s, %2$d of %3$d', 'editorialorbit' ),
							title,
							index + 1,
							count
						) }
						{ ...attributes }
						{ ...listeners }
					>
						<GripIcon />
					</button>
				) }
				<span className="eo-library__tile-title" title={ title }>
					{ title }
				</span>
				{ canEdit && (
					<IconButton
						icon={ IconClose }
						size="sm"
						label={ sprintf(
							/* translators: %s: file name. */
							__( 'Remove %s from collection', 'editorialorbit' ),
							title
						) }
						onClick={ () => onRemove( item ) }
					/>
				) }
			</div>
		</li>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api       REST client.
 * @param {number}   props.id        Collection ID.
 * @param {boolean}  props.canEdit   May change collections.
 * @param {Function} props.onBack    Back to the list.
 * @param {Function} props.onChanged The list should reload.
 * @param {Function} props.onDenied  A write came back 403.
 */
export function CollectionDetail( {
	api,
	id,
	canEdit,
	onBack,
	onChanged,
	onDenied,
} ) {
	const toast = useToast();
	const confirm = useConfirm();
	const announce = useAnnounce();
	const zip = useExport( api );
	const [ collection, setCollection ] = useState( null );
	const [ items, setItems ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const [ editing, setEditing ] = useState( false );
	const [ picking, setPicking ] = useState( false );
	const [ heldId, setHeldId ] = useState( null );
	const beforeDrag = useRef( null );
	const byKeyboard = useRef( false );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const found = await api( `/collections/${ id }` );
			setCollection( found );
			setItems( Array.isArray( found?.items ) ? found.items : [] );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api, id ] );

	useEffect( () => {
		setCollection( null );
		load();
	}, [ load ] );

	/**
	 * Save the order and membership; put `previous` back when it fails.
	 *
	 * @param {Array}  next     New items.
	 * @param {Array}  previous Items before.
	 * @param {string} [done]   Toast after saving.
	 * @return {Promise<boolean>} Saved.
	 */
	const saveItems = async ( next, previous, done ) => {
		setItems( next );
		try {
			const saved = await api( `/collections/${ id }/items`, {
				method: 'PUT',
				data: { items: itemIds( next ) },
			} );
			if ( saved ) {
				setCollection( saved );
				if ( Array.isArray( saved.items ) ) {
					setItems( saved.items );
				}
			}
			if ( done ) {
				toast.show( { variant: 'success', message: done } );
			}
			onChanged();
			return true;
		} catch ( failure ) {
			setItems( previous );
			if ( Number( failure?.data?.status ) === 403 ) {
				onDenied();
			}
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
			return false;
		}
	};

	const remove = ( item ) => {
		const previous = items;
		const next = items.filter(
			( entry ) => entry.attachment_id !== item.attachment_id
		);
		saveItems( next, previous ).then( ( ok ) => {
			if ( ok ) {
				toast.show( {
					variant: 'undo',
					message: __( 'Removed from collection', 'editorialorbit' ),
					action: {
						label: __( 'Undo', 'editorialorbit' ),
						onAction: () => saveItems( previous, next ),
					},
				} );
			}
		} );
	};

	const addFiles = ( picked ) => {
		const next = addPicked( items, picked );
		if ( next.length === items.length ) {
			toast.show( {
				message: __(
					'Those files are in it already',
					'editorialorbit'
				),
			} );
			return;
		}
		saveItems(
			next,
			items,
			sprintf(
				/* translators: %s: "3 files". */
				__( 'Added %s', 'editorialorbit' ),
				filesCount( next.length - items.length )
			)
		);
	};

	const pickFiles = () => {
		if ( ! openMediaFrame( addFiles ) ) {
			setPicking( true );
		}
	};

	const removeCollection = async () => {
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: collection name. */
				__( 'Delete “%s”?', 'editorialorbit' ),
				collection?.name || ''
			),
			description: __(
				'Only the collection goes. Its files stay in the Library and in every other collection.',
				'editorialorbit'
			),
			confirmLabel: __(
				'Delete collection (files stay)',
				'editorialorbit'
			),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		try {
			await api( `/collections/${ id }`, { method: 'DELETE' } );
			toast.show( {
				variant: 'success',
				message: __( 'Collection deleted', 'editorialorbit' ),
			} );
			onChanged();
			onBack();
		} catch ( failure ) {
			if ( Number( failure?.data?.status ) === 403 ) {
				onDenied();
			}
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};

	const announceMove = ( list, movedId ) => {
		const index = list.findIndex(
			( item ) => item.attachment_id === movedId
		);
		announce(
			sprintf(
				/* translators: 1: position, 2: number of files. */
				__( 'Moved to %1$d of %2$d.', 'editorialorbit' ),
				index + 1,
				list.length
			)
		);
	};

	const onDragStart = ( event ) => {
		beforeDrag.current = items;
		byKeyboard.current = isKeyboardStart( event );
		if ( byKeyboard.current ) {
			setHeldId( event.active.id );
			announce(
				__(
					'Picked up. Use the arrow keys to move it, Space to drop it.',
					'editorialorbit'
				)
			);
		}
	};
	const onKeyboardMove = ( key ) => {
		if ( heldId === null ) {
			return;
		}
		const step = { up: -1, left: -1, down: 1, right: 1 }[ key ];
		if ( ! step ) {
			return;
		}
		setItems( ( current ) => {
			const from = current.findIndex(
				( item ) => item.attachment_id === heldId
			);
			return moveItem( current, from, from + step );
		} );
	};
	const onDragEnd = ( event ) => {
		const { active, over } = event;
		const previous = beforeDrag.current || items;
		beforeDrag.current = null;
		setHeldId( null );
		let next = items;
		if ( ! byKeyboard.current ) {
			if ( ! over || active.id === over.id ) {
				return;
			}
			next = moveItem(
				items,
				items.findIndex( ( item ) => item.attachment_id === active.id ),
				items.findIndex( ( item ) => item.attachment_id === over.id )
			);
		}
		byKeyboard.current = false;
		if ( itemIds( next ).join() === itemIds( previous ).join() ) {
			return;
		}
		announceMove( next, active.id );
		saveItems( next, previous );
	};
	const onDragCancel = () => {
		if ( beforeDrag.current ) {
			setItems( beforeDrag.current );
		}
		beforeDrag.current = null;
		byKeyboard.current = false;
		setHeldId( null );
		announce( __( 'Move cancelled.', 'editorialorbit' ) );
	};

	if ( error ) {
		return (
			<Banner
				kind="error"
				actions={
					<>
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
						<Button variant="tertiary" onClick={ onBack }>
							{ __( 'All collections', 'editorialorbit' ) }
						</Button>
					</>
				}
			>
				{ error }
			</Banner>
		);
	}

	if ( ! collection ) {
		return (
			<SkeletonText
				lines={ 6 }
				label={ __( 'Loading collection', 'editorialorbit' ) }
			/>
		);
	}

	return (
		<div className="eo-library__detail">
			<Button
				variant="link"
				icon={ IconBack }
				onClick={ onBack }
				className="eo-library__back"
			>
				{ __( 'All collections', 'editorialorbit' ) }
			</Button>
			<div className="eo-library__detail-head">
				<div className="eo-library__detail-title">
					<h2>{ collection.name }</h2>
					<span className="eo-library__muted">
						{ [
							filesCount( items.length ),
							collection.campaign?.title,
						]
							.filter( Boolean )
							.join( ' · ' ) }
					</span>
					{ collection.description && (
						<p className="eo-library__description">
							{ collection.description }
						</p>
					) }
				</div>
				<div className="eo-library__toolbar">
					{ canEdit && (
						<Button
							variant="primary"
							icon={ IconPlus }
							onClick={ pickFiles }
						>
							{ __( 'Add files', 'editorialorbit' ) }
						</Button>
					) }
					<ExportButton
						job={ zip }
						label={ __( 'Download zip', 'editorialorbit' ) }
						preparing={ __( 'Preparing zip…', 'editorialorbit' ) }
						ready={ __( 'Zip ready · Download', 'editorialorbit' ) }
						disabled={ ! items.length }
						onStart={ () =>
							zip.start( `/collections/${ id }/download` )
						}
					/>
					{ canEdit && (
						<>
							<Button
								variant="secondary"
								onClick={ () => setEditing( true ) }
							>
								{ __( 'Edit', 'editorialorbit' ) }
							</Button>
							<Button
								variant="danger-secondary"
								onClick={ removeCollection }
							>
								{ __( 'Delete', 'editorialorbit' ) }
							</Button>
						</>
					) }
				</div>
			</div>

			{ items.length ? (
				<>
					{ canEdit && (
						<p className="eo-library__muted eo-library__hint">
							{ __(
								'Drag files to change their order. With a keyboard, press Space on a handle, move with the arrow keys and press Space again.',
								'editorialorbit'
							) }
						</p>
					) }
					<MoveContext
						instructions={ __(
							'Press Space to pick up the file. Use the arrow keys to move it, Space to drop it, Escape to cancel.',
							'editorialorbit'
						) }
						onKeyboardMove={ onKeyboardMove }
						collisionDetection={ closestCenter }
						onDragStart={ onDragStart }
						onDragEnd={ onDragEnd }
						onDragCancel={ onDragCancel }
					>
						<SortableContext items={ itemIds( items ) }>
							<ul
								className="eo-library__grid"
								aria-label={ sprintf(
									/* translators: %s: collection name. */
									__( 'Files in %s', 'editorialorbit' ),
									collection.name
								) }
							>
								{ items.map( ( item, index ) => (
									<FileTile
										key={ item.attachment_id }
										item={ item }
										index={ index }
										count={ items.length }
										canEdit={ canEdit }
										held={ heldId === item.attachment_id }
										onRemove={ remove }
									/>
								) ) }
							</ul>
						</SortableContext>
					</MoveContext>
				</>
			) : (
				<EmptyState
					size="inline"
					illustration="empty-library"
					message={ __(
						'No files in this collection yet.',
						'editorialorbit'
					) }
				/>
			) }

			<CollectionDialog
				open={ editing }
				onOpenChange={ setEditing }
				api={ api }
				collection={ collection }
				onSaved={ ( saved ) => {
					setCollection( ( current ) => ( {
						...current,
						...saved,
					} ) );
					onChanged();
				} }
			/>
			<FilePickerDialog
				open={ picking }
				onOpenChange={ setPicking }
				onSelect={ addFiles }
			/>
		</div>
	);
}
