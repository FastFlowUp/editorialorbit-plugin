/**
 * "Save view" (SCR-ANA-09, EO-ANA-018): name the current range, comparison and filters, and
 * share them with roles if wanted.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Checkbox,
	Dialog,
	FormField,
	Input,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';

/**
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {string}   props.screen  Reports tab.
 * @param {Object}   props.state   Range, comparison and filters.
 * @param {Function} props.onClose Close.
 */
export function SaveReportDialog( { api, screen, state, onClose } ) {
	const toast = useToast();
	const [ name, setName ] = useState( '' );
	const [ share, setShare ] = useState( false );
	const [ error, setError ] = useState( '' );

	const save = async () => {
		try {
			await api( '/reports/saved', {
				method: 'POST',
				data: {
					name: name.trim(),
					screen,
					state: {
						range:
							state.range === 'custom' ? undefined : state.range,
						from: state.range === 'custom' ? state.from : undefined,
						to: state.range === 'custom' ? state.to : undefined,
						compare: state.compare,
						change: state.change,
						...( state.filters || {} ),
					},
					shared_roles: share
						? [ 'administrator', 'editor', 'eorb_approver' ]
						: [],
				},
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Report saved', 'editorialorbit' ),
			} );
			onClose();
		} catch ( failed ) {
			setError( fieldErrors( failed ).name || errorMessage( failed ) );
		}
	};

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ __( 'Save view', 'editorialorbit' ) }
			description={ __(
				'Keeps this tab’s range, comparison and filters. A relative range like “Last 28 days” moves with today.',
				'editorialorbit'
			) }
			size="sm"
			primaryAction={ {
				label: __( 'Save view', 'editorialorbit' ),
				onAction: save,
				disabledReason: name.trim()
					? undefined
					: __( 'Name the view first.', 'editorialorbit' ),
			} }
		>
			<FormField
				label={ __( 'Name', 'editorialorbit' ) }
				error={ error }
				counter={ { value: name.length, max: 80 } }
			>
				<Input
					value={ name }
					maxLength={ 80 }
					onChange={ ( value ) => setName( value ) }
				/>
			</FormField>
			<Checkbox
				checked={ share }
				onChange={ setShare }
				label={ __(
					'Share with editors and approvers (they can open and copy it)',
					'editorialorbit'
				) }
			/>
		</Dialog>
	);
}
