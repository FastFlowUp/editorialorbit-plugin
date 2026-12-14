/**
 * **Draft with AI** in the brief form (SCR-BRF-01, EO-AI-003): asks `POST /ai/brief` for the
 * sections that are still empty and hands them to the form, which fills only those and marks
 * them "AI suggestion". Nothing is saved until the person saves the brief.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, IconAI, useToast } from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { costLine } from './model';

/**
 * @param {Object}   props
 * @param {number}   props.taskId Task.
 * @param {Object}   props.values The form's values (`sections`).
 * @param {Function} props.onFill `( sections ) => void`.
 */
export function DraftWithAi( { taskId, values, onFill } ) {
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const ai = window.eorbAi || {};
	const filled = Object.entries( values?.sections || {} )
		.filter( ( [ , text ] ) => String( text ?? '' ).trim() )
		.map( ( [ key ] ) => key );

	const draft = async () => {
		setBusy( true );
		try {
			const result = await apiFromBoot()( '/ai/brief', {
				method: 'POST',
				data: { task_id: taskId, sections_filled: filled },
			} );
			const count = Object.keys( result?.sections || {} ).length;
			onFill( result?.sections || {} );
			toast.show( {
				variant: count ? 'success' : 'info',
				message: count
					? __(
							'Empty sections filled. Check them before saving.',
							'editorialorbit'
					  )
					: __( 'Every section already has text.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( false );
		}
	};

	const cost = costLine( ai, 'brief' );
	return (
		<>
			<Button
				variant="tertiary"
				icon={ IconAI }
				onClick={ draft }
				loading={ busy }
				disabled={ ! ai.ready || ai.capReached }
				disabledReason={
					ai.capReached
						? __(
								'This month’s AI limit has been reached',
								'editorialorbit'
						  )
						: __( 'AI isn’t set up yet', 'editorialorbit' )
				}
			>
				{ __( 'Draft with AI', 'editorialorbit' ) }
			</Button>
			{ cost && <span className="eo-ai-panel__cost">{ cost }</span> }
		</>
	);
}
