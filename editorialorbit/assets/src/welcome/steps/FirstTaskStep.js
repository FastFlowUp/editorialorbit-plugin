/**
 * First task (the `first_task` step): the quick create form of SCR-PLAN-01 (EO-PLAN-008),
 * saved with `POST /tasks` through the Plan store. "Create task" saves it; Skip leaves it.
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { IconPlus, useToast } from '@editorialorbit/ui';
import {
	QuickCreateFields,
	useQuickCreate,
} from '../../common/components/QuickCreate';
import { StepHeading } from './StepHeading';

/**
 * @param {Object} props
 * @param {Object} props.headingRef Heading ref.
 * @param {Object} props.saveRef    Gets this step's save.
 */
export function FirstTaskStep( { headingRef, saveRef } ) {
	const toast = useToast();
	const titleRef = useRef( null );
	const form = useQuickCreate( {
		onCreated: () =>
			toast.show( {
				variant: 'success',
				message: __( 'Task created', 'editorialorbit' ),
			} ),
	} );

	saveRef.current = () => form.submit();

	return (
		<div className="eo-welcome__task">
			<StepHeading
				icon={ IconPlus }
				tint="mint"
				headingRef={ headingRef }
				title={ __( 'Plan your first task', 'editorialorbit' ) }
				lead={ __(
					'A task is one piece of content, from the first idea to the published post.',
					'editorialorbit'
				) }
			/>
			<QuickCreateFields form={ form } titleRef={ titleRef } />
		</div>
	);
}
