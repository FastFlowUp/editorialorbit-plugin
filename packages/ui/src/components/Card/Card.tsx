/**
 * Card, CardHeader, CardBody and CardFooter (components/card.md): one raised surface
 * for one topic.
 *
 * A titled card is a `section` labelled by its heading. An `interactive` card renders one
 * real link (`href`, through the provider's link component) or button (`onClick`) on the
 * title, stretched over the whole card, so the card is one tab stop and inner controls
 * stay separate stops. `busy` swaps the body for skeleton lines and sets `aria-busy`.
 */
import { forwardRef, useId } from 'react';
import type { HTMLAttributes, MouseEvent, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useLinkComponent, useOrbit } from '../../provider/OrbitProvider';
import { SkeletonText } from '../../primitives/Skeleton';
import './Card.css';

type HeadingLevel = 2 | 3 | 4;

export interface CardProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' | 'onClick' > {
	as?: 'section' | 'article' | 'div';
	variant?: 'default' | 'interactive' | 'selected' | 'dashed';
	/** `md` 24px, `sm` 16px, `none` for a table or list that runs edge to edge. */
	padding?: 'md' | 'sm' | 'none';
	/** Renders a CardHeader with a heading (level from `headingLevel`). */
	title?: ReactNode;
	headingLevel?: HeadingLevel;
	/** Header end: a button or an overflow menu. */
	actions?: ReactNode;
	/** `interactive`: the card's one link. */
	href?: string;
	/** `interactive`: the card's one action when it is not a link. */
	onClick?: ( event: MouseEvent< HTMLElement > ) => void;
	/** Shows skeleton lines in place of the body; the header stays. */
	busy?: boolean;
	/** Appended to `eo-card`; the ref is forwarded to the root. */
	className?: string;
	children?: ReactNode;
}

export interface CardHeaderProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' > {
	title: ReactNode;
	/** One sentence at most. */
	description?: ReactNode;
	actions?: ReactNode;
	headingLevel?: HeadingLevel;
	/** The heading's id, for `aria-labelledby`. */
	titleId?: string;
	className?: string;
}

export function CardHeader( {
	title,
	description,
	actions,
	headingLevel = 3,
	titleId,
	className,
	...rest
}: CardHeaderProps ) {
	const Heading = `h${ headingLevel }` as const;
	return (
		<div className={ cx( 'eo-card__header', className ) } { ...rest }>
			<div className="eo-card__heading">
				<Heading id={ titleId } className="eo-card__title">
					{ title }
				</Heading>
				{ description && (
					<p className="eo-card__description">{ description }</p>
				) }
			</div>
			{ actions && <div className="eo-card__actions">{ actions }</div> }
		</div>
	);
}

export function CardBody( {
	className,
	...rest
}: HTMLAttributes< HTMLDivElement > ) {
	return <div className={ cx( 'eo-card__body', className ) } { ...rest } />;
}

export function CardFooter( {
	className,
	...rest
}: HTMLAttributes< HTMLDivElement > ) {
	return <div className={ cx( 'eo-card__footer', className ) } { ...rest } />;
}

export const Card = forwardRef< HTMLElement, CardProps >( function Card(
	{
		as: Root = 'section',
		variant = 'default',
		padding = 'md',
		title,
		headingLevel = 3,
		actions,
		href,
		onClick,
		busy = false,
		className,
		children,
		...rest
	},
	ref
) {
	const Link = useLinkComponent();
	const { messages, warn } = useOrbit();
	const titleId = useId();
	const interactive = variant === 'interactive';
	if ( interactive && ! href && ! onClick ) {
		warn( 'Orbit UI Card: an interactive card needs `href` or `onClick`.' );
	}

	let heading: ReactNode = title;
	if ( interactive && title ) {
		heading = href ? (
			<Link className="eo-card__link" href={ href }>
				{ title }
			</Link>
		) : (
			<button type="button" className="eo-card__link" onClick={ onClick }>
				{ title }
			</button>
		);
	}

	return (
		<Root
			ref={ ref as never }
			className={ cx(
				'eo-card',
				`eo-card--${ variant }`,
				`eo-card--padding-${ padding }`,
				className
			) }
			aria-labelledby={ title && Root !== 'div' ? titleId : undefined }
			aria-busy={ busy || undefined }
			{ ...rest }
		>
			{ title && (
				<CardHeader
					title={ heading }
					titleId={ titleId }
					actions={ actions }
					headingLevel={ headingLevel }
				/>
			) }
			{ busy ? (
				<SkeletonText
					className="eo-card__skeleton"
					lines={ 3 }
					label={ messages.loading }
				/>
			) : (
				children
			) }
		</Root>
	);
} );
