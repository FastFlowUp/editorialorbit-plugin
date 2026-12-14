/**
 * The banner above the Fields list while custom field values are being moved onto posts, or
 * when some were kept on their tasks (EO-SET-019, R893). Hidden otherwise.
 */
import { Banner } from '@editorialorbit/ui';
import { proBoot } from './FieldEditor';
import { moveNotice } from './utils';

/**
 * The notice.
 */
export default function MoveNotice() {
	const notice = moveNotice( proBoot().move );
	if ( ! notice ) {
		return null;
	}
	return (
		<Banner kind={ notice.kind } title={ notice.title }>
			{ notice.text }
		</Banner>
	);
}
