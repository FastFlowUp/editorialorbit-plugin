/**
 * SideNav (components/side-nav.md): the grouped left navigation of the Settings page.
 *
 * A `nav` of links in the normal tab order: each group is an `h2` followed by a `ul`;
 * the current item has `aria-current="page"`. Only items the user can open are passed
 * in, and a group with none disappears. Under `collapseBelow` px it becomes one native
 * select labelled "Settings section", grouped with `optgroup` (EO-DS-008, TC-DS-008f).
 * `onNavigate` can call `event.preventDefault()` to ask about unsaved changes first.
 */
import { forwardRef, useEffect, useId, useState } from 'react';
import type {
	ChangeEvent,
	HTMLAttributes,
	MouseEvent,
	SyntheticEvent,
} from 'react';
import { cx } from '../../internal/cx';
import { IconChevronDown, iconDefaults } from '../../icons';
import { useLinkComponent, useMessages } from '../../provider/OrbitProvider';
import { Badge } from '../../primitives/Badge';
import { IconTile } from '../../primitives/IconTile';
import type { TileTint } from '../../primitives/IconTile';
import type { OrbitIcon } from '../../icons';
import './SideNav.css';

export interface SideNavItem {
	id: string;
	label: string;
	href: string;
	/** A quiet "Cloud" badge (features that run on EditorialOrbit Cloud). */
	cloud?: boolean;
	/** One nested level (Sites & feeds sub-pages), shown under the current item. */
	children?: SideNavItem[];
	/** A small pastel tile before the name: each Settings section has its own (R869). */
	icon?: OrbitIcon;
	tint?: TileTint;
}

export interface SideNavGroup {
	label: string;
	items: SideNavItem[];
}

export interface SideNavProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	groups: SideNavGroup[];
	currentId?: string;
	/** `aria-label` of the `nav`; "Settings" by default. */
	label?: string;
	/** Viewport width (px) under which it collapses to a select. */
	collapseBelow?: number;
	/** Called before navigating; `event.preventDefault()` stops it. */
	onNavigate?: ( id: string, event: SyntheticEvent ) => void;
	/** Appended to `eo-sidenav`; the ref is forwarded to the `nav`. */
	className?: string;
}

function useNarrow( below: number ): boolean {
	const query = `(max-width: ${ below - 1 }px)`;
	const [ narrow, setNarrow ] = useState(
		() =>
			typeof window !== 'undefined' &&
			typeof window.matchMedia === 'function' &&
			window.matchMedia( query ).matches
	);
	useEffect( () => {
		if ( typeof window.matchMedia !== 'function' ) {
			return;
		}
		const list = window.matchMedia( query );
		const update = () => setNarrow( list.matches );
		update();
		list.addEventListener( 'change', update );
		return () => list.removeEventListener( 'change', update );
	}, [ query ] );
	return narrow;
}

const contains = ( item: SideNavItem, id?: string ): boolean =>
	item.id === id ||
	!! item.children?.some( ( child ) => contains( child, id ) );

export const SideNav = forwardRef< HTMLElement, SideNavProps >(
	function SideNav(
		{
			groups,
			currentId,
			label,
			collapseBelow = 960,
			onNavigate,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const Link = useLinkComponent();
		const narrow = useNarrow( collapseBelow );
		const selectId = useId();
		const visible = groups.filter( ( group ) => group.items.length > 0 );
		const navLabel = label ?? messages.settingsNav;

		if ( narrow ) {
			const all = visible.flatMap( ( group ) =>
				group.items.flatMap( ( item ) => [
					item,
					...( item.children ?? [] ),
				] )
			);
			const onChange = ( event: ChangeEvent< HTMLSelectElement > ) => {
				const item = all.find(
					( entry ) => entry.id === event.target.value
				);
				if ( ! item ) {
					return;
				}
				onNavigate?.( item.id, event );
				if ( ! event.defaultPrevented ) {
					window.location.assign( item.href );
				}
			};
			return (
				<nav
					ref={ ref }
					aria-label={ navLabel }
					className={ cx(
						'eo-sidenav',
						'eo-sidenav--select',
						className
					) }
					{ ...rest }
				>
					<label
						htmlFor={ selectId }
						className="eo-sidenav__select-label"
					>
						{ messages.settingsSection }
					</label>
					<span className="eo-sidenav__select-box">
						<select
							id={ selectId }
							className="eo-sidenav__select"
							value={ currentId }
							onChange={ onChange }
						>
							{ visible.map( ( group ) => (
								<optgroup
									key={ group.label }
									label={ group.label }
								>
									{ group.items.flatMap( ( item ) => [
										<option
											key={ item.id }
											value={ item.id }
										>
											{ item.label }
										</option>,
										...( item.children ?? [] ).map(
											( child ) => (
												<option
													key={ child.id }
													value={ child.id }
												>
													{ `– ${ child.label }` }
												</option>
											)
										),
									] ) }
								</optgroup>
							) ) }
						</select>
						<IconChevronDown
							{ ...iconDefaults }
							className="eo-sidenav__chevron"
						/>
					</span>
				</nav>
			);
		}

		const renderItem = ( item: SideNavItem, nested = false ) => {
			const current = item.id === currentId;
			const open = item.children?.length && contains( item, currentId );
			return (
				<li key={ item.id } className="eo-sidenav__entry">
					<Link
						href={ item.href }
						aria-current={ current ? 'page' : undefined }
						className={ cx(
							'eo-sidenav__item',
							nested && 'eo-sidenav__item--nested'
						) }
						onClick={ ( event: MouseEvent ) =>
							onNavigate?.( item.id, event )
						}
					>
						{ item.icon && ! nested && (
							<IconTile
								icon={ item.icon }
								tint={ item.tint }
								size="sm"
								className="eo-sidenav__tile"
							/>
						) }
						<span className="eo-sidenav__label">
							{ item.label }
						</span>
						{ item.cloud && <Badge variant="cloud" size="sm" /> }
					</Link>
					{ open ? (
						<ul className="eo-sidenav__list">
							{ item.children?.map( ( child ) =>
								renderItem( child, true )
							) }
						</ul>
					) : null }
				</li>
			);
		};

		return (
			<nav
				ref={ ref }
				aria-label={ navLabel }
				className={ cx( 'eo-sidenav', className ) }
				{ ...rest }
			>
				{ visible.map( ( group ) => (
					<div key={ group.label } className="eo-sidenav__group">
						<h2 className="eo-sidenav__group-label">
							{ group.label }
						</h2>
						<ul className="eo-sidenav__list">
							{ group.items.map( ( item ) =>
								renderItem( item )
							) }
						</ul>
					</div>
				) ) }
			</nav>
		);
	}
);
