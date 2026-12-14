/**
 * NewButton (M1-T64; EO-CORE-006, EO-PLAN-008, R48, R51f; SCR-CORE-04 "+ New"): the global
 * "+ New" menu in the EditorialOrbit header bar. Items: **Task** (`N`, quick create, then the
 * new task opens on Write), **Campaign** (`eorb_manage_campaigns`) and **Start from
 * template…** (EO-PLAN-029; with Campaign, so an Author sees Task only, TC-CORE-006g). A secondary button, so the page keeps its one primary.
 * Pressing `N` outside a text field opens it, unless the user turned single-key shortcuts
 * off (WCAG 2.1.4). Hidden when the user can't create anything.
 *
 *   <NewButton
 *     can={ { create_tasks: true, manage_campaigns: true } }
 *     urls={ { campaign: '…page=eorb-campaigns&new=1', template: '…page=eorb-settings&tab=templates' } }
 *   />
 *
 * Other bundles add items through `window.editorialOrbit.newButton.registerItem( {
 * id, label, icon?, href?, onSelect?, shortcut?, after? } )` before or after it mounts.
 */
import {
	cloneElement,
	useCallback,
	useEffect,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	IconCalendar,
	IconCopy,
	IconPlus,
	Menu,
	MenuButton,
	useOrbit,
} from '@editorialorbit/ui';
import { QuickCreateDialog } from './QuickCreate';

/**
 * A page-wide list of extra "+ New" items.
 *
 * @return {{registerItem: Function, unregisterItem: Function, subscribe: Function, getItems: Function}} Registry.
 */
export function createNewItemRegistry() {
	let items = [];
	const listeners = new Set();
	const notify = () => listeners.forEach( ( listener ) => listener() );
	return {
		registerItem( item ) {
			if ( ! item?.id || ! item.label ) {
				return;
			}
			items = [
				...items.filter( ( entry ) => entry.id !== item.id ),
				item,
			];
			notify();
		},
		unregisterItem( id ) {
			items = items.filter( ( entry ) => entry.id !== id );
			notify();
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		getItems: () => items,
	};
}

/**
 * The page's registry, shared through `window.editorialOrbit.newButton`.
 *
 * @return {ReturnType<typeof createNewItemRegistry>} Registry.
 */
export function newItemRegistry() {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	if ( ! root.newButton?.registerItem ) {
		const queued = Array.isArray( root.newButton?.queue )
			? root.newButton.queue
			: [];
		root.newButton = createNewItemRegistry();
		queued.forEach( ( item ) => root.newButton.registerItem( item ) );
	}
	return root.newButton;
}

/**
 * Whether a key press should open "+ New": `N` with no modifier, outside text fields.
 *
 * @param {KeyboardEvent} event Key event.
 * @return {boolean} True to open.
 */
export function isNewShortcut( event ) {
	if ( event.defaultPrevented || event.repeat ) {
		return false;
	}
	if ( event.ctrlKey || event.metaKey || event.altKey ) {
		return false;
	}
	if ( String( event.key ).toLowerCase() !== 'n' ) {
		return false;
	}
	const target = event.target;
	if ( ! target || typeof target.closest !== 'function' ) {
		return true;
	}
	if (
		target.isContentEditable ||
		target.closest(
			'input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="dialog"], [role="menu"], [role="listbox"], [role="combobox"]'
		)
	) {
		return false;
	}
	return true;
}

/**
 * The menu items for what this user may create.
 *
 * @param {Object}   args
 * @param {Object}   args.can      `{create_tasks, manage_campaigns}`.
 * @param {Object}   args.urls     `{campaign, template}`.
 * @param {Function} args.openTask Opens quick create.
 * @param {Array}    [args.extra]  Registered items.
 * @return {Array} Orbit UI Menu entries.
 */
export function newMenuItems( { can = {}, urls = {}, openTask, extra = [] } ) {
	const items = [];
	if ( can.create_tasks ) {
		items.push( {
			id: 'task',
			label: __( 'Task', 'editorialorbit' ),
			icon: IconPlus,
			shortcut: [ 'N' ],
			onSelect: openTask,
		} );
	}
	if ( can.manage_campaigns && urls.campaign ) {
		items.push( {
			id: 'campaign',
			label: __( 'Campaign', 'editorialorbit' ),
			icon: IconCalendar,
			href: urls.campaign,
		} );
	}
	const more = extra.filter(
		( item ) => ! items.some( ( entry ) => entry.id === item.id )
	);
	if (
		can.create_tasks &&
		can.manage_campaigns &&
		urls.template &&
		! more.some( ( item ) => item.id === 'template' )
	) {
		more.push( {
			id: 'template',
			label: __( 'Start from template…', 'editorialorbit' ),
			icon: IconCopy,
			href: urls.template,
		} );
	}
	if ( items.length && more.length ) {
		items.push( 'separator' );
	}
	return [ ...items, ...more.map( ( item ) => ( { ...item } ) ) ];
}

/**
 * @param {Object}      props
 * @param {Object}      props.can             `{create_tasks, manage_campaigns}`.
 * @param {Object}      [props.urls]          `{campaign, template}` links.
 * @param {Function}    [props.onTaskCreated] Called with the new task; by default the task
 *                                            opens on Write.
 * @param {JSX.Element} [props.trigger]       A custom trigger (the admin bar's button).
 * @param {Object}      [props.store]         Plan store for quick create.
 */
export function NewButton( {
	can = {},
	urls = {},
	onTaskCreated,
	trigger,
	store,
} ) {
	const { shortcutsEnabled } = useOrbit();
	const [ creating, setCreating ] = useState( false );
	const triggerRef = useRef( null );
	const registry = newItemRegistry();
	const extra = useSyncExternalStore(
		registry.subscribe,
		registry.getItems,
		registry.getItems
	);

	const openTask = useCallback( () => setCreating( true ), [] );
	const items = newMenuItems( { can, urls, openTask, extra } );

	useEffect( () => {
		if ( ! shortcutsEnabled || ! items.length ) {
			return undefined;
		}
		const onKey = ( event ) => {
			if ( isNewShortcut( event ) && triggerRef.current ) {
				event.preventDefault();
				// Open like the keyboard does, with Task focused, so Enter starts quick create.
				triggerRef.current.focus();
				triggerRef.current.dispatchEvent(
					new window.KeyboardEvent( 'keydown', {
						key: 'ArrowDown',
						bubbles: true,
					} )
				);
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ shortcutsEnabled, items.length ] );

	if ( ! items.length ) {
		return null;
	}

	const created = ( task ) => {
		if ( onTaskCreated ) {
			onTaskCreated( task );
			return;
		}
		if ( task?.page_url ) {
			const url = new URL( task.page_url, window.location.href );
			url.searchParams.set( 'tab', 'write' );
			window.location.assign( url.toString() );
		}
	};

	const label = __( 'New', 'editorialorbit' );
	const button = trigger ? (
		cloneElement( trigger, { ref: triggerRef, 'aria-keyshortcuts': 'N' } )
	) : (
		<MenuButton ref={ triggerRef } icon={ IconPlus } aria-keyshortcuts="N">
			{ label }
		</MenuButton>
	);

	return (
		<>
			<Menu
				trigger={ button }
				items={ items }
				width={ 248 }
				placement="bottom-end"
				aria-label={ label }
			/>
			{ can.create_tasks && (
				<QuickCreateDialog
					open={ creating }
					onOpenChange={ setCreating }
					onCreated={ created }
					store={ store }
				/>
			) }
		</>
	);
}

export default NewButton;
