/**
 * The round status glyph of Banner and Toast: (i), (✓) or (!) in white on the kind's
 * colour, `aria-hidden` (the words carry the meaning, never the colour alone).
 */
import { IconCheck, iconDefaults } from '../icons';
import { cx } from './cx';
import './StatusGlyph.css';

export type GlyphKind = 'info' | 'success' | 'warning' | 'error';

export function StatusGlyph( {
	kind,
	className,
}: {
	kind: GlyphKind;
	className?: string;
} ) {
	return (
		<span
			className={ cx( 'eo-glyph', `eo-glyph--${ kind }`, className ) }
			aria-hidden="true"
		>
			{ kind === 'success' ? (
				<IconCheck { ...iconDefaults } size={ 12 } strokeWidth={ 3 } />
			) : (
				<span className="eo-glyph__mark">
					{ kind === 'info' ? 'i' : '!' }
				</span>
			) }
		</span>
	);
}
