/**
 * The Plan toolbar's View ▾ menu (SCR-PLAN-09, EO-PLAN-015, R48): All tasks, then Pinned,
 * Team views and My views, then "Save current view…" and "Manage views". Choosing a view
 * shows it (layout, filters, search, sort, zoom; the URL gets `&saved={id}`); a view whose
 * filters no longer all exist opens without them and says so.
 *
 * Fills the free Plan page's slot (plan/saved-views/slot.js) and gets its ViewsMenuProps.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Menu,
	MenuButton,
	MenuGroup,
	MenuItem,
	MenuItemRadio,
	MenuNote,
	MenuSeparator,
	SkeletonRows,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { createApi, errorMessage } from '../common/api';
import { SAVED_PARAM, savedIdIn } from '../plan/saved-views/plan-state';
import { ManageViewsDialog } from './ManageViewsDialog';
import { ViewDialog } from './ViewDialog';
import {
	droppedNotice,
	groupViews,
	layoutLabels,
	matchesScreen,
	triggerLabel,
	usableState,
} from './saved-views';

/**
 * Put `saved` in (or out of) the URL without a new history entry.
 *
 * @param {number} id View ID, 0 to remove.
 */
const markSaved = ( id ) => {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( SAVED_PARAM, String( id ) );
	} else {
		url.searchParams.delete( SAVED_PARAM );
	}
	if ( url.toString() !== window.location.href ) {
		window.history.replaceState( window.history.state, '', url.toString() );
	}
};

/**
 * Roles that can open Plan, from SavedViewsScreen.php.
 *
 * @return {Array<{slug: string, name: string}>} Roles.
 */
const planRoles = () => {
	const roles = window.editorialOrbitSavedViews?.roles;
	return Array.isArray( roles ) ? roles : [];
};

/**
 * @param {Object}   props               ViewsMenuProps (plan/saved-views/slot.js).
 * @param {string}   props.view          Layout on screen.
 * @param {Array}    props.defs          FilterBar definitions.
 * @param {Object}   props.meta          `GET /tasks/filters`, or null.
 * @param {Object}   props.boot          Boot data.
 * @param {string}   props.initialSearch Query string the page opened with.
 * @param {Function} props.capture       `() => {view_type, state}`.
 * @param {Function} props.apply         `( view_type, state, id )`.
 */
export function SavedViewsMenu( {
	view,
	defs,
	meta,
	boot,
	initialSearch = '',
	capture,
	apply,
} ) {
	const api = useMemo( () => createApi( boot ), [ boot ] );
	const toast = useToast();
	const confirm = useConfirm();
	const roles = useMemo( planRoles, [] );
	const layouts = layoutLabels();
	const [ views, setViews ] = useState( [] );
	const [ status, setStatus ] = useState( 'loading' );
	const [ selectedId, setSelectedId ] = useState( () =>
		savedIdIn( window.location.search )
	);
	const [ dialog, setDialog ] = useState( null );
	const [ manageOpen, setManageOpen ] = useState(
		() => new URLSearchParams( initialSearch ).get( 'view' ) === 'saved'
	);
	const opened = useRef( false );

	const load = useCallback( async () => {
		setStatus( 'loading' );
		try {
			const data = await api( '/saved-views', {
				query: { namespace: 'plan' },
			} );
			setViews( Array.isArray( data ) ? data : [] );
			setStatus( 'ready' );
			return data;
		} catch ( error ) {
			setStatus( 'error' );
			return null;
		}
	}, [ api ] );

	// Show a view: its state minus filters that are gone, with a notice when any were.
	const show = useCallback(
		( saved ) => {
			const usable = usableState( saved, meta ? defs : [] );
			apply( saved.view_type, usable.state, saved.id );
			setSelectedId( saved.id );
			const notice = droppedNotice( usable.count );
			if ( notice ) {
				toast.show( { message: notice, duration: 10000 } );
			}
		},
		[ apply, defs, meta, toast ]
	);

	// First load. A link to `&saved={id}` without a layout (IA: `eorb-plan&saved={id}`)
	// opens that view; a link that carries the layout and filters is shown as it is.
	useEffect( () => {
		load().then( ( data ) => {
			if ( opened.current || ! Array.isArray( data ) ) {
				return;
			}
			opened.current = true;
			const params = new URLSearchParams( initialSearch );
			const id = savedIdIn( initialSearch );
			const found = data.find( ( item ) => item.id === id );
			if ( id && ! found ) {
				markSaved( 0 );
				setSelectedId( 0 );
			} else if ( found && ! params.get( 'view' ) ) {
				show( found );
			}
		} );
		// Once, on mount.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Back and Forward move between views.
	useEffect( () => {
		const sync = () => setSelectedId( savedIdIn( window.location.search ) );
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [] );

	const current = views.find( ( item ) => item.id === selectedId ) || null;
	const edited = current ? ! matchesScreen( current, capture() ) : false;
	const groups = groupViews( views );

	const replace = ( saved ) =>
		setViews( ( list ) => {
			const others = list.filter( ( item ) => item.id !== saved.id );
			return [ ...others, saved ];
		} );

	const onSaved = ( saved, created ) => {
		replace( saved );
		setDialog( null );
		if ( dialog?.mode === 'save' ) {
			setSelectedId( saved.id );
			markSaved( saved.id );
		}
		toast.show( {
			variant: 'success',
			message: created
				? __( 'View saved', 'editorialorbit' )
				: __( 'View updated', 'editorialorbit' ),
		} );
	};

	const actions = {
		pin: async ( item, on ) => {
			try {
				await api( `/saved-views/${ item.id }/pin`, {
					method: on ? 'PUT' : 'DELETE',
				} );
				replace( { ...item, pinned: on } );
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__(
							'Couldn’t pin the view. Try again.',
							'editorialorbit'
						)
					),
				} );
			}
		},
		edit: ( item ) => setDialog( { mode: 'edit', view: item } ),
		duplicate: async ( item ) => {
			try {
				const copy = await api( `/saved-views/${ item.id }/duplicate`, {
					method: 'POST',
				} );
				replace( copy );
				toast.show( {
					variant: 'success',
					message: __( 'View duplicated', 'editorialorbit' ),
					action: {
						label: __( 'Open', 'editorialorbit' ),
						onAction: () => {
							setManageOpen( false );
							show( copy );
						},
					},
				} );
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__(
							'Couldn’t duplicate the view. Try again.',
							'editorialorbit'
						)
					),
				} );
			}
		},
		remove: async ( item ) => {
			const sure = await confirm( {
				title: sprintf(
					/* translators: %s: saved view name. */
					__( 'Delete “%s”?', 'editorialorbit' ),
					item.name
				),
				description: item.is_shared
					? __(
							'It disappears for everyone it’s shared with. Tasks aren’t changed.',
							'editorialorbit'
					  )
					: __(
							'The view goes; tasks aren’t changed.',
							'editorialorbit'
					  ),
				confirmLabel: __( 'Delete', 'editorialorbit' ),
				tone: 'danger',
			} );
			if ( ! sure ) {
				return;
			}
			try {
				await api( `/saved-views/${ item.id }`, { method: 'DELETE' } );
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__(
							'Couldn’t delete the view. Try again.',
							'editorialorbit'
						)
					),
				} );
				return;
			}
			setViews( ( list ) =>
				list.filter( ( other ) => other.id !== item.id )
			);
			if ( item.id === selectedId ) {
				setSelectedId( 0 );
				markSaved( 0 );
			}
			toast.show( {
				message: __( 'View deleted', 'editorialorbit' ),
				onUndo: async () => {
					const back = await api( '/saved-views', {
						method: 'POST',
						data: {
							name: item.name,
							namespace: item.namespace || 'plan',
							view_type: item.view_type,
							state: item.state,
							shared_roles: item.shared_roles || [],
							shared_users: item.shared_users || [],
						},
					} );
					replace( back );
					if ( item.pinned ) {
						await api( `/saved-views/${ back.id }/pin`, {
							method: 'PUT',
						} );
						replace( { ...back, pinned: true } );
					}
				},
			} );
		},
	};

	const renderGroup = ( label, list ) =>
		list.length > 0 && (
			<MenuGroup label={ label }>
				{ list.map( ( item ) => (
					<MenuItemRadio
						key={ item.id }
						name="eorb-saved-view"
						value={ String( item.id ) }
						checked={ item.id === selectedId }
						hideOnClick
						onClick={ () => show( item ) }
						description={
							item.is_owner
								? undefined
								: sprintf(
										/* translators: %s: name of the person who shared the view. */
										__( 'Shared by %s', 'editorialorbit' ),
										item.owner?.name || ''
								  )
						}
					>
						<span className="eo-saved-views__row">
							<span className="eo-saved-views__name">
								{ item.name }
							</span>
							<span className="eo-saved-views__layout">
								{ layouts[ item.view_type ] || item.view_type }
							</span>
						</span>
					</MenuItemRadio>
				) ) }
			</MenuGroup>
		);

	return (
		<>
			<Menu
				placement="bottom-end"
				width={ 300 }
				className="eo-saved-views"
				trigger={
					<MenuButton size="sm" className="eo-plan__views">
						{ triggerLabel( current ) }
						{ edited && (
							<span className="eo-saved-views__edited">
								{ __( '(edited)', 'editorialorbit' ) }
							</span>
						) }
					</MenuButton>
				}
			>
				{ /* A choice like the views, so its check shares their column (R817). */ }
				<MenuItemRadio
					name="eorb-saved-view"
					value="0"
					checked={ ! selectedId }
					hideOnClick
					onClick={ () => {
						setSelectedId( 0 );
						apply( view, {}, 0 );
					} }
				>
					{ __( 'All tasks', 'editorialorbit' ) }
				</MenuItemRadio>
				<MenuSeparator />
				{ status === 'loading' && views.length === 0 && (
					<SkeletonRows
						rows={ 3 }
						rowHeight={ 32 }
						label={ __( 'Loading views', 'editorialorbit' ) }
						className="eo-saved-views__loading"
					/>
				) }
				{ status === 'error' && (
					<>
						<MenuNote>
							{ __(
								'Couldn’t load your views. Try again.',
								'editorialorbit'
							) }
						</MenuNote>
						<MenuItem onSelect={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</MenuItem>
					</>
				) }
				{ status === 'ready' && views.length === 0 && (
					<MenuNote>
						{ __( 'No saved views yet.', 'editorialorbit' ) }
					</MenuNote>
				) }
				{ renderGroup(
					__( 'Pinned', 'editorialorbit' ),
					groups.pinned
				) }
				{ renderGroup(
					__( 'Team views', 'editorialorbit' ),
					groups.team
				) }
				{ renderGroup(
					__( 'My views', 'editorialorbit' ),
					groups.mine
				) }
				{ views.length > 0 && <MenuSeparator /> }
				<MenuItem
					onSelect={ () =>
						setDialog( {
							mode: 'save',
							view: current?.is_owner ? current : null,
						} )
					}
				>
					{ __( 'Save current view…', 'editorialorbit' ) }
				</MenuItem>
				{ views.length > 0 && (
					<MenuItem onSelect={ () => setManageOpen( true ) }>
						{ __( 'Manage views', 'editorialorbit' ) }
					</MenuItem>
				) }
			</Menu>
			<ManageViewsDialog
				open={ manageOpen }
				onOpenChange={ setManageOpen }
				views={ [ ...groups.pinned, ...groups.team, ...groups.mine ] }
				roles={ roles }
				actions={ actions }
			/>
			<ViewDialog
				open={ !! dialog }
				onOpenChange={ ( open ) => ! open && setDialog( null ) }
				mode={ dialog?.mode || 'save' }
				view={ dialog?.view || null }
				capture={ capture }
				api={ api }
				roles={ roles }
				people={ meta?.users || [] }
				userId={ boot?.user?.id }
				onSaved={ onSaved }
			/>
		</>
	);
}
