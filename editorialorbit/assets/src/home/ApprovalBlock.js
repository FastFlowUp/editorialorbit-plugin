/**
 * Waiting for your approval (SCR-CORE-05, R48, EO-WF-003): oldest first, each row with a
 * Preview link and inline Ask for changes / Approve. Approve completes the step at once
 * with an 8-second Undo (R51e); Ask for changes opens a comment box under the row.
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	Button,
	FormField,
	IconCheck,
	List,
	ListItem,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from './api';
import { DueChip, RowSecondary, useHomeDates } from './parts';
import { isOverdue, previewUrl, shortAgo } from './utils';

const MAX_COMMENT = 5000;

/**
 * The inline Ask for changes box under a row.
 *
 * @param {Object}   props
 * @param {Object}   props.task     Task.
 * @param {Function} props.onCancel Close the box.
 * @param {Function} props.onSend   `( comment ) => Promise`; rejects with a REST error.
 */
function AskForChanges( { task, onCancel, onSend } ) {
	const [ comment, setComment ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ sending, setSending ] = useState( false );

	const submit = async ( event ) => {
		event?.preventDefault();
		if ( ! comment.trim() ) {
			setError( __( 'Say what needs to change.', 'editorialorbit' ) );
			return;
		}
		setSending( true );
		setError( '' );
		try {
			await onSend( comment );
		} catch ( failure ) {
			setError(
				failure?.data?.params?.comment || errorMessage( failure )
			);
			setSending( false );
		}
	};

	return (
		<form className="eo-home__ask" onSubmit={ submit }>
			<FormField
				label={ __( 'What needs to change?', 'editorialorbit' ) }
				error={ error || undefined }
				counter={
					comment.length > MAX_COMMENT * 0.9
						? { value: comment.length, max: MAX_COMMENT }
						: undefined
				}
			>
				<Textarea
					variant="comment"
					rows={ 3 }
					maxRows={ 8 }
					maxLength={ MAX_COMMENT }
					value={ comment }
					onChange={ ( value ) => setComment( value ) }
					submitOnModEnter
					// The box opens on purpose, so it takes focus (SCR-CORE-05 a11y).
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
					onKeyDown={ ( event ) => {
						if ( event.key === 'Escape' ) {
							event.preventDefault();
							onCancel();
						}
					} }
				/>
			</FormField>
			<div className="eo-home__ask-actions">
				<Button variant="tertiary" size="sm" onClick={ onCancel }>
					{ __( 'Cancel', 'editorialorbit' ) }
				</Button>
				<Button
					type="submit"
					variant="primary"
					size="sm"
					loading={ sending }
					aria-label={ sprintf(
						/* translators: %s: task title. */
						__( 'Ask for changes on %s', 'editorialorbit' ),
						task.display_title || task.title
					) }
				>
					{ __( 'Ask for changes', 'editorialorbit' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * @param {Object}   props
 * @param {Object[]} props.tasks     Tasks waiting for my approval.
 * @param {Object}   props.calls     homeCalls().
 * @param {string}   props.adminUrl  wp-admin URL.
 * @param {Function} props.onChanged Reload after an action settles.
 */
export function ApprovalBlock( { tasks, calls, adminUrl, onChanged } ) {
	const dates = useHomeDates();
	const toast = useToast();
	const [ hidden, setHidden ] = useState( () => new Set() );
	const [ openId, setOpenId ] = useState( null );
	const [ busyId, setBusyId ] = useState( null );
	const askButtons = useRef( {} );
	const headingId = 'eo-home-approvals';

	const hide = ( id, yes ) =>
		setHidden( ( previous ) => {
			const next = new Set( previous );
			if ( yes ) {
				next.add( id );
			} else {
				next.delete( id );
			}
			return next;
		} );

	const approve = async ( task ) => {
		const title = task.display_title || task.title;
		setBusyId( task.id );
		try {
			const result = await calls.approve( task.id );
			hide( task.id, true );
			const message = sprintf(
				/* translators: %s: task title. */
				__( 'Approved “%s”', 'editorialorbit' ),
				title
			);
			if ( result?.undo_token ) {
				toast.show( {
					message,
					onUndo: async () => {
						await calls.undoApprove( task.id, result.undo_token );
						hide( task.id, false );
						onChanged();
					},
					onExpire: onChanged,
				} );
			} else {
				toast.show( { variant: 'success', message } );
				onChanged();
			}
		} catch {
			hide( task.id, false );
			toast.show( {
				variant: 'error',
				message: sprintf(
					/* translators: %s: task title. */
					__( 'Couldn’t approve “%s”. Try again.', 'editorialorbit' ),
					title
				),
			} );
		} finally {
			setBusyId( null );
		}
	};

	const closeBox = ( id ) => {
		setOpenId( null );
		askButtons.current[ id ]?.focus();
	};

	const sendBack = async ( task, comment ) => {
		await calls.requestChanges( task.id, comment );
		setOpenId( null );
		hide( task.id, true );
		toast.show( {
			message: task.author?.name
				? sprintf(
						/* translators: %s: who the task goes back to. */
						__( 'Sent back to %s', 'editorialorbit' ),
						task.author.name
				  )
				: __( 'Sent back', 'editorialorbit' ),
		} );
		onChanged();
	};

	const visible = tasks.filter( ( task ) => ! hidden.has( task.id ) );
	if ( ! visible.length ) {
		return null;
	}

	const now = Date.now();

	return (
		<section className="eo-home__block" aria-labelledby={ headingId }>
			<div className="eo-home__block-head">
				<h2 id={ headingId } className="eo-home__block-title">
					{ __( 'Waiting for your approval', 'editorialorbit' ) }{ ' ' }
					<span className="eo-home__block-count">
						{ visible.length }
					</span>
				</h2>
			</div>
			<div className="eo-home__surface">
				<List
					variant="flush"
					label={ __(
						'Waiting for your approval',
						'editorialorbit'
					) }
				>
					{ visible.map( ( task ) => {
						const title = task.display_title || task.title;
						const open = openId === task.id;
						const preview = previewUrl( adminUrl, task );
						// Who submitted it and when (the approval step's start); older
						// responses fall back to the author and the last change.
						const currentStep = task.run?.current_step;
						const sender = currentStep?.submitted_by?.name
							? currentStep.submitted_by
							: task.author || null;
						const who = [
							sender?.name,
							shortAgo(
								currentStep?.started_at || task.updated_at,
								now,
								dates.weekday,
								dates.shortDate
							),
						]
							.filter( Boolean )
							.join( ' · ' );
						return [
							<ListItem
								key={ task.id }
								className={
									open
										? 'eo-home__approval is-open'
										: 'eo-home__approval'
								}
								title={ title }
								href={ task.page_url }
								leading={
									<Avatar
										name={ sender?.name || '' }
										id={ sender?.id }
										src={ sender?.avatar }
										size="md"
										decorative
									/>
								}
								secondary={
									<RowSecondary
										campaign={ task.campaign }
										text={ who }
									/>
								}
								trailing={
									<DueChip
										label={
											task.due_at
												? sprintf(
														/* translators: %s: due date, e.g. "10 Nov". */
														__(
															'Due %s',
															'editorialorbit'
														),
														dates.shortDate(
															task.due_at
														)
												  )
												: ''
										}
										overdue={ isOverdue(
											task,
											dates.today,
											dates.toLocalDate
										) }
									/>
								}
								actions={
									<>
										{ preview && (
											<a
												className="eo-home__preview"
												href={ preview }
												target="_blank"
												rel="noreferrer"
												aria-label={ sprintf(
													/* translators: %s: task title. */
													__(
														'Preview %s (opens in a new tab)',
														'editorialorbit'
													),
													title
												) }
											>
												{ __(
													'Preview',
													'editorialorbit'
												) }
											</a>
										) }
										<Button
											ref={ ( node ) => {
												askButtons.current[ task.id ] =
													node;
											} }
											variant="tertiary"
											size="sm"
											aria-expanded={ open }
											aria-label={ sprintf(
												/* translators: %s: task title. */
												__(
													'Ask for changes on %s',
													'editorialorbit'
												),
												title
											) }
											onClick={ () =>
												open
													? closeBox( task.id )
													: setOpenId( task.id )
											}
										>
											{ __(
												'Ask for changes',
												'editorialorbit'
											) }
										</Button>
										<Button
											variant="secondary"
											size="sm"
											className="eo-home__approve"
											icon={ IconCheck }
											loading={ busyId === task.id }
											aria-label={ sprintf(
												/* translators: %s: task title. */
												__(
													'Approve %s',
													'editorialorbit'
												),
												title
											) }
											onClick={ () => approve( task ) }
										>
											{ __(
												'Approve',
												'editorialorbit'
											) }
										</Button>
									</>
								}
							/>,
							open && (
								<li
									key={ `ask-${ task.id }` }
									className="eo-home__ask-row"
								>
									<AskForChanges
										task={ task }
										onCancel={ () => closeBox( task.id ) }
										onSend={ ( comment ) =>
											sendBack( task, comment )
										}
									/>
								</li>
							),
						];
					} ) }
				</List>
			</div>
		</section>
	);
}
