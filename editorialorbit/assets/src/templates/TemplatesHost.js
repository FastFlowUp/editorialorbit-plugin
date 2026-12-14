/**
 * The bundle's own root: renders whichever templates dialog the page opened (host.js).
 */
import { useSyncExternalStore } from '@wordpress/element';
import { host } from './host';
import { SaveTemplateDialog } from './SaveTemplateDialog';
import { StartFromTemplateDialog } from './StartFromTemplateDialog';

/**
 * @param {Object}   props
 * @param {Function} props.api  REST client.
 * @param {Object}   props.data `window.eorbTemplates`: `{can, settingsUrl, today}`.
 */
export function TemplatesHost( { api, data } ) {
	const current = useSyncExternalStore( host.subscribe, host.get, host.get );
	const close = ( open ) => ! open && host.close();
	const settingsUrl = data.can?.manage_settings ? data.settingsUrl : '';

	return (
		<>
			<SaveTemplateDialog
				open={ current?.kind === 'save' }
				onOpenChange={ close }
				source={ current?.kind === 'save' ? current.props : null }
				api={ api }
				settingsUrl={ settingsUrl }
				onSaved={ ( template ) => host.emit( 'saved', template ) }
			/>
			<StartFromTemplateDialog
				open={ current?.kind === 'start' }
				onOpenChange={ close }
				api={ api }
				can={ data.can || {} }
				templateId={
					current?.kind === 'start' ? current.props.templateId : 0
				}
				today={ data.today }
				settingsUrl={ settingsUrl }
			/>
		</>
	);
}
