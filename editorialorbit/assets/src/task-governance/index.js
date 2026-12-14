/**
 * Governance on the task page (M3-T40, M3-T46): the brand-voice line on the approval step
 * (EO-AI-014) and Details › **AI use** (EO-AI-015, EO-AI-016, SCR-AI-05). Loaded after
 * `editorialorbit-task`; registers through `window.editorialOrbit.taskPage`.
 */
import { BrandVoiceStepLine } from './BrandVoiceStepLine';
import { AiUseSection } from './AiUseSection';
import './task-governance.scss';

const lineDef = {
	key: 'brand-voice',
	order: 10,
	render: BrandVoiceStepLine,
};
const sectionDef = {
	key: 'ai-use',
	order: 10,
	render: AiUseSection,
};
const root = ( window.editorialOrbit = window.editorialOrbit || {} );
const page = ( root.taskPage = root.taskPage || {} );
if ( typeof page.registerStepLine === 'function' ) {
	page.registerStepLine( lineDef );
	page.registerDetailsSection( sectionDef );
} else {
	page.slotQueue = [
		...( page.slotQueue || [] ),
		[ 'step', lineDef ],
		[ 'details', sectionDef ],
	];
}
