/**
 * Stepper (components/stepper.md): where someone is in a short, linear setup (two to five
 * steps): the onboarding wizard, Add a site, single sign-on setup. Task steps use
 * StepsList instead.
 *
 * A `nav` with an `ol`; the current step has `aria-current="step"`; every step has hidden
 * status text ("Completed", "Not started"). Completed steps are buttons ("Go back to
 * Address") when `onStepSelect` is given; upcoming steps are never clickable (linear).
 * Under 600px of width the list folds to "Step 2 of 4 · Features" (container query).
 */
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { IconCheck, iconDefaults } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import type { OrbitMessages } from '../../provider/messages';
import { Badge } from '../../primitives/Badge';
import { Spinner } from '../../primitives/Spinner';
import './Stepper.css';

export type StepperStatus =
	| 'done'
	| 'current'
	| 'upcoming'
	| 'error'
	| 'unavailable';

export interface StepperStepData {
	id: string;
	/** One or two words: "Address", "Defaults". */
	label: string;
	optional?: boolean;
	/** Derived from `current` when left out. */
	status?: StepperStatus;
	/** Why an `unavailable` step can't be used ("Turned off"); left out, it says "Not available". */
	unavailableNote?: string;
}

export interface StepperProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	steps: StepperStepData[];
	/** The current step's id. */
	current: string;
	/** Completed steps become "Go back to …" buttons. */
	onStepSelect?: ( id: string ) => void;
	orientation?: 'horizontal' | 'vertical';
	/** Accessible name of the `nav`; defaults to "Progress". */
	label?: string;
	/** The current step's request is running: its marker becomes a spinner. */
	busy?: boolean;
	/** Appended to `eo-stepper`; the ref is forwarded to the `ol`. */
	className?: string;
}

/** The status of each step, from `current` unless a step sets its own. */
export function stepperStatuses(
	steps: StepperStepData[],
	current: string
): StepperStatus[] {
	const currentIndex = steps.findIndex( ( step ) => step.id === current );
	return steps.map( ( step, index ) => {
		if ( step.status ) {
			return step.status;
		}
		if ( index === currentIndex ) {
			return 'current';
		}
		return currentIndex >= 0 && index < currentIndex ? 'done' : 'upcoming';
	} );
}

function hiddenStatus( status: StepperStatus, messages: OrbitMessages ) {
	switch ( status ) {
		case 'done':
			return messages.stepCompleted;
		case 'current':
			return messages.stepCurrent;
		case 'error':
			return messages.stepError;
		case 'unavailable':
			// The visible badge says "Not available" (or the note).
			return '';
		default:
			return messages.stepNotStarted;
	}
}

export interface StepperStepProps extends HTMLAttributes< HTMLLIElement > {
	label: string;
	status: StepperStatus;
	/** 1-based, shown in the vertical marker. */
	index: number;
	optional?: boolean;
	busy?: boolean;
	onSelect?: () => void;
	/** See `StepperStepData.unavailableNote`. */
	unavailableNote?: string;
}

/** One step of a Stepper (rendered by Stepper from `steps`). */
export function StepperStep( {
	label,
	status,
	index,
	optional,
	busy,
	onSelect,
	unavailableNote,
	className,
	...rest
}: StepperStepProps ) {
	const messages = useMessages();
	let marker: ReactNode = (
		<span className="eo-stepper__number">{ index }</span>
	);
	if ( status === 'done' ) {
		marker = (
			<IconCheck { ...iconDefaults } size={ 12 } strokeWidth={ 3 } />
		);
	} else if ( status === 'error' ) {
		marker = <span className="eo-stepper__number">!</span>;
	} else if ( status === 'current' && busy ) {
		marker = <Spinner size="sm" />;
	}
	const content = (
		<>
			<span className="eo-stepper__marker" aria-hidden="true">
				{ marker }
			</span>
			<span className="eo-stepper__label">
				{ label }
				{ optional && (
					<span className="eo-stepper__optional">
						{ ` ${ messages.optional }` }
					</span>
				) }
			</span>
			{ status === 'unavailable' &&
				( unavailableNote ? (
					<Badge>{ unavailableNote }</Badge>
				) : (
					<Badge>{ messages.unavailable }</Badge>
				) ) }
			{ status !== 'unavailable' && (
				<span className="eo-visually-hidden">
					{ `, ${ hiddenStatus( status, messages ) }` }
				</span>
			) }
		</>
	);
	return (
		<li
			className={ cx( 'eo-stepper__step', className ) }
			data-status={ status }
			aria-current={ status === 'current' ? 'step' : undefined }
			{ ...rest }
		>
			{ status === 'done' && onSelect ? (
				<button
					type="button"
					className="eo-stepper__item eo-stepper__item--button"
					aria-label={ formatMessage( messages.stepGoBack, {
						label,
					} ) }
					onClick={ onSelect }
				>
					{ content }
				</button>
			) : (
				<span className="eo-stepper__item">{ content }</span>
			) }
		</li>
	);
}

export const Stepper = forwardRef< HTMLOListElement, StepperProps >(
	function Stepper(
		{
			steps,
			current,
			onStepSelect,
			orientation = 'horizontal',
			label,
			busy = false,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const statuses = stepperStatuses( steps, current );
		const currentIndex = steps.findIndex( ( step ) => step.id === current );
		const currentStep = steps[ currentIndex ];

		return (
			<nav
				aria-label={ label ?? messages.progress }
				className={ cx(
					'eo-stepper',
					`eo-stepper--${ orientation }`,
					className
				) }
				aria-busy={ busy || undefined }
				{ ...rest }
			>
				<ol ref={ ref } className="eo-stepper__list">
					{ steps.map( ( step, index ) => (
						<StepperStep
							key={ step.id }
							label={ step.label }
							status={ statuses[ index ] }
							index={ index + 1 }
							optional={ step.optional }
							unavailableNote={ step.unavailableNote }
							busy={ busy }
							onSelect={
								onStepSelect
									? () => onStepSelect( step.id )
									: undefined
							}
						/>
					) ) }
				</ol>
				{ currentStep && (
					<p className="eo-stepper__counter">
						{ formatMessage( messages.stepCounter, {
							current: currentIndex + 1,
							total: steps.length,
						} ) }
						{ ` · ${ currentStep.label }` }
					</p>
				) }
			</nav>
		);
	}
);
