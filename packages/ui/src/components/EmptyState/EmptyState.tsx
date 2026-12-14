/**
 * EmptyState (components/empty-state.md, patterns/empty-states.md): one sentence that
 * says what will appear here, plus at most one action that makes it appear
 * (ux-guidelines §7, EO-DS-006).
 *
 * `action` takes one element, so passing two is a TypeScript error (TC-DS-006g); a
 * Fragment with several buttons is caught by a development warning.
 * `size="page"` centres the illustration, sentence and button on the canvas;
 * `kind="filtered"` defaults the sentence and a Clear filters button and announces the
 * empty result; `kind="done"` is one plain line with no button.
 */
import {
	Children,
	Fragment,
	forwardRef,
	isValidElement,
	useEffect,
} from 'react';
import type { HTMLAttributes, ReactElement, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useOrbit } from '../../provider/OrbitProvider';
import { Button } from '../../primitives/Button';
import { Illustration } from './Illustration';
import type { IllustrationName } from './Illustration';
import './EmptyState.css';

export interface EmptyStateProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' > {
	/** One sentence, at most 12 words, ending with a full stop. */
	message?: ReactNode;
	/** Page size only. */
	title?: ReactNode;
	/** One Button; omit for `kind="done"`. */
	action?: ReactElement;
	/** Admin screens only: a text link after the action. */
	docsHref?: string;
	size?: 'inline' | 'page';
	kind?: 'first' | 'filtered' | 'done';
	/** `kind="filtered"`: the default Clear filters action. */
	onClearFilters?: () => void;
	/** Page size: the drawing above the sentence (illustrations.md); filtered uses `no-results`. */
	illustration?: IllustrationName;
	headingLevel?: 2 | 3;
	/** Appended to `eo-empty-state`; the ref is forwarded to the root. */
	className?: string;
}

export const EmptyState = forwardRef< HTMLDivElement, EmptyStateProps >(
	function EmptyState(
		{
			message,
			title,
			action,
			docsHref,
			size = 'inline',
			kind = 'first',
			onClearFilters,
			illustration,
			headingLevel = 3,
			className,
			...rest
		},
		ref
	) {
		const { messages, announce, warn } = useOrbit();
		const filtered = kind === 'filtered';
		const sentence = message ?? ( filtered ? messages.noMatches : null );

		if (
			isValidElement( action ) &&
			action.type === Fragment &&
			Children.count(
				( action.props as { children?: ReactNode } ).children
			) > 1
		) {
			warn(
				'Orbit UI EmptyState: offer exactly one action (ux-guidelines §7).'
			);
		}

		let button: ReactNode = kind === 'done' ? null : action;
		if ( ! button && filtered && onClearFilters ) {
			button = (
				<Button variant="secondary" onClick={ onClearFilters }>
					{ messages.clearFilters }
				</Button>
			);
		}

		// Zero results after filtering is announced politely (empty-state.md).
		const spoken = typeof sentence === 'string' ? sentence : '';
		useEffect( () => {
			if ( filtered && spoken ) {
				announce( spoken, 'polite' );
			}
		}, [ filtered, spoken, announce ] );

		let drawing: IllustrationName | undefined = illustration;
		if ( filtered ) {
			drawing = 'no-results';
		} else if ( size !== 'page' ) {
			drawing = undefined;
		}
		const Heading = `h${ headingLevel }` as const;

		return (
			<div
				ref={ ref }
				className={ cx(
					'eo-empty-state',
					`eo-empty-state--${ size }`,
					`eo-empty-state--${ kind }`,
					drawing && 'eo-empty-state--illustrated',
					className
				) }
				{ ...rest }
			>
				{ drawing && (
					<Illustration
						name={ drawing }
						size={ filtered ? 'sm' : 'md' }
						className="eo-empty-state__illustration"
					/>
				) }
				<div className="eo-empty-state__text">
					{ size === 'page' && title && (
						<Heading className="eo-empty-state__title">
							{ title }
						</Heading>
					) }
					{ sentence && (
						<p className="eo-empty-state__message">{ sentence }</p>
					) }
				</div>
				{ ( button || docsHref ) && (
					<div className="eo-empty-state__actions">
						{ button }
						{ docsHref && (
							<a
								className="eo-empty-state__docs"
								href={ docsHref }
							>
								{ messages.learnMore }
							</a>
						) }
					</div>
				) }
			</div>
		);
	}
);
