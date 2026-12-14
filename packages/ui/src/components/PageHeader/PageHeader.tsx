/**
 * PageHeader (components/page-header.md): the top of every page. One `h1`, one plain
 * sentence saying what the page is for, and the page's actions with at most one
 * primary button, placed last (ux-guidelines §1.4, §5; EO-DS-008, TC-DS-008f).
 *
 * `editableTitle` makes the title a button (named by the title, described as "Rename task") that turns into a
 * labelled input: `Enter` saves, `Esc` cancels; a failed save reverts and shows a
 * Toast. `sticky` keeps it under the admin bar with a hairline once scrolled. In
 * strict mode a second page `h1` logs a development warning.
 */
import { forwardRef, useEffect, useId, useRef, useState } from 'react';
import type {
	HTMLAttributes,
	KeyboardEvent,
	ReactElement,
	ReactNode,
} from 'react';
import { cx } from '../../internal/cx';
import type { OrbitIcon } from '../../icons';
import { IconTile } from '../../primitives/IconTile';
import type { TileTint } from '../../primitives/IconTile';
import { messageOf } from '../../internal/overlay';
import { useMergedRef } from '../../internal/useMergedRef';
import { useOrbit } from '../../provider/OrbitProvider';
import { useToast } from '../../provider/feedback';
import type { ButtonProps } from '../../primitives/Button';
import { Breadcrumb } from '../Breadcrumb';
import type { BreadcrumbProps } from '../Breadcrumb';
import './PageHeader.css';

export const SECOND_H1_WARNING =
	'Orbit UI: More than one page heading (h1) on this screen. Keep one PageHeader per page.';

export interface PageHeaderEditableTitle {
	value: string;
	onSave: ( value: string ) => Promise< void >;
	/** The action's name: "Rename task" (the button's description and the input's label). */
	label: string;
}

export interface PageHeaderProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' > {
	/** The page's only `h1`. */
	title: ReactNode;
	/** One sentence with a full stop. */
	description?: ReactNode;
	breadcrumb?: BreadcrumbProps[ 'items' ];
	/** Status pill, ref, "Saved". */
	meta?: ReactNode;
	/** Secondary buttons and the More (⋯) menu. */
	actions?: ReactNode;
	/** At most one primary Button, rendered last. */
	primaryAction?: ReactElement< ButtonProps >;
	editableTitle?: PageHeaderEditableTitle;
	variant?: 'default' | 'task' | 'settings';
	/**
	 * The page's icon (an Orbit UI icon such as `IconCalendar`), drawn in the violet tile
	 * before the title on the top-level pages (R861). Decorative: the title names the page.
	 */
	icon?: OrbitIcon;
	/**
	 * A pastel tint for the icon (R869): Settings sections each have one. Without it the
	 * tile is the brand violet, for the top-level pages.
	 */
	tint?: TileTint;
	/** Sticks under the admin bar (task page, Plan). */
	sticky?: boolean;
	/** Appended to `eo-page-header`; the ref is forwarded to the `header`. */
	className?: string;
}

function EditableTitle( { value, onSave, label }: PageHeaderEditableTitle ) {
	const { messages } = useOrbit();
	const toast = useToast();
	const [ editing, setEditing ] = useState( false );
	const [ shown, setShown ] = useState( value );
	const [ draft, setDraft ] = useState( value );
	const inputRef = useRef< HTMLInputElement | null >( null );
	const buttonRef = useRef< HTMLButtonElement | null >( null );
	const refocus = useRef( false );
	const hintId = useId();

	useEffect( () => setShown( value ), [ value ] );
	useEffect( () => {
		if ( editing ) {
			inputRef.current?.focus();
			inputRef.current?.select();
		} else if ( refocus.current ) {
			refocus.current = false;
			buttonRef.current?.focus();
		}
	}, [ editing ] );

	const finish = ( save: boolean ) => {
		refocus.current = true;
		setEditing( false );
		const next = draft.trim();
		if ( ! save || ! next || next === shown ) {
			return;
		}
		const previous = shown;
		setShown( next );
		onSave( next ).catch( ( reason: unknown ) => {
			setShown( previous );
			toast.show( {
				variant: 'error',
				message: messageOf( reason ) || messages.renameFailed,
			} );
		} );
	};

	const onKeyDown = ( event: KeyboardEvent< HTMLInputElement > ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			finish( true );
		} else if ( event.key === 'Escape' ) {
			event.preventDefault();
			event.stopPropagation();
			finish( false );
		}
	};

	// The button is named by the title alone, so the heading reads as the title; the
	// action ("Rename task") is its description, kept outside the heading.
	return (
		<>
			<h1 className="eo-page-header__title">
				{ editing ? (
					<input
						ref={ inputRef }
						className="eo-page-header__title-input"
						aria-label={ label }
						value={ draft }
						onChange={ ( event ) => setDraft( event.target.value ) }
						onKeyDown={ onKeyDown }
						onBlur={ () => editing && finish( true ) }
					/>
				) : (
					<button
						ref={ buttonRef }
						type="button"
						className="eo-page-header__title-button"
						aria-describedby={ hintId }
						onClick={ () => {
							setDraft( shown );
							setEditing( true );
						} }
					>
						{ shown }
					</button>
				) }
			</h1>
			<span id={ hintId } className="eo-visually-hidden">
				{ label }
			</span>
		</>
	);
}

export const PageHeader = forwardRef< HTMLElement, PageHeaderProps >(
	function PageHeader(
		{
			title,
			icon: Icon,
			tint,
			description,
			breadcrumb,
			meta,
			actions,
			primaryAction,
			editableTitle,
			variant = 'default',
			sticky = false,
			className,
			...rest
		},
		forwardedRef
	) {
		const { warn } = useOrbit();
		const local = useRef< HTMLElement | null >( null );
		const ref = useMergedRef( forwardedRef, local );
		const sentinel = useRef< HTMLDivElement | null >( null );
		const [ stuck, setStuck ] = useState( false );

		useEffect( () => {
			const doc = local.current?.ownerDocument;
			if (
				doc &&
				doc.querySelectorAll( '.eo-page-header .eo-page-header__title' )
					.length > 1
			) {
				warn( SECOND_H1_WARNING );
			}
		}, [ warn ] );

		useEffect( () => {
			const marker = sentinel.current;
			if (
				! sticky ||
				! marker ||
				typeof IntersectionObserver === 'undefined'
			) {
				return;
			}
			const observer = new IntersectionObserver( ( [ entry ] ) =>
				setStuck( ! entry.isIntersecting )
			);
			observer.observe( marker );
			// Focused elements must never hide under the sticky header (WCAG 2.4.11).
			const header = local.current;
			const root = marker.ownerDocument.documentElement;
			const previous = root.style.scrollPaddingTop;
			if ( header ) {
				const top =
					parseFloat(
						header.ownerDocument.defaultView?.getComputedStyle(
							header
						).top ?? '0'
					) || 0;
				root.style.scrollPaddingTop = `${
					header.offsetHeight + top
				}px`;
			}
			return () => {
				observer.disconnect();
				root.style.scrollPaddingTop = previous;
			};
		}, [ sticky ] );

		// Settings save from the bar, so no primary here; a quiet link-out is fine (R281).
		const shownPrimary = variant === 'settings' ? null : primaryAction;
		const hasActions = actions || shownPrimary;
		return (
			<>
				{ sticky && (
					<div
						ref={ sentinel }
						className="eo-page-header__sentinel"
						aria-hidden="true"
					/>
				) }
				{ /* Not a banner landmark: the page header sits inside wp-admin's main
				region (axe landmark-banner-is-top-level), so `role="none"`. */ }
				<header
					ref={ ref }
					role="none"
					className={ cx(
						'eo-page-header',
						`eo-page-header--${ variant }`,
						sticky && 'eo-page-header--sticky',
						Icon && 'eo-page-header--with-icon',
						className
					) }
					data-stuck={ stuck || undefined }
					{ ...rest }
				>
					{ Icon && tint && (
						<IconTile
							icon={ Icon }
							tint={ tint }
							size="lg"
							className="eo-page-header__icon eo-page-header__icon--tint"
						/>
					) }
					{ Icon && ! tint && (
						<span
							className="eo-page-header__icon"
							aria-hidden="true"
						>
							<Icon
								size={ 22 }
								strokeWidth={ 1.75 }
								aria-hidden
							/>
						</span>
					) }
					{ breadcrumb && breadcrumb.length > 0 && (
						<Breadcrumb
							items={ breadcrumb }
							withCurrent={ variant !== 'task' }
							className="eo-page-header__breadcrumb"
						/>
					) }
					<div className="eo-page-header__row">
						<div className="eo-page-header__heading">
							{ editableTitle ? (
								<EditableTitle { ...editableTitle } />
							) : (
								<h1 className="eo-page-header__title">
									{ title }
								</h1>
							) }
							{ meta && (
								<div className="eo-page-header__meta">
									{ meta }
								</div>
							) }
						</div>
						{ hasActions && (
							<div className="eo-page-header__actions">
								{ actions }
								{ shownPrimary }
							</div>
						) }
					</div>
					{ description && (
						<p className="eo-page-header__description">
							{ description }
						</p>
					) }
				</header>
			</>
		);
	}
);
