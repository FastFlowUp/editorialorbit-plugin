/**
 * Fold and FoldGroup (components/fold.md): progressive disclosure with a one-line summary
 * (ux-guidelines §4), built on Ariakit Disclosure.
 *
 * The header is `<hN><button aria-expanded aria-controls>` and the content a region
 * labelled by it. Closed content stays mounted but `hidden`, so form state survives;
 * `lazy` mounts it on first open. `persistKey` remembers the open state through the
 * provider's `storage` (user meta in the plugin). An invalid field inside a closed fold
 * opens it (the browser's `invalid` event). `disabled` keeps the header focusable with
 * `aria-disabled` so the summary (the reason) is read.
 */
import {
	Disclosure,
	DisclosureContent,
	useDisclosureStore,
} from '@ariakit/react';
import {
	createContext,
	forwardRef,
	useCallback,
	useContext,
	useEffect,
	useId,
	useRef,
	useState,
} from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useOrbitStorage } from '../../provider/OrbitProvider';
import { IconChevronDown, iconDefaults } from '../../icons';
import './Fold.css';

export interface FoldProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' > {
	/** Header label: a short noun ("Advanced"). */
	title: ReactNode;
	/** What's inside: "2 of 3 filled", "Score 74 · Good". */
	summary?: ReactNode;
	defaultOpen?: boolean;
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	/** Remembers the open state per user through `OrbitProvider storage`. */
	persistKey?: string;
	variant?: 'boxed' | 'plain';
	disabled?: boolean;
	/** Mounts the content on first open. */
	lazy?: boolean;
	headingLevel?: 2 | 3 | 4;
	/** Appended to `eo-fold`; the ref is forwarded to the root. */
	className?: string;
	children?: ReactNode;
}

interface GroupContextValue {
	openId: string | null;
	setOpenId: ( id: string | null ) => void;
}

const GroupContext = createContext< GroupContextValue | null >( null );

const storageKey = ( key: string ) => `fold:${ key }`;

export const Fold = forwardRef< HTMLDivElement, FoldProps >( function Fold(
	{
		title,
		summary,
		defaultOpen = false,
		open: openProp,
		onOpenChange,
		persistKey,
		variant = 'boxed',
		disabled = false,
		lazy = false,
		headingLevel = 3,
		className,
		children,
		...rest
	},
	ref
) {
	const storage = useOrbitStorage();
	const group = useContext( GroupContext );
	const id = useId();
	const [ inner, setInner ] = useState( () => {
		const saved = persistKey
			? storage.get( storageKey( persistKey ) )
			: null;
		return saved === null ? defaultOpen : saved === '1';
	} );

	let open = openProp ?? inner;
	if ( group ) {
		open = group.openId === id;
	}
	const mounted = useRef( open );
	if ( open ) {
		mounted.current = true;
	}

	const setOpen = useCallback(
		( next: boolean ) => {
			if ( disabled ) {
				return;
			}
			if ( group ) {
				group.setOpenId( next ? id : null );
			} else if ( openProp === undefined ) {
				setInner( next );
			}
			if ( persistKey ) {
				storage.set( storageKey( persistKey ), next ? '1' : '0' );
			}
			onOpenChange?.( next );
		},
		[ disabled, group, id, openProp, persistKey, storage, onOpenChange ]
	);

	// Invalid fields inside a closed fold force it open (fold.md "Error").
	const contentRef = useRef< HTMLDivElement >( null );
	useEffect( () => {
		if (
			! open &&
			contentRef.current?.querySelector( '[aria-invalid="true"]' )
		) {
			setOpen( true );
		}
	} );

	const store = useDisclosureStore( { open, setOpen } );
	const Heading = `h${ headingLevel }` as const;
	const buttonId = `${ id }-button`;

	return (
		<div
			ref={ ref }
			className={ cx( 'eo-fold', `eo-fold--${ variant }`, className ) }
			data-open={ open || undefined }
			data-disabled={ disabled || undefined }
			{ ...rest }
		>
			<Heading className="eo-fold__heading">
				<Disclosure
					store={ store }
					id={ buttonId }
					className="eo-fold__header"
					disabled={ disabled }
					accessibleWhenDisabled
				>
					<span className="eo-fold__title">{ title }</span>
					{ summary && (
						<span className="eo-fold__summary">{ summary }</span>
					) }
					<IconChevronDown
						{ ...iconDefaults }
						className="eo-fold__chevron"
					/>
				</Disclosure>
			</Heading>
			<DisclosureContent
				ref={ contentRef }
				store={ store }
				role="region"
				aria-labelledby={ buttonId }
				className="eo-fold__content"
				onInvalidCapture={ () => setOpen( true ) }
			>
				{ ! lazy || mounted.current ? children : null }
			</DisclosureContent>
		</div>
	);
} );

export interface FoldGroupProps extends HTMLAttributes< HTMLDivElement > {
	/** Accordion: opening one fold closes the others. */
	single?: boolean;
	className?: string;
	children?: ReactNode;
}

/** A stack of boxed folds, 16px apart; `single` makes it an accordion. */
export function FoldGroup( {
	single = false,
	className,
	children,
	...rest
}: FoldGroupProps ) {
	const [ openId, setOpenId ] = useState< string | null >( null );
	const body = (
		<div className={ cx( 'eo-fold-group', className ) } { ...rest }>
			{ children }
		</div>
	);
	return single ? (
		<GroupContext.Provider value={ { openId, setOpenId } }>
			{ body }
		</GroupContext.Provider>
	) : (
		body
	);
}
