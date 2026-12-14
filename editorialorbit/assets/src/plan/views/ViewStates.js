/**
 * Loading, error and empty states every Plan view shares (SCR-PLAN-01/02/03 "States").
 *
 *   if ( status === 'error' ) return <ViewError onRetry={ reload } />;
 *   if ( ! tasks.length ) return <ViewEmpty { ...props } />;
 */
import { __ } from '@wordpress/i18n';
import { Button, EmptyState, IconPlus, SkeletonRows } from '@editorialorbit/ui';
import { QuickCreatePopover } from '../../common/components/QuickCreate';

/**
 * @param {Object} props
 * @param {number} [props.rows] Skeleton rows.
 */
export function ViewLoading( { rows = 6 } ) {
	return (
		<SkeletonRows
			rows={ rows }
			rowHeight={ 56 }
			label={ __( 'Loading tasks', 'editorialorbit' ) }
		/>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.onRetry Try again.
 */
export function ViewError( { onRetry } ) {
	return (
		<EmptyState
			size="inline"
			message={ __(
				'Couldn’t load tasks. Check your connection and try again.',
				'editorialorbit'
			) }
			action={
				<Button onClick={ onRetry }>
					{ __( 'Try again', 'editorialorbit' ) }
				</Button>
			}
		/>
	);
}

/**
 * "No tasks match these filters." with Clear filters, or "No tasks yet." with New task.
 *
 * @param {Object}   props
 * @param {boolean}  props.hasFilters      Filters or search are on.
 * @param {Function} props.clearFilters    Clears them.
 * @param {boolean}  props.canCreate       Quick create may show.
 * @param {Object}   props.store           Plan store.
 * @param {Function} [props.onTaskCreated] After quick create.
 * @param {string}   [props.message]       Overrides the first-run sentence.
 */
export function ViewEmpty( {
	hasFilters,
	clearFilters,
	canCreate,
	store,
	onTaskCreated,
	message,
} ) {
	if ( hasFilters ) {
		return (
			<EmptyState
				size="inline"
				kind="filtered"
				message={ __(
					'No tasks match these filters.',
					'editorialorbit'
				) }
				onClearFilters={ clearFilters }
			/>
		);
	}
	return (
		<EmptyState
			size="inline"
			kind="first"
			message={ message || __( 'No tasks yet.', 'editorialorbit' ) }
			action={
				canCreate ? (
					<QuickCreatePopover
						store={ store }
						onCreated={ onTaskCreated }
						trigger={
							<Button icon={ IconPlus }>
								{ __( 'New task', 'editorialorbit' ) }
							</Button>
						}
					/>
				) : undefined
			}
		/>
	);
}
