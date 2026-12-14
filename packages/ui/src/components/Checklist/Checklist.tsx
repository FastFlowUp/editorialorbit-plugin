/**
 * Checklist and ChecklistItem (components/checklist.md): things that are done or still to
 * do, marked by the system, never ticked by people (use Checkbox for choices).
 *
 * `setup` is the Home card (title, "2 of 5 done", Dismiss, progress, one action per open
 * item); `check` is the Approval check (blocking and missing lines first, each with
 * "Go to field"); `compact` is the 28px list inside a step box. Every item carries hidden
 * status text ("Done", "Not done", "Missing", "Blocking"), so meaning never relies on the
 * mark's colour. A re-check that still finds problems is announced ("1 still missing").
 */
import {
	createContext,
	forwardRef,
	useContext,
	useEffect,
	useRef,
} from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { IconCheck, IconClose, iconDefaults } from '../../icons';
import {
	useAnnounce,
	useLinkComponent,
	useMessages,
} from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import type { OrbitMessages } from '../../provider/messages';
import { Button } from '../../primitives/Button';
import { ProgressBar } from '../../primitives/ProgressBar';
import { Skeleton } from '../../primitives/Skeleton';
import './Checklist.css';

export type ChecklistStatus =
	| 'done'
	| 'open'
	| 'missing'
	| 'blocking'
	| 'unavailable';

export type ChecklistVariant = 'setup' | 'check' | 'compact';

export interface ChecklistItemData {
	id: string;
	/** One sentence: "Add a featured image". */
	label: ReactNode;
	/** A second line: "Publish to blog.lumen.com too." */
	description?: ReactNode;
	status: ChecklistStatus;
	/** The one button of an open item ("Connect a site"). */
	action?: ReactNode;
	/** Where the item is fixed: "Go to field" in `check`/`compact`, the label in `setup`. */
	href?: string;
}

export interface ChecklistProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' | 'children' > {
	items: ChecklistItemData[];
	variant?: ChecklistVariant;
	/** Header of `setup` and `check` ("Set up EditorialOrbit", "Approval check"). */
	title?: ReactNode;
	/** Progress bar; `true` by default for `setup`. */
	showProgress?: boolean;
	/** `setup` only: the Dismiss text button. */
	onDismiss?: () => void;
	/** Checks running: skeleton marks, "Checking…", `aria-busy`. */
	busy?: boolean;
	/** Appended to `eo-checklist`; the ref is forwarded to the list. */
	className?: string;
}

const VariantContext = createContext< ChecklistVariant >( 'setup' );
const BusyContext = createContext( false );

const PROBLEM: ChecklistStatus[] = [ 'blocking', 'missing' ];

function statusText( status: ChecklistStatus, messages: OrbitMessages ) {
	switch ( status ) {
		case 'done':
			return messages.stepDone;
		case 'missing':
			return messages.checklistMissing;
		case 'blocking':
			return messages.checklistBlocking;
		case 'unavailable':
			return messages.unavailable;
		default:
			return messages.checklistOpen;
	}
}

export interface ChecklistItemProps
	extends Omit< HTMLAttributes< HTMLLIElement >, 'id' >,
		Omit< ChecklistItemData, 'id' > {
	id?: string;
}

/** One line of a Checklist; reads the variant from its Checklist. */
export const ChecklistItem = forwardRef< HTMLLIElement, ChecklistItemProps >(
	function ChecklistItem(
		{ label, description, status, action, href, className, ...rest },
		ref
	) {
		const messages = useMessages();
		const Link = useLinkComponent();
		const variant = useContext( VariantContext );
		const busy = useContext( BusyContext );
		const linkLabel = variant === 'setup' && href;
		const iconSize = variant === 'compact' ? 10 : 12;

		let mark: ReactNode = null;
		if ( status === 'done' ) {
			mark = (
				<IconCheck
					{ ...iconDefaults }
					size={ iconSize }
					strokeWidth={ 3 }
				/>
			);
		} else if ( status === 'blocking' ) {
			mark = (
				<IconClose
					{ ...iconDefaults }
					size={ iconSize }
					strokeWidth={ 3 }
				/>
			);
		}

		return (
			<li
				ref={ ref }
				className={ cx( 'eo-checklist__item', className ) }
				data-status={ status }
				{ ...rest }
			>
				{ busy ? (
					<Skeleton
						variant="circle"
						className="eo-checklist__mark eo-checklist__mark--loading"
					/>
				) : (
					<span className="eo-checklist__mark" aria-hidden="true">
						{ mark }
					</span>
				) }
				<span className="eo-checklist__text">
					<span className="eo-checklist__label">
						{ linkLabel ? (
							<Link href={ href } className="eo-checklist__link">
								{ label }
							</Link>
						) : (
							label
						) }
						{ ! busy && (
							<span className="eo-visually-hidden">
								{ `, ${ statusText( status, messages ) }` }
							</span>
						) }
					</span>
					{ description && (
						<span className="eo-checklist__description">
							{ description }
						</span>
					) }
					{ status === 'unavailable' && (
						<span className="eo-checklist__description">
							{ messages.unavailable }
						</span>
					) }
				</span>
				{ status !== 'done' && status !== 'unavailable' && (
					<span className="eo-checklist__end">
						{ href && variant !== 'setup' && (
							<Link href={ href } className="eo-checklist__link">
								{ messages.goToField }
							</Link>
						) }
						{ action }
					</span>
				) }
				{ status === 'done' && variant !== 'setup' && (
					<span className="eo-checklist__end" aria-hidden="true">
						{ messages.stepDone }
					</span>
				) }
			</li>
		);
	}
);

export const Checklist = forwardRef< HTMLOListElement, ChecklistProps >(
	function Checklist(
		{
			items,
			variant = 'setup',
			title,
			showProgress,
			onDismiss,
			busy = false,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const total = items.length;
		const done = items.filter( ( item ) => item.status === 'done' ).length;
		const problems = items.filter( ( item ) =>
			PROBLEM.includes( item.status )
		).length;

		// A re-check that still finds problems is announced (not the first render).
		const lastProblems = useRef< number | null >( null );
		useEffect( () => {
			if ( variant === 'setup' || busy ) {
				return;
			}
			if ( lastProblems.current !== null && problems ) {
				announce(
					formatMessage( messages.checklistMissingCount, {
						count: problems,
					} ),
					'polite'
				);
			}
			lastProblems.current = problems;
		}, [ variant, busy, problems, items, announce, messages ] );

		// `check` with nothing missing never renders: the action just runs.
		if ( variant === 'check' && ! busy && ! problems ) {
			return null;
		}

		const ordered =
			variant === 'check'
				? [
						...items.filter(
							( item ) => item.status === 'blocking'
						),
						...items.filter(
							( item ) => item.status === 'missing'
						),
						...items.filter(
							( item ) => ! PROBLEM.includes( item.status )
						),
				  ]
				: items;
		const complete = variant === 'setup' && total > 0 && done === total;
		const count = formatMessage( messages.checklistCount, {
			done,
			total,
		} );
		const progress =
			( showProgress ?? variant === 'setup' ) && total > 0 && ! complete;
		const hasHeader = variant !== 'compact' && ( title || onDismiss );
		const List = variant === 'setup' ? 'ol' : 'ul';

		return (
			<div
				className={ cx(
					'eo-checklist',
					`eo-checklist--${ variant }`,
					className
				) }
				aria-busy={ busy || undefined }
				{ ...rest }
			>
				{ hasHeader && (
					<div className="eo-checklist__header">
						{ title && (
							<h3 className="eo-checklist__title">{ title }</h3>
						) }
						<span className="eo-checklist__meta">
							{ variant === 'check' && busy && (
								<span>{ messages.checklistChecking }</span>
							) }
							{ variant === 'setup' && ! complete && (
								<span className="eo-checklist__count">
									{ count }
								</span>
							) }
							{ variant === 'setup' && onDismiss && (
								<Button
									variant="link"
									size="sm"
									onClick={ onDismiss }
								>
									{ messages.dismiss }
								</Button>
							) }
						</span>
					</div>
				) }
				{ progress && (
					<ProgressBar
						className="eo-checklist__progress"
						value={ done }
						max={ total }
						label={
							typeof title === 'string'
								? title
								: messages.progress
						}
						valueText={ count }
					/>
				) }
				{ complete ? (
					<p className="eo-checklist__complete">
						{ messages.checklistComplete }
					</p>
				) : (
					<VariantContext.Provider value={ variant }>
						<BusyContext.Provider value={ busy }>
							<List
								ref={ ref }
								className="eo-checklist__list"
								role="list"
							>
								{ ordered.map( ( { id, ...item } ) => (
									<ChecklistItem key={ id } { ...item } />
								) ) }
							</List>
						</BusyContext.Provider>
					</VariantContext.Provider>
				) }
			</div>
		);
	}
);
