/**
 * Kbd and Shortcut (components/kbd.md): a keyboard shortcut shown as key caps.
 *
 * `Shortcut keys={['Mod','K']}` shows `Ctrl K`, or `⌘ K` on Apple platforms. Glyph keys
 * (⌘ ⌥ ⇧ ⌃ and arrows) carry their name in words for screen readers. When the user
 * turned shortcuts off (`OrbitProvider shortcutsEnabled={false}`, WCAG 2.1.4) a key cap
 * that documents a single-key shortcut is not rendered.
 */
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useOrbit } from '../../provider/OrbitProvider';
import type { OrbitMessages } from '../../provider/messages';
import './Kbd.css';

export type KbdVariant = 'default' | 'subtle' | 'onDark';

export interface KbdProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	/** One key: "N", "Esc", "⌘". */
	children?: ReactNode;
	variant?: KbdVariant;
	/** `true` for one-key shortcuts, so they hide when shortcuts are off; auto from `children`. */
	singleKey?: boolean;
	/** Appended to `eo-kbd`; the ref is forwarded to the `<kbd>`. */
	className?: string;
}

export interface ShortcutProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	/** Modifiers first, then the key: `['Mod', 'Shift', 'P']`. `Mod` is Ctrl, or ⌘ on Apple. */
	keys: string[];
	variant?: KbdVariant;
	/** Auto: `true` when `keys` is one single-character key. */
	singleKey?: boolean;
	className?: string;
}

/** Glyph keys and the message that names them. */
const SPOKEN: Record< string, keyof OrbitMessages > = {
	'⌘': 'keyCommand',
	'⌥': 'keyOption',
	'⇧': 'keyShift',
	'⌃': 'keyControl',
	'←': 'keyLeft',
	'→': 'keyRight',
	'↑': 'keyUp',
	'↓': 'keyDown',
};

/** True on macOS and iOS, where `Mod` is ⌘. */
export function isApplePlatform(): boolean {
	if ( typeof navigator === 'undefined' ) {
		return false;
	}
	return /Mac|iPhone|iPad|iPod/.test(
		navigator.platform || navigator.userAgent
	);
}

/** The cap text of one key name, as kbd.md "Content and copy" writes it. */
export function keyCap( key: string, apple = isApplePlatform() ): string {
	const name = key.trim();
	switch ( name.toLowerCase() ) {
		case 'mod':
			return apple ? '⌘' : 'Ctrl';
		case 'meta':
		case 'cmd':
		case 'command':
			return '⌘';
		case 'ctrl':
		case 'control':
			return apple ? '⌃' : 'Ctrl';
		case 'alt':
		case 'option':
			return apple ? '⌥' : 'Alt';
		case 'shift':
			return apple ? '⇧' : 'Shift';
		case 'esc':
		case 'escape':
			return 'Esc';
		case 'enter':
		case 'return':
			return 'Enter';
		case 'space':
		case ' ':
			return 'Space';
		case 'arrowleft':
		case 'left':
			return '←';
		case 'arrowright':
		case 'right':
			return '→';
		case 'arrowup':
		case 'up':
			return '↑';
		case 'arrowdown':
		case 'down':
			return '↓';
		default:
			return name.length === 1 ? name.toUpperCase() : name;
	}
}

const ARIA_NAMES: Record< string, string > = {
	ctrl: 'Control',
	control: 'Control',
	alt: 'Alt',
	option: 'Alt',
	shift: 'Shift',
	meta: 'Meta',
	cmd: 'Meta',
	command: 'Meta',
	esc: 'Escape',
	escape: 'Escape',
	enter: 'Enter',
	return: 'Enter',
	space: 'Space',
	left: 'ArrowLeft',
	right: 'ArrowRight',
	up: 'ArrowUp',
	down: 'ArrowDown',
};

/**
 * The `aria-keyshortcuts` value of a combination: `['Mod','K']` →
 * `"Control+K Meta+K"` (kbd.md "Keyboard and ARIA").
 */
export function toAriaKeyShortcuts( keys: string[] ): string {
	const one = ( mod: string ) =>
		keys
			.map( ( key ) => {
				const lower = key.trim().toLowerCase();
				if ( lower === 'mod' ) {
					return mod;
				}
				if ( ARIA_NAMES[ lower ] ) {
					return ARIA_NAMES[ lower ];
				}
				return key.length === 1 ? key.toUpperCase() : key;
			} )
			.join( '+' );
	return keys.some( ( key ) => key.trim().toLowerCase() === 'mod' )
		? `${ one( 'Control' ) } ${ one( 'Meta' ) }`
		: one( '' );
}

const isSingleCharacter = ( children: ReactNode ) =>
	typeof children === 'string' &&
	children.trim().length === 1 &&
	! SPOKEN[ children.trim() ];

export const Kbd = forwardRef< HTMLElement, KbdProps >( function Kbd(
	{ children, variant = 'default', singleKey, className, ...rest },
	ref
) {
	const { messages, shortcutsEnabled } = useOrbit();
	const single = singleKey ?? isSingleCharacter( children );
	if ( single && ! shortcutsEnabled ) {
		return null;
	}
	const glyph = typeof children === 'string' ? SPOKEN[ children ] : undefined;
	return (
		<kbd
			ref={ ref }
			className={ cx(
				'eo-kbd',
				variant !== 'default' && `eo-kbd--${ variant }`,
				className
			) }
			{ ...rest }
		>
			{ glyph ? (
				<>
					<span aria-hidden="true">{ children }</span>
					<span className="eo-visually-hidden">
						{ messages[ glyph ] }
					</span>
				</>
			) : (
				children
			) }
		</kbd>
	);
} );

export const Shortcut = forwardRef< HTMLElement, ShortcutProps >(
	function Shortcut(
		{ keys, variant = 'default', singleKey, className, ...rest },
		ref
	) {
		const { shortcutsEnabled } = useOrbit();
		const single =
			singleKey ??
			( keys.length === 1 && isSingleCharacter( keys[ 0 ] ) );
		if ( ! keys.length || ( single && ! shortcutsEnabled ) ) {
			return null;
		}
		const apple = isApplePlatform();
		return (
			<kbd
				ref={ ref }
				className={ cx( 'eo-shortcut', className ) }
				{ ...rest }
			>
				{ keys.map( ( key, index ) => (
					<Kbd key={ index } variant={ variant } singleKey={ false }>
						{ keyCap( key, apple ) }
					</Kbd>
				) ) }
			</kbd>
		);
	}
);
