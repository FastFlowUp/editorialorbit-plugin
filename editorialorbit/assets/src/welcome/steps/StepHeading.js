/**
 * The heading and one-sentence lead of a wizard step, under the step's pastel IconTile
 * (R869). The heading takes focus when the step opens (SCR-CORE-01 accessibility notes).
 */
import { IconTile } from '@editorialorbit/ui';

/**
 * @param {Object}   props
 * @param {Object}   props.headingRef Ref the wizard focuses.
 * @param {string}   props.title      Step question or title.
 * @param {string}   [props.lead]     One sentence under it.
 * @param {Function} [props.icon]     The step's Orbit UI icon.
 * @param {string}   [props.tint]     Its tile's tint.
 */
export function StepHeading( { headingRef, title, lead, icon, tint } ) {
	return (
		<div className="eo-welcome__head">
			{ icon && (
				<IconTile
					icon={ icon }
					tint={ tint }
					size="lg"
					className="eo-welcome__head-tile"
				/>
			) }
			<h1
				className="eo-welcome__heading"
				ref={ headingRef }
				tabIndex={ -1 }
			>
				{ title }
			</h1>
			{ lead && <p className="eo-welcome__lead">{ lead }</p> }
		</div>
	);
}
