/**
 * The editor strip above the canvas (SCR-WF-05 "Editor strip", R48): Brief · ✦ AI · SEO,
 * then the word count and read time. Each button opens its panel beside the draft
 * (panels.js). The featured image thumbnail starts the strip (M1-T133, featured/FeaturedThumb).
 * Read-only viewers see a "View only" pill.
 */
import { __ } from '@wordpress/i18n';
import { Badge, Button, IconAI } from '@editorialorbit/ui';
import { FeaturedThumb } from '../featured/FeaturedThumb';
import { wordsText } from './model';

/**
 * @param {Object}   props
 * @param {Array}    props.panels    writePanels().
 * @param {string}   props.open      Key of the open panel, or ''.
 * @param {Function} props.onToggle  `( key ) => void`.
 * @param {number}   props.words     Word count.
 * @param {number}   props.minutes   Read time in minutes.
 * @param {boolean}  props.readOnly  Read-only canvas.
 * @param {Object}   [props.context] `{task, api, content, boot}` for a panel's `indicator` (its state on the button) and the featured image.
 */
export function WriteStrip( {
	panels,
	open,
	onToggle,
	words,
	minutes,
	readOnly,
	context = {},
} ) {
	return (
		<div
			className="eo-write__strip"
			role="toolbar"
			aria-label={ __( 'Editor tools', 'editorialorbit' ) }
		>
			{ context.task?.id && context.api && (
				<FeaturedThumb
					task={ context.task }
					api={ context.api }
					content={ context.content }
					boot={ context.boot }
				/>
			) }
			{ panels.map( ( panel ) => (
				<Button
					key={ panel.key }
					variant="tertiary"
					size="sm"
					className="eo-write__strip-button"
					aria-pressed={ open === panel.key }
					aria-controls={
						open === panel.key ? 'eo-write-panel' : undefined
					}
					data-panel={ panel.key }
					icon={ panel.key === 'ai' ? IconAI : undefined }
					onClick={ () => onToggle( panel.key ) }
				>
					{ panel.label }
					{ panel.indicator && <panel.indicator { ...context } /> }
				</Button>
			) ) }
			{ readOnly && (
				<Badge className="eo-write__view-only">
					{ __( 'View only', 'editorialorbit' ) }
				</Badge>
			) }
			<span className="eo-write__words" aria-live="off">
				{ wordsText( words, minutes ) }
			</span>
		</div>
	);
}
