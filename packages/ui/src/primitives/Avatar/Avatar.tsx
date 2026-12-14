/**
 * Avatar and AvatarGroup (components/avatar.md): who a task, step, comment or
 * notification belongs to.
 *
 * - Initials in a soft tint picked from the user ID, so a person keeps one colour on
 *   every screen (EO-DS-008, TC-DS-008e). `role="img"` with the name as its name;
 *   `decorative` hides it when the name is printed beside it.
 * - Photos only when `OrbitProvider avatarPhotos` allows them; a photo that fails to
 *   load falls back to the initials.
 * - An empty `name` is "Unassigned": a dashed ring without initials.
 * - `AvatarGroup` shows `max` avatars, then "+N" whose name lists the hidden people.
 */
import {
	Children,
	cloneElement,
	forwardRef,
	isValidElement,
	useState,
} from 'react';
import type { HTMLAttributes, ReactElement, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useOrbit } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { avatarTints } from '../../tokens';
import type { AvatarTintName } from '../../tokens';
import { Tooltip } from '../../components/Tooltip';
import './Avatar.css';

export type AvatarSize = 'xs' | 'sm' | 'md' | 'lg';

export interface AvatarProps
	extends Omit< HTMLAttributes< HTMLSpanElement >, 'id' | 'children' > {
	/** Display name: initials, accessible name and (without `id`) the hue. Empty = Unassigned. */
	name: string;
	/** Seeds the hue (user or team ID). */
	id?: number | string;
	size?: AvatarSize;
	/** `team` adds "(team)" to the name. */
	kind?: 'person' | 'team';
	/** Photo URL; shown only when `OrbitProvider avatarPhotos` is on. */
	src?: string;
	/** Wraps it in a Tooltip with the full name. */
	tooltip?: boolean;
	/** `aria-hidden` when the name is written next to it. */
	decorative?: boolean;
	/** Appended to `eo-avatar`; the ref is forwarded to the `span`. */
	className?: string;
}

export interface AvatarGroupProps extends HTMLAttributes< HTMLSpanElement > {
	/** `Avatar` elements. */
	children?: ReactNode;
	/** Avatars shown before "+N". */
	max?: number;
	/** Context before the names: "Following" → "Following: Maya Chen, …". */
	label?: string;
	size?: AvatarSize;
}

/** The hues people are spread over; slate stays for people without access. */
export const AVATAR_HUES: readonly AvatarTintName[] = avatarTints
	.map( ( tint ) => tint.name )
	.filter( ( name ) => name !== 'slate' );

/** A stable hue for a user or team ID (numbers: `id % 7`; strings: a small hash). */
export function avatarHue( seed: number | string ): AvatarTintName {
	let value: number;
	if ( typeof seed === 'number' && Number.isFinite( seed ) ) {
		value = Math.abs( Math.trunc( seed ) );
	} else {
		value = 0;
		for ( const char of String( seed ) ) {
			value =
				( value * 31 + ( char.codePointAt( 0 ) ?? 0 ) ) % 2147483647;
		}
	}
	return AVATAR_HUES[ value % AVATAR_HUES.length ];
}

/** "Priya Raman" → "PR", "Maya" → "M", "sam@lumen.com" → "S". */
export function initials( name: string ): string {
	const trimmed = name.trim();
	const base =
		trimmed.includes( '@' ) && ! /\s/.test( trimmed )
			? trimmed.split( '@' )[ 0 ]
			: trimmed;
	const words = base.split( /\s+/ ).filter( Boolean );
	if ( ! words.length ) {
		return '';
	}
	const first = Array.from( words[ 0 ] )[ 0 ];
	const last =
		words.length > 1 ? Array.from( words[ words.length - 1 ] )[ 0 ] : '';
	return ( first + last ).toLocaleUpperCase();
}

export const Avatar = forwardRef< HTMLSpanElement, AvatarProps >(
	function Avatar(
		{
			name,
			id,
			size = 'sm',
			kind = 'person',
			src,
			tooltip = false,
			decorative = false,
			className,
			...rest
		},
		ref
	) {
		const { messages, avatarPhotos } = useOrbit();
		const [ failedSrc, setFailedSrc ] = useState< string | null >( null );
		const empty = ! name.trim();
		let label = name;
		if ( empty ) {
			label = messages.unassigned;
		} else if ( kind === 'team' ) {
			label = formatMessage( messages.avatarTeam, { name } );
		}
		const photo = !! src && avatarPhotos && failedSrc !== src;
		const avatar = (
			<span
				ref={ ref }
				className={ cx(
					'eo-avatar',
					`eo-avatar--${ size }`,
					empty
						? 'eo-avatar--empty'
						: `eo-avatar--${ avatarHue( id ?? name ) }`,
					kind === 'team' && 'eo-avatar--team',
					className
				) }
				{ ...( decorative
					? { 'aria-hidden': true }
					: { role: 'img', 'aria-label': label } ) }
				{ ...rest }
			>
				{ photo ? (
					<img
						className="eo-avatar__photo"
						src={ src }
						alt=""
						onError={ () => setFailedSrc( src ) }
					/>
				) : (
					// At 18px two letters shrink to 9px: the extra-small circle shows one (R797).
					! empty &&
					( size === 'xs'
						? initials( name ).slice( 0, 1 )
						: initials( name ) )
				) }
			</span>
		);
		return tooltip && ! decorative ? (
			<Tooltip content={ label }>{ avatar }</Tooltip>
		) : (
			avatar
		);
	}
);

export const AvatarGroup = forwardRef< HTMLSpanElement, AvatarGroupProps >(
	function AvatarGroup(
		{ children, max = 3, label, size, className, ...rest },
		ref
	) {
		const { messages } = useOrbit();
		const items = Children.toArray( children ).filter(
			isValidElement
		) as ReactElement< AvatarProps >[];
		const shown = items.slice( 0, max );
		const hidden = items.slice( max );
		const nameOf = ( item: ReactElement< AvatarProps > ) =>
			item.props.name || messages.unassigned;
		const names = shown.map( nameOf ).join( ', ' );
		const sentence = hidden.length
			? formatMessage( messages.avatarGroup, {
					names,
					count: hidden.length,
			  } )
			: names;
		return (
			<span
				ref={ ref }
				role="group"
				aria-label={ label ? `${ label }: ${ sentence }` : sentence }
				className={ cx( 'eo-avatar-group', className ) }
				{ ...rest }
			>
				{ size
					? shown.map( ( item ) => cloneElement( item, { size } ) )
					: shown }
				{ hidden.length > 0 && (
					<span
						role="img"
						aria-label={ formatMessage( messages.avatarMore, {
							count: hidden.length,
							names: hidden.map( nameOf ).join( ', ' ),
						} ) }
						className={ cx(
							'eo-avatar',
							`eo-avatar--${
								size ?? shown[ 0 ]?.props.size ?? 'sm'
							}`,
							'eo-avatar--more'
						) }
					>
						+{ hidden.length }
					</span>
				) }
			</span>
		);
	}
);
