/**
 * Illustration (illustrations.md): one of the line drawings for whole-page empty states,
 * "not set up" states, whole-page errors and onboarding. Decorative: `aria-hidden` and
 * `focusable="false"`; colours come from the --eo-illustration-* tokens.
 */
import { cx } from '../../internal/cx';
import { illustrations } from './illustrations';
import type { IllustrationName } from './illustrations';

export type { IllustrationName };

export interface IllustrationProps {
	name: IllustrationName;
	/** `md` 160 × 120, `sm` 96 × 72 (filtered empty, and everything under 600px). */
	size?: 'md' | 'sm';
	className?: string;
}

export function Illustration( {
	name,
	size = 'md',
	className,
}: IllustrationProps ) {
	return (
		<svg
			xmlns="http://www.w3.org/2000/svg"
			viewBox="0 0 160 120"
			fill="none"
			stroke="currentColor"
			strokeWidth={ 1.5 }
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
			className={ cx( 'eo-illo', `eo-illo--${ size }`, className ) }
			// Static drawings generated from the wiki's SVG files at build time.
			dangerouslySetInnerHTML={ { __html: illustrations[ name ] } }
		/>
	);
}
