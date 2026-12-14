/**
 * Delete a custom field (EO-SET-007). Values already on posts stay there as custom fields
 * (EO-SET-019); values on campaigns and on tasks without a post are deleted. Turning the
 * field off keeps everything.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Dialog } from '@editorialorbit/ui';
import { errorText } from './utils';

/**
 * The confirm dialog.
 *
 * @param {Object}   props
 * @param {Object}   props.field     The field.
 * @param {Function} props.api       Settings REST fetcher.
 * @param {Function} props.onClose   Close.
 * @param {Function} props.onDeleted `( field ) => void`.
 */
export default function RemoveField( { field, api, onClose, onDeleted } ) {
	const count = Number( field.value_count || 0 );
	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ sprintf(
				/* translators: %s: field name, e.g. "Target market". */
				__( 'Delete “%s”?', 'editorialorbit' ),
				field.label
			) }
			description={
				count > 0
					? sprintf(
							/* translators: %d: number of posts, tasks and campaigns with a value. */
							_n(
								'It has %d value. Values saved on posts stay there as custom fields; values on campaigns and on tasks without a post are deleted. To keep showing them, turn the field off instead.',
								'It has %d values. Values saved on posts stay there as custom fields; values on campaigns and on tasks without a post are deleted. To keep showing them, turn the field off instead.',
								count,
								'editorialorbit'
							),
							count
					  )
					: __(
							'It stops showing on tasks, campaigns and in filters.',
							'editorialorbit'
					  )
			}
			size="sm"
			primaryAction={ {
				tone: 'danger',
				label: __( 'Delete field', 'editorialorbit' ),
				onAction: async () => {
					try {
						await api( `/fields/${ field.id }`, {
							method: 'DELETE',
						} );
						onDeleted( field );
					} catch ( error ) {
						throw new Error( errorText( error ) );
					}
				},
			} }
		/>
	);
}
