/**
 * My tasks (SCR-CORE-05, EO-PLAN-010, EO-PLAN-038): one quiet Show dropdown (Mine · My
 * team · Following, `&show=`), and the list grouped Due today · This week · Later.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	EmptyState,
	List,
	ListItem,
	Select,
	SkeletonRows,
	StatusPill,
} from '@editorialorbit/ui';
import {
	WithoutApprovalBadge,
	publishedWithoutApproval,
} from '../common/components/WithoutApprovalBadge';
import { DueChip, RowSecondary, useHomeDates } from './parts';
import {
	groupByDue,
	isOverdue,
	rowHint,
	rowStatus,
	showOptions,
} from './utils';

/**
 * One task row: title (link to the task page), flags, campaign · hint, status, due date.
 *
 * @param {Object} props
 * @param {Object} props.task   Task.
 * @param {string} props.show   Show value.
 * @param {number} props.userId Current user.
 * @param {Object} props.dates  useHomeDates().
 */
function TaskRow( { task, show, userId, dates } ) {
	const overdue = isOverdue( task, dates.today, dates.toLocalDate );
	const status = rowStatus( task );
	const hint = rowHint( task, {
		userId,
		show,
		formatDateTime: dates.shortDateTime,
	} );

	return (
		<ListItem
			className="eo-home__row"
			title={ task.display_title || task.title }
			href={ task.page_url }
			meta={
				overdue || publishedWithoutApproval( task ) ? (
					<>
						{ overdue && (
							<StatusPill
								variant="flag"
								flag="overdue"
								size="sm"
								label={ __( 'Overdue', 'editorialorbit' ) }
							/>
						) }
						<WithoutApprovalBadge task={ task } />
					</>
				) : null
			}
			secondary={
				<RowSecondary campaign={ task.campaign } text={ hint } />
			}
			trailing={
				<>
					<span className="eo-home__status">
						<StatusPill
							status={ status.slug }
							label={ status.label }
							size="sm"
						/>
					</span>
					<DueChip
						label={
							task.due_at ? dates.dueLabel( task.due_at ) : ''
						}
						overdue={ overdue }
					/>
				</>
			}
		/>
	);
}

/**
 * @param {Object}   props
 * @param {string}   props.show       Show value.
 * @param {Function} props.onShow     Change Show.
 * @param {Object}   props.state      `{status: loading|error|ready, tasks, error}`.
 * @param {Function} props.onRetry    Load again.
 * @param {number}   props.userId     Current user.
 * @param {string}   props.newTaskUrl Where "New task" goes.
 */
export function TaskBlock( {
	show,
	onShow,
	state,
	onRetry,
	userId,
	newTaskUrl,
} ) {
	const dates = useHomeDates();
	const options = showOptions();
	const current = options.find( ( option ) => option.value === show );
	const headingId = 'eo-home-my-tasks';

	let body;
	if ( state.status === 'loading' ) {
		body = (
			<div className="eo-home__surface">
				<SkeletonRows
					rows={ 4 }
					rowHeight={ 64 }
					label={ __( 'Loading your tasks', 'editorialorbit' ) }
				/>
			</div>
		);
	} else if ( state.status === 'error' ) {
		body = (
			<div className="eo-home__surface eo-home__surface--message">
				<EmptyState
					message={ __(
						'Couldn’t load your tasks. Check your connection and try again.',
						'editorialorbit'
					) }
					action={
						<Button variant="secondary" onClick={ onRetry }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				/>
			</div>
		);
	} else if ( ! state.tasks.length ) {
		body = (
			<div className="eo-home__surface eo-home__surface--message">
				{ show === 'mine' ? (
					<EmptyState
						kind="first"
						message={ __(
							'No tasks assigned to you yet.',
							'editorialorbit'
						) }
						action={
							<Button
								variant="primary"
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
								render={ <a href={ newTaskUrl } /> }
							>
								{ __( 'New task', 'editorialorbit' ) }
							</Button>
						}
					/>
				) : (
					<EmptyState
						kind="filtered"
						message={ sprintf(
							/* translators: %s: the Show choice, e.g. "Following". */
							__( 'No tasks match “%s”.', 'editorialorbit' ),
							current?.label
						) }
						action={
							<Button
								variant="secondary"
								onClick={ () => onShow( 'mine' ) }
							>
								{ __( 'Show mine', 'editorialorbit' ) }
							</Button>
						}
					/>
				) }
			</div>
		);
	} else {
		const groups = groupByDue( state.tasks, dates );
		body = (
			<div className="eo-home__surface">
				{ groups.map( ( group ) => (
					<section
						key={ group.key }
						className="eo-home__group"
						aria-labelledby={ `eo-home-group-${ group.key }` }
					>
						<h3
							id={ `eo-home-group-${ group.key }` }
							className="eo-home__group-head"
						>
							{ group.label }
							<span className="eo-home__group-count">
								{ ` · ${ group.tasks.length }` }
							</span>
						</h3>
						<List variant="flush" label={ group.label }>
							{ group.tasks.map( ( task ) => (
								<TaskRow
									key={ task.id }
									task={ task }
									show={ show }
									userId={ userId }
									dates={ dates }
								/>
							) ) }
						</List>
					</section>
				) ) }
			</div>
		);
	}

	return (
		<section className="eo-home__block" aria-labelledby={ headingId }>
			<div className="eo-home__block-head">
				<h2 id={ headingId } className="eo-home__block-title">
					{ __( 'My tasks', 'editorialorbit' ) }
				</h2>
				<Select
					className="eo-home__show"
					variant="compact"
					size="sm"
					inlineLabel={ __( 'Show', 'editorialorbit' ) }
					aria-label={ __( 'Show tasks', 'editorialorbit' ) }
					value={ show }
					options={ options }
					onChange={ onShow }
				/>
			</div>
			{ body }
		</section>
	);
}
