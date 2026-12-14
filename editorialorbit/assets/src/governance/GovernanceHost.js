/**
 * The bundle's own root: renders whichever governance dialog is open (host.js).
 */
import { useSyncExternalStore } from '@wordpress/element';
import { host } from './host';
import { ApprovalRecordDialog } from './ApprovalRecordDialog';
import { ApprovalExportDialog } from './ApprovalExportDialog';
import { DisclosureWarningDialog } from './DisclosureWarningDialog';

/**
 * @param {Object}   props
 * @param {Function} props.api  REST client.
 * @param {Object}   props.boot Boot data.
 */
export function GovernanceHost( { api, boot } ) {
	const current = useSyncExternalStore( host.subscribe, host.get, host.get );
	const close = ( open ) => ! open && host.close();

	return (
		<>
			<ApprovalRecordDialog
				open={ current?.kind === 'record' }
				onOpenChange={ close }
				task={ current?.kind === 'record' ? current.props.task : null }
				api={ api }
				boot={ boot }
			/>
			<DisclosureWarningDialog
				key={ current?.key }
				open={ current?.kind === 'warning' }
				onOpenChange={ close }
				missing={
					current?.kind === 'warning' ? current.props.missing : []
				}
			/>
			{ current?.kind === 'export' && (
				<ApprovalExportDialog open onOpenChange={ close } api={ api } />
			) }
		</>
	);
}
