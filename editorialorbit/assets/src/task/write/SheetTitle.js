/**
 * The title and byline at the top of the writing sheet (UI round 6, R873): the task's
 * title in the editor's title type, editable in place for people who may edit (Enter or
 * leaving the field saves it through the same rename as the header; Escape puts it back),
 * then a quiet line with the writer, the last update and the sites it publishes to.
 * Read-only viewers see the title as text.
 */
import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Avatar, useDateAdapter, useToast } from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { shortDate } from '../../common/dates';

const MAX_TITLE = 200;

/**
 * The byline's parts: writer, "Updated 5 Dec", sites.
 *
 * @param {Object} task  Task.
 * @param {Object} dates Orbit UI date adapter.
 * @return {string[]} Text parts after the writer's name.
 */
export function bylineParts( task, dates ) {
	const parts = [];
	const updated = shortDate( dates, task?.updated_at );
	if ( updated ) {
		parts.push(
			sprintf(
				/* translators: %s: short date, e.g. "5 Dec". */
				__( 'Updated %s', 'editorialorbit' ),
				updated
			)
		);
	}
	const sites = ( Array.isArray( task?.targets ) ? task.targets : [] )
		.map( ( target ) => target.site_name )
		.filter( Boolean );
	if ( sites.length === 1 ) {
		parts.push( sites[ 0 ] );
	} else if ( sites.length > 1 ) {
		parts.push(
			sprintf(
				/* translators: 1: first site name, 2: number of other sites. */
				_n(
					'%1$s and %2$d other site',
					'%1$s and %2$d other sites',
					sites.length - 1,
					'editorialorbit'
				),
				sites[ 0 ],
				sites.length - 1
			)
		);
	}
	return parts;
}

/**
 * @param {Object}   props
 * @param {Object}   props.task       Task.
 * @param {boolean}  props.editable   The person may edit.
 * @param {Function} [props.onRename] `( title ) => Promise`.
 */
export function SheetTitle( { task, editable, onRename } ) {
	const dates = useDateAdapter();
	const toast = useToast();
	const value = task?.title || '';
	const [ draft, setDraft ] = useState( value );
	const [ focused, setFocused ] = useState( false );
	const ref = useRef( null );

	useEffect( () => {
		if ( ! focused ) {
			setDraft( value );
		}
	}, [ value, focused ] );

	// Grow with the title, so a long one wraps like a heading.
	useLayoutEffect( () => {
		const field = ref.current;
		if ( field ) {
			field.style.height = 'auto';
			field.style.height = `${ field.scrollHeight }px`;
		}
	}, [ draft ] );

	const commit = async () => {
		const next = draft.trim();
		if ( ! next || next === value ) {
			setDraft( value );
			return;
		}
		try {
			await onRename( next.slice( 0, MAX_TITLE ) );
		} catch ( error ) {
			setDraft( value );
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t rename the task.', 'editorialorbit' )
				),
			} );
		}
	};

	const author = task?.author;
	const parts = bylineParts( task, dates );

	return (
		<div className="eo-write__head">
			{ editable && onRename ? (
				<textarea
					ref={ ref }
					rows={ 1 }
					className="eo-write__title"
					aria-label={ __( 'Title', 'editorialorbit' ) }
					placeholder={ __( 'Title', 'editorialorbit' ) }
					maxLength={ MAX_TITLE }
					value={ draft }
					onChange={ ( event ) => setDraft( event.target.value ) }
					onFocus={ () => setFocused( true ) }
					onBlur={ () => {
						setFocused( false );
						commit();
					} }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							event.preventDefault();
							event.currentTarget.blur();
						} else if ( event.key === 'Escape' ) {
							setDraft( value );
							event.currentTarget.blur();
						}
					} }
				/>
			) : (
				<p className="eo-write__title" aria-hidden="true">
					{ value }
				</p>
			) }
			{ ( author?.name || parts.length > 0 ) && (
				<p className="eo-write__byline">
					{ author?.name && (
						<span className="eo-write__author">
							<Avatar
								id={ author.id }
								name={ author.name }
								src={ author.avatar }
								size="xs"
								decorative
							/>
							{ author.name }
						</span>
					) }
					{ parts.map( ( part ) => (
						<span key={ part } className="eo-write__byline-part">
							{ part }
						</span>
					) ) }
				</p>
			) }
		</div>
	);
}

export default SheetTitle;
