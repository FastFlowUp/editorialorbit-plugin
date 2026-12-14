/**
 * StepsList and StepsListItem (components/steps-list.md): the vertical list of a task's
 * steps (R40b, R48 "Steps"): who does each step, when, and its state. The current step is
 * expanded with its requirements and actions (`renderDetail`). `template` shows a
 * workflow without run state (builder preview); `compact` is one line per step.
 *
 * An `ol` labelled "Steps"; the current item has `aria-current="step"`; each marker has
 * hidden state text ("Done", "Current step", "Needs changes"), so meaning never relies on
 * colour (TC-DS-008d). Step headers are disclosure buttons; one step is open at a time.
 * When the current step moves on, "Next: Publish, Maya Chen" is announced.
 */
import {
	createContext,
	forwardRef,
	useContext,
	useEffect,
	useId,
	useRef,
	useState,
} from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { IconCheck, iconDefaults } from '../../icons';
import {
	useAnnounce,
	useDateAdapter,
	useMessages,
} from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import type { OrbitMessages } from '../../provider/messages';
import { Avatar } from '../../primitives/Avatar';
import { Skeleton } from '../../primitives/Skeleton';
import './StepsList.css';

export type StepState =
	| 'done'
	| 'current'
	| 'upcoming'
	| 'sent-back'
	| 'skipped'
	| 'not-needed';

export interface StepAssignee {
	name: string;
	/** User or team ID (seeds the avatar tint). */
	id?: number | string;
	kind?: 'person' | 'team';
}

export interface Step {
	id: string;
	name: string;
	state: StepState;
	assignee?: StepAssignee;
	/** ISO date or date-time; shown in the site's date format. */
	due?: string;
	completedAt?: string;
	/** A plain-words hint: "Waiting for Priya", "Skipped: not a product post". */
	note?: ReactNode;
}

export type StepsListVariant = 'run' | 'template' | 'compact';

export interface StepsListProps
	extends Omit< HTMLAttributes< HTMLOListElement >, 'children' > {
	steps: Step[];
	variant?: StepsListVariant;
	/** Defaults to the first `current` step. */
	currentId?: string;
	/** Requirements and actions of the expanded step. */
	renderDetail?: ( step: Step ) => ReactNode;
	/** Collapsed steps open their (read-only) detail on click. */
	expandable?: boolean;
	/** Loading (no steps yet: three skeleton rows) or a transition running. */
	busy?: boolean;
	/** Appended to `eo-steps-list`; the ref is forwarded to the `ol`. */
	className?: string;
}

interface ListContextValue {
	variant: StepsListVariant;
	openId: string | null;
	setOpenId: ( id: string | null ) => void;
	renderDetail?: ( step: Step ) => ReactNode;
	expandable: boolean;
	currentId?: string;
}

const ListContext = createContext< ListContextValue >( {
	variant: 'run',
	openId: null,
	setOpenId: () => {},
	expandable: false,
} );

function stateText( state: StepState, messages: OrbitMessages ) {
	switch ( state ) {
		case 'done':
			return messages.stepDone;
		case 'current':
			return messages.stepCurrent;
		case 'sent-back':
			return messages.stepNeedsChanges;
		case 'skipped':
			return messages.stepSkipped;
		case 'not-needed':
			return messages.stepNotNeeded;
		default:
			return messages.stepNotStarted;
	}
}

/** Visible tags for states that colour alone can't carry. */
const TAGGED: StepState[] = [ 'sent-back', 'skipped', 'not-needed' ];

export interface StepsListItemProps
	extends Omit< HTMLAttributes< HTMLLIElement >, 'id' > {
	step: Step;
	/** 1-based position, shown in the marker. */
	index: number;
}

/** One step of a StepsList (rendered by StepsList from `steps`). */
export const StepsListItem = forwardRef< HTMLLIElement, StepsListItemProps >(
	function StepsListItem( { step, index, className, ...rest }, ref ) {
		const messages = useMessages();
		const dates = useDateAdapter();
		const {
			variant,
			openId,
			setOpenId,
			renderDetail,
			expandable,
			currentId,
		} = useContext( ListContext );
		const detailId = useId();
		const isCurrent = step.id === currentId;
		const state = variant === 'template' ? 'upcoming' : step.state;
		const canOpen = variant === 'run' && expandable && !! renderDetail;
		const open = canOpen && openId === step.id;

		const date = step.completedAt ?? step.due;
		const meta =
			variant === 'template' ? null : (
				<span className="eo-steps-list__meta">
					{ step.assignee && (
						<span className="eo-steps-list__assignee">
							<Avatar
								name={ step.assignee.name }
								id={ step.assignee.id }
								kind={ step.assignee.kind }
								size="xs"
								decorative
							/>
							{ step.assignee.name }
						</span>
					) }
					{ variant === 'run' && step.note && (
						<span className="eo-steps-list__note">
							{ step.note }
						</span>
					) }
					{ variant === 'run' && date && (
						<span className="eo-steps-list__date">
							{ dates.format( date ) }
						</span>
					) }
				</span>
			);

		const heading = (
			<>
				<span className="eo-steps-list__name">
					{ step.name }
					<span className="eo-visually-hidden">
						{ `, ${ stateText( state, messages ) }` }
					</span>
				</span>
				{ TAGGED.includes( state ) && (
					<span className="eo-steps-list__tag" aria-hidden="true">
						{ stateText( state, messages ) }
					</span>
				) }
			</>
		);

		return (
			<li
				ref={ ref }
				className={ cx( 'eo-steps-list__step', className ) }
				data-state={ state }
				data-open={ open || undefined }
				aria-current={
					isCurrent && variant !== 'template' ? 'step' : undefined
				}
				{ ...rest }
			>
				<span className="eo-steps-list__marker" aria-hidden="true">
					{ state === 'done' ? (
						<IconCheck
							{ ...iconDefaults }
							size={ 13 }
							strokeWidth={ 2.5 }
						/>
					) : (
						index
					) }
				</span>
				<div className="eo-steps-list__body">
					{ canOpen ? (
						<button
							type="button"
							className="eo-steps-list__header"
							aria-expanded={ open }
							aria-controls={ detailId }
							onClick={ () => setOpenId( open ? null : step.id ) }
						>
							<span className="eo-steps-list__title">
								{ heading }
							</span>
							{ meta }
						</button>
					) : (
						<div className="eo-steps-list__header">
							<span className="eo-steps-list__title">
								{ heading }
							</span>
							{ meta }
						</div>
					) }
					{ canOpen && (
						<div
							id={ detailId }
							className="eo-steps-list__detail"
							hidden={ ! open }
						>
							{ open && renderDetail?.( step ) }
						</div>
					) }
				</div>
			</li>
		);
	}
);

export const StepsList = forwardRef< HTMLOListElement, StepsListProps >(
	function StepsList(
		{
			steps,
			variant = 'run',
			currentId: currentIdProp,
			renderDetail,
			expandable = true,
			busy = false,
			className,
			'aria-label': ariaLabel,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const currentId =
			currentIdProp ??
			steps.find( ( step ) => step.state === 'current' )?.id;
		const [ openId, setOpenId ] = useState< string | null >(
			currentId ?? null
		);

		// The current step moved on: open it and announce who is next.
		const lastCurrent = useRef( currentId );
		useEffect( () => {
			if ( lastCurrent.current === currentId ) {
				return;
			}
			lastCurrent.current = currentId;
			setOpenId( currentId ?? null );
			const next = steps.find( ( step ) => step.id === currentId );
			if ( next && variant !== 'template' ) {
				announce(
					formatMessage( messages.stepNext, {
						step: next.assignee
							? `${ next.name }, ${ next.assignee.name }`
							: next.name,
					} ),
					'polite'
				);
			}
		}, [ currentId, steps, variant, announce, messages ] );

		const label = ariaLabel ?? messages.steps;

		if ( ! steps.length ) {
			if ( busy ) {
				return (
					<div
						className={ cx(
							'eo-steps-list',
							'eo-steps-list--loading',
							className
						) }
						aria-busy="true"
					>
						<span className="eo-visually-hidden">
							{ messages.loading }
						</span>
						{ [ 0, 1, 2 ].map( ( row ) => (
							<div
								className="eo-steps-list__skeleton"
								key={ row }
							>
								<Skeleton variant="circle" width={ 24 } />
								<Skeleton width={ `${ 60 - row * 12 }%` } />
							</div>
						) ) }
					</div>
				);
			}
			return (
				<p className={ cx( 'eo-steps-list__empty', className ) }>
					{ messages.stepsEmpty }
				</p>
			);
		}

		return (
			<ListContext.Provider
				value={ {
					variant,
					openId,
					setOpenId,
					renderDetail,
					expandable,
					currentId,
				} }
			>
				<ol
					ref={ ref }
					aria-label={ label }
					aria-busy={ busy || undefined }
					className={ cx(
						'eo-steps-list',
						`eo-steps-list--${ variant }`,
						className
					) }
					{ ...rest }
				>
					{ steps.map( ( step, index ) => (
						<StepsListItem
							key={ step.id }
							step={ step }
							index={ index + 1 }
						/>
					) ) }
				</ol>
			</ListContext.Provider>
		);
	}
);
