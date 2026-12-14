/**
 * "To do" under the current step in the Steps panel (EO-WF-008, R765): the step's actions as
 * a compact checklist that ticks itself as the task changes (todo.js). Only a step that lists
 * Select featured image follows the task's image.
 */
import { __ } from '@wordpress/i18n';
import { Checklist } from '@editorialorbit/ui';
import { useFeaturedImage } from './featured/store';
import { todoItems } from './todo';

/**
 * @param {Object}  props
 * @param {Object}  props.step     Run step.
 * @param {Object}  props.task     Task.
 * @param {boolean} props.hasImage Whether the task has a featured image.
 */
function TodoList( { step, task, hasImage } ) {
	const items = todoItems( step, task, hasImage );
	if ( ! items.length ) {
		return null;
	}
	return (
		<div
			className="eo-task-steps__todo"
			role="group"
			aria-labelledby="eo-task-steps-todo"
		>
			<p id="eo-task-steps-todo" className="eo-task-steps__label">
				{ __( 'To do at this step', 'editorialorbit' ) }
			</p>
			<Checklist variant="compact" items={ items } />
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.step Run step.
 * @param {Object}   props.task Task.
 * @param {Function} props.api  Fetcher (the featured image).
 */
function WithImage( { step, task, api } ) {
	const { image } = useFeaturedImage( task.id, api );
	return (
		<TodoList step={ step } task={ task } hasImage={ Boolean( image ) } />
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.step  Run step (`actions[]`).
 * @param {Object}   props.task  Task.
 * @param {Function} [props.api] Fetcher.
 */
export function StepTodo( { step, task, api } ) {
	if (
		api &&
		task?.id &&
		( step?.actions || [] ).includes( 'selectImage' )
	) {
		return <WithImage step={ step } task={ task } api={ api } />;
	}
	return <TodoList step={ step } task={ task } hasImage={ false } />;
}
