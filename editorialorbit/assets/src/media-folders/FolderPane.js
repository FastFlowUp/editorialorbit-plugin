/**
 * The folder pane beside the Media Library grid, the list view and every `wp.media` browser
 * (SCR-LIB-01, SCR-LIB-06; EO-LIB-001, EO-LIB-002, EO-LIB-003, EO-LIB-005, EO-LIB-009):
 * All files, Unfiled, the folder tree with counts, Include subfolders, the status shortcuts
 * and the Labels and Rights filters. With `eorb_manage_library` folders can be created,
 * renamed and deleted, and files dropped on a folder or moved with "Move to folder".
 *
 * The host (a Backbone browser or the list view) is the `host` prop:
 * `{ filter, apply( filter ), selectedIds(), onSelection( fn ), hide( ids, to ), use( id ) }`.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Button,
	Dialog,
	FormField,
	IconButton,
	IconMore,
	IconPlus,
	Input,
	Menu,
	Select,
	Skeleton,
	Toggle,
	TreeList,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { folderStore, useFolders } from './store';
import {
	MAX_DEPTH,
	buildTree,
	flattenTree,
	folderPath,
	levelOf,
	withDescendants,
} from './tree';
import {
	DEFAULT_FILTER,
	STATUSES,
	folderOf,
	sourceFolder,
	staysInView,
	statusOf,
} from './query';
import { optimisticMove } from './move';
import { rightsOptions } from './asset';
import { readDrag, clearDrag, DRAG_TYPE } from './drag';
import { DuplicateNotice } from './DuplicateNotice';

const statusLabel = ( status ) =>
	( {
		expiring: __( 'Expiring soon', 'editorialorbit' ),
		expired: __( 'Expired', 'editorialorbit' ),
		archived: __( 'Archived', 'editorialorbit' ),
	} )[ status ] || status;

const number = ( value ) =>
	new Intl.NumberFormat( document.documentElement.lang || undefined ).format(
		value || 0
	);

/** Label terms per taxonomy, loaded once per page. */
let labelTerms = null;
function loadLabelTerms( labels ) {
	if ( ! labelTerms ) {
		labelTerms = Promise.all(
			labels.map( ( type ) =>
				apiFetch( {
					path: `/wp/v2/${ encodeURIComponent(
						type.taxonomy
					) }?per_page=100&orderby=name&_fields=id,name`,
				} ).then(
					( terms ) => ( { ...type, terms: terms || [] } ),
					() => ( { ...type, terms: [] } )
				)
			)
		);
	}
	return labelTerms;
}

/**
 * Name a new folder or rename one.
 *
 * @param {Object}   props
 * @param {Object}   props.request `{mode: 'create'|'rename', parent, folder}` or null.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onDone  `( folder, mode )`.
 */
function FolderNameDialog( { request, onClose, onDone } ) {
	const [ name, setName ] = useState( '' );
	useEffect( () => {
		setName( request?.mode === 'rename' ? request.folder.name : '' );
	}, [ request ] );
	if ( ! request ) {
		return null;
	}
	const rename = request.mode === 'rename';
	const submit = async () => {
		const trimmed = name.trim();
		if ( ! trimmed ) {
			throw new Error(
				__( 'Give the folder a name.', 'editorialorbit' )
			);
		}
		try {
			const folder = rename
				? await folderStore.rename( request.folder.id, trimmed )
				: await folderStore.create( trimmed, request.parent || 0 );
			onDone( folder, request.mode );
		} catch ( error ) {
			throw new Error(
				errorMessage(
					error,
					__( 'Couldn’t save the folder.', 'editorialorbit' )
				)
			);
		}
	};
	let description;
	if ( ! rename && request.parentName ) {
		description = sprintf(
			/* translators: %s: parent folder name. */
			__( 'Inside %s.', 'editorialorbit' ),
			request.parentName
		);
	}
	return (
		<Dialog
			open
			size="sm"
			onOpenChange={ ( open ) => ! open && onClose() }
			title={
				rename
					? __( 'Rename folder', 'editorialorbit' )
					: __( 'New folder', 'editorialorbit' )
			}
			description={ description }
			primaryAction={ {
				label: rename
					? __( 'Rename', 'editorialorbit' )
					: __( 'Create folder', 'editorialorbit' ),
				onAction: submit,
			} }
		>
			<FormField label={ __( 'Name', 'editorialorbit' ) } required>
				<Input
					value={ name }
					onChange={ setName }
					maxLength={ 200 }
					width="full"
				/>
			</FormField>
		</Dialog>
	);
}

/**
 * The pane.
 *
 * @param {Object} props
 * @param {Object} props.boot `window.editorialOrbitMediaFolders`.
 * @param {Object} props.host The host (see the file comment).
 */
export function FolderPane( { boot, host } ) {
	const { folders, total, unfiled, status } = useFolders();
	const [ filter, setFilterState ] = useState(
		host.filter || DEFAULT_FILTER
	);
	const [ expanded, setExpanded ] = useState( () => {
		const open = folderOf( host.filter || DEFAULT_FILTER );
		return open ? [ String( open ) ] : [];
	} );
	const [ naming, setNaming ] = useState( null );
	const [ selectedCount, setSelectedCount ] = useState( () =>
		host.selectedIds ? host.selectedIds().length : 0
	);
	const [ labels, setLabels ] = useState( [] );
	const [ dropTarget, setDropTarget ] = useState( null );
	const toast = useToast();
	const confirm = useConfirm();
	const rootRef = useRef( null );
	const canManage = !! boot.canManage;

	useEffect( () => {
		folderStore.load();
	}, [] );

	useEffect( () => {
		if ( ! boot.labels?.length ) {
			return;
		}
		let live = true;
		loadLabelTerms( boot.labels ).then(
			( types ) => live && setLabels( types )
		);
		return () => {
			live = false;
		};
	}, [ boot.labels ] );

	useEffect(
		() =>
			host.onSelection
				? host.onSelection( ( ids ) => setSelectedCount( ids.length ) )
				: undefined,
		[ host ]
	);

	// Keep the open folder's parents expanded.
	useEffect( () => {
		const open = folderOf( filter );
		if ( ! open || ! folders.length ) {
			return;
		}
		const byId = new Map( folders.map( ( f ) => [ f.id, f ] ) );
		const parents = [];
		let current = byId.get( byId.get( open )?.parent );
		while ( current && parents.length < MAX_DEPTH ) {
			parents.push( String( current.id ) );
			current = byId.get( current.parent );
		}
		if ( parents.some( ( id ) => ! expanded.includes( id ) ) ) {
			setExpanded( ( list ) => [
				...new Set( [ ...list, ...parents ] ),
			] );
		}
	}, [ filter, folders ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const setFilter = useCallback(
		( next ) => {
			setFilterState( next );
			host.apply( next );
		},
		[ host ]
	);

	const open = ( view ) =>
		setFilter( {
			...filter,
			view,
			// A status shortcut stands on its own; the other filters stay.
		} );

	const move = useCallback(
		async ( ids, to ) => {
			const name =
				to === 0
					? __( 'Unfiled', 'editorialorbit' )
					: folderPath( folderStore.getState().folders, to )
							.split( ' › ' )
							.pop();
			const outcome = await optimisticMove( {
				ids,
				to,
				from: sourceFolder( filter ),
				getState: folderStore.getState,
				setState: folderStore.setCounts,
				request: ( list, target ) => folderStore.move( list, target ),
				hide:
					host.hide &&
					! staysInView( filter, to, folderStore.getState().folders )
						? ( list ) => host.hide( list )
						: null,
			} );
			if ( outcome.ok ) {
				toast.show( {
					variant: 'success',
					message: sprintf(
						/* translators: 1: number of files, 2: folder name. */
						_n(
							'%1$s file moved to %2$s',
							'%1$s files moved to %2$s',
							outcome.moved,
							'editorialorbit'
						),
						number( outcome.moved ),
						name
					),
				} );
			} else {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						outcome.error,
						__( 'Couldn’t move the files.', 'editorialorbit' )
					),
				} );
			}
		},
		[ filter, host, toast ]
	);

	const removeFolder = async ( folder ) => {
		const flat = folderStore.getState().folders;
		const parent = flat.find( ( item ) => item.id === folder.parent );
		const files = folder.count_with_children;
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: folder name. */
				__( 'Delete “%s”?', 'editorialorbit' ),
				folder.name
			),
			description: parent
				? sprintf(
						/* translators: 1: number of files, 2: parent folder name. */
						_n(
							'Its %1$s file moves to %2$s. Files aren’t deleted.',
							'Its %1$s files move to %2$s. Files aren’t deleted.',
							files,
							'editorialorbit'
						),
						number( files ),
						parent.name
				  )
				: sprintf(
						/* translators: %s: number of files. */
						_n(
							'Its %s file becomes Unfiled. Files aren’t deleted.',
							'Its %s files become Unfiled. Files aren’t deleted.',
							files,
							'editorialorbit'
						),
						number( files )
				  ),
			confirmLabel: __( 'Delete folder', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		const gone = withDescendants( flat, folder.id );
		try {
			await folderStore.remove( folder.id );
			toast.show( {
				variant: 'success',
				message: __( 'Folder deleted', 'editorialorbit' ),
			} );
			if ( gone.includes( folderOf( filter ) ) ) {
				setFilter( {
					...filter,
					view: parent ? `folder:${ parent.id }` : 'all',
				} );
			} else if ( host.refresh ) {
				host.refresh();
			}
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t delete the folder.', 'editorialorbit' )
				),
			} );
		}
	};

	const items = useMemo( () => {
		const toNode = ( folder ) => ( {
			id: String( folder.id ),
			label: (
				<span
					className="eo-mf__name"
					data-eo-folder={ folder.id }
					data-drop-over={ dropTarget === folder.id || undefined }
				>
					{ folder.name }
				</span>
			),
			count: filter.subfolders
				? folder.count_with_children
				: folder.count,
			children: folder.children.length
				? folder.children.map( toNode )
				: undefined,
			trailing: canManage ? (
				// Menu items render in a portal, but React bubbles their clicks up this
				// tree to the row, which would open the folder: stop them here.
				// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
				<span onClick={ ( event ) => event.stopPropagation() }>
					<Menu
						placement="bottom-end"
						trigger={
							<IconButton
								icon={ IconMore }
								size="sm"
								label={ sprintf(
									/* translators: %s: folder name. */
									__( 'Actions for %s', 'editorialorbit' ),
									folder.name
								) }
							/>
						}
						items={ [
							{
								label: __(
									'New folder inside',
									'editorialorbit'
								),
								disabled: folder.level >= MAX_DEPTH,
								onSelect: () =>
									setNaming( {
										mode: 'create',
										parent: folder.id,
										parentName: folder.name,
									} ),
							},
							{
								label: __( 'Rename', 'editorialorbit' ),
								onSelect: () =>
									setNaming( { mode: 'rename', folder } ),
							},
							'separator',
							{
								label: __( 'Delete folder', 'editorialorbit' ),
								tone: 'danger',
								onSelect: () => removeFolder( folder ),
							},
						] }
					/>
				</span>
			) : undefined,
		} );
		return buildTree( folders ).map( toNode );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ folders, filter, canManage, dropTarget ] );

	// Drop files on a folder, Unfiled or All files (= keep, no move).
	const targetOf = ( event ) => {
		const element = event.target.closest?.(
			'.eo-tree__row, [data-eo-drop]'
		);
		if ( ! element || ! rootRef.current?.contains( element ) ) {
			return null;
		}
		if ( element.dataset.eoDrop !== undefined ) {
			return element.dataset.eoDrop === 'unfiled' ? 0 : null;
		}
		const id =
			element.querySelector( '[data-eo-folder]' )?.dataset.eoFolder;
		return id ? parseInt( id, 10 ) : null;
	};
	const dropHandlers = canManage
		? {
				onDragOver: ( event ) => {
					const to = targetOf( event );
					if (
						to === null ||
						! (
							event.dataTransfer?.types?.includes?.(
								DRAG_TYPE
							) || readDrag().length
						)
					) {
						return;
					}
					event.preventDefault();
					event.dataTransfer.dropEffect = 'move';
					setDropTarget( to );
				},
				onDragLeave: ( event ) => {
					if ( ! rootRef.current?.contains( event.relatedTarget ) ) {
						setDropTarget( null );
					}
				},
				onDrop: ( event ) => {
					const to = targetOf( event );
					setDropTarget( null );
					const ids = readDrag( event );
					clearDrag();
					if ( to === null || ! ids.length ) {
						return;
					}
					event.preventDefault();
					move( ids, to );
				},
		  }
		: {};

	const current = folderOf( filter );
	const currentStatus = statusOf( filter );
	const moveTargets = flattenTree( folders );
	const tree = buildTree( folders );

	const shortcut = ( view, label, count, drop ) => (
		<li>
			<button
				type="button"
				className="eo-mf__shortcut"
				aria-current={ filter.view === view || undefined }
				data-eo-drop={ drop }
				data-drop-over={
					drop === 'unfiled' && dropTarget === 0 ? true : undefined
				}
				onClick={ () => open( view ) }
			>
				<span className="eo-mf__shortcut-label">{ label }</span>
				{ count !== null && (
					<span className="eo-mf__count">{ number( count ) }</span>
				) }
			</button>
		</li>
	);

	return (
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- drop target; the keyboard path is "Move to folder".
		<div
			ref={ rootRef }
			className="eo-mf"
			data-context={ boot.screen }
			{ ...dropHandlers }
		>
			<DuplicateNotice host={ host } />
			<nav
				className="eo-mf__section"
				aria-label={ __( 'Library', 'editorialorbit' ) }
			>
				<ul className="eo-mf__shortcuts">
					{ shortcut(
						'all',
						__( 'All files', 'editorialorbit' ),
						status === 'ready' ? total : null
					) }
					{ shortcut(
						'unfiled',
						__( 'Unfiled', 'editorialorbit' ),
						status === 'ready' ? unfiled : null,
						'unfiled'
					) }
				</ul>
			</nav>

			<div className="eo-mf__section">
				<div className="eo-mf__caption">
					<span>{ __( 'Folders', 'editorialorbit' ) }</span>
					{ canManage && (
						<IconButton
							icon={ IconPlus }
							size="sm"
							label={ __( 'New folder', 'editorialorbit' ) }
							onClick={ () =>
								setNaming( {
									mode: 'create',
									parent:
										current &&
										levelOf( folders, current ) < MAX_DEPTH
											? current
											: 0,
									parentName:
										current &&
										levelOf( folders, current ) < MAX_DEPTH
											? folders.find(
													( f ) => f.id === current
											  )?.name
											: '',
								} )
							}
						/>
					) }
				</div>
				{ status === 'loading' && ! folders.length && (
					<div className="eo-mf__loading">
						<Skeleton />
						<Skeleton />
						<Skeleton />
					</div>
				) }
				{ status === 'error' && (
					<Banner kind="error">
						{ __( 'Couldn’t load folders.', 'editorialorbit' ) }{ ' ' }
						<Button
							variant="link"
							onClick={ () => folderStore.reload() }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					</Banner>
				) }
				{ status === 'ready' && ! tree.length && (
					<p className="eo-mf__empty">
						{ canManage
							? __(
									'No folders yet. Add one to sort your files.',
									'editorialorbit'
							  )
							: __( 'No folders yet.', 'editorialorbit' ) }
					</p>
				) }
				{ tree.length > 0 && (
					<TreeList
						items={ items }
						label={ __( 'Folders', 'editorialorbit' ) }
						expanded={ expanded }
						onExpandedChange={ setExpanded }
						current={ current ? String( current ) : undefined }
						selectionMode="single"
						selected={ current ? [ String( current ) ] : [] }
						onSelectedChange={ ( next ) => {
							if ( next[ 0 ] ) {
								open( `folder:${ next[ 0 ] }` );
							} else if ( current ) {
								// A second click keeps the folder open.
								open( `folder:${ current }` );
							}
						} }
						maxDepth={ MAX_DEPTH }
						className="eo-mf__tree"
					/>
				) }
				{ tree.length > 0 && (
					<Toggle
						size="sm"
						className="eo-mf__subfolders"
						label={ __( 'Include subfolders', 'editorialorbit' ) }
						checked={ filter.subfolders }
						onChange={ ( subfolders ) =>
							setFilter( { ...filter, subfolders } )
						}
					/>
				) }
			</div>

			<nav
				className="eo-mf__section"
				aria-label={ __( 'Status', 'editorialorbit' ) }
			>
				<div className="eo-mf__caption">
					<span>{ __( 'Status', 'editorialorbit' ) }</span>
				</div>
				<ul className="eo-mf__shortcuts">
					{ STATUSES.filter(
						( key ) => boot.statuses?.[ key ] !== undefined
					).map( ( key ) => (
						<li key={ key }>
							<button
								type="button"
								className="eo-mf__shortcut"
								aria-current={
									currentStatus === key || undefined
								}
								onClick={ () =>
									open(
										currentStatus === key
											? 'all'
											: `status:${ key }`
									)
								}
							>
								<span className="eo-mf__shortcut-label">
									{ statusLabel( key ) }
								</span>
								<span className="eo-mf__count">
									{ number( boot.statuses[ key ] ) }
								</span>
							</button>
						</li>
					) ) }
				</ul>
			</nav>

			<div className="eo-mf__section eo-mf__filters">
				{ labels.some( ( type ) => type.terms.length ) && (
					<Select
						variant="compact"
						size="sm"
						inlineLabel={ __( 'Labels', 'editorialorbit' ) }
						value={ filter.label }
						onChange={ ( label ) =>
							setFilter( { ...filter, label } )
						}
						options={ [
							{
								value: '',
								label: __( 'Any', 'editorialorbit' ),
							},
							...labels.flatMap( ( type ) =>
								type.terms.map( ( term ) => ( {
									value: `${ type.taxonomy }:${ term.id }`,
									label: term.name,
									group: type.name,
								} ) )
							),
						] }
					/>
				) }
				<Select
					variant="compact"
					size="sm"
					inlineLabel={ __( 'Rights', 'editorialorbit' ) }
					value={ filter.rights }
					onChange={ ( rights ) =>
						setFilter( { ...filter, rights } )
					}
					options={ [
						{ value: '', label: __( 'Any', 'editorialorbit' ) },
						...rightsOptions(),
					] }
				/>
			</div>

			{ canManage && host.selectedIds && selectedCount > 0 && (
				<div className="eo-mf__section eo-mf__bulk">
					<Menu
						width={ 240 }
						trigger={
							<Button variant="secondary" size="sm" fullWidth>
								{ sprintf(
									/* translators: %s: number of selected files. */
									_n(
										'Move %s file to folder',
										'Move %s files to folder',
										selectedCount,
										'editorialorbit'
									),
									number( selectedCount )
								) }
							</Button>
						}
						items={ [
							...moveTargets.map( ( folder ) => ( {
								id: `f${ folder.id }`,
								label: `${ '\u00A0\u00A0'.repeat(
									folder.level - 1
								) }${ folder.name }`,
								onSelect: () =>
									move( host.selectedIds(), folder.id ),
							} ) ),
							'separator',
							{
								id: 'unfiled',
								label: __( 'Unfiled', 'editorialorbit' ),
								onSelect: () => move( host.selectedIds(), 0 ),
							},
						] }
					/>
				</div>
			) }

			<FolderNameDialog
				request={ naming }
				onClose={ () => setNaming( null ) }
				onDone={ ( folder, mode ) => {
					setNaming( null );
					toast.show( {
						variant: 'success',
						message:
							mode === 'rename'
								? __( 'Folder renamed', 'editorialorbit' )
								: __( 'Folder created', 'editorialorbit' ),
					} );
					if ( mode === 'create' && folder.parent ) {
						setExpanded( ( list ) => [
							...new Set( [ ...list, String( folder.parent ) ] ),
						] );
					}
				} }
			/>
		</div>
	);
}
