/**
 * Settings › Templates (SCR-PLAN-14, SCR-BRF-03): the campaign and task templates (when
 * the templates bundle registers them, `registerTemplates`) above the Brief templates.
 */
import { useSyncExternalStore } from '@wordpress/element';
import { useSettings } from '../context';
import { TEMPLATES, templatesSlot } from '../slots';
import BriefTemplatesSection from './BriefTemplatesSection';

export default function TemplatesSection() {
	const { api, boot } = useSettings();
	useSyncExternalStore( templatesSlot.subscribe, templatesSlot.getVersion );
	const Templates = templatesSlot.getTab( TEMPLATES )?.component;

	if ( ! Templates ) {
		return <BriefTemplatesSection />;
	}

	return (
		<div className="eo-templates-page">
			<Templates boot={ boot } api={ api } />
			<BriefTemplatesSection secondaryNew />
		</div>
	);
}
