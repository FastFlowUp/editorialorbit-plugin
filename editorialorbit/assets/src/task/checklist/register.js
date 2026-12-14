/**
 * The Checks panel on the Write tab (EO-WF-015, M1-T45): the workflow's checklist for this
 * task, re-checked as the text changes. The strip button shows "3/4" and the panel lists each
 * rule with what's wrong and a link to fix it. Only tasks whose steps have checklist rules
 * get the button.
 */
import { __ } from '@wordpress/i18n';
import { registerPanel } from '../write/panels';
import { ChecklistIndicator, ChecklistPanel } from './ChecksPanel';
import { taskResults } from './model';
import './checklist.scss';

/** Register (or re-register, after resetPanels()) the Checks panel. */
export function registerChecklistPanel() {
	registerPanel( {
		key: 'checks',
		label: __( 'Checks', 'editorialorbit' ),
		order: 40,
		available: ( { task } ) => taskResults( task ).length > 0,
		indicator: ChecklistIndicator,
		render: ( props ) => <ChecklistPanel { ...props } />,
	} );
}
