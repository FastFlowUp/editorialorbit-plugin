/**
 * The vertical steps builder (SCR-WF-01, M1-T41). Loaded on the Settings screen after
 * the free settings script, it fills the Steps section's builder slot; the section opens it
 * at `&tab=steps&workflow={id}`.
 */
import WorkflowBuilder from './WorkflowBuilder';
import './workflow-builder.scss';

window.editorialOrbit?.settings?.registerStepsBuilder?.( WorkflowBuilder );
