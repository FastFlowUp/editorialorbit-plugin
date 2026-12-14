/**
 * "Edit in WordPress instead" (SCR-WF-07, EO-WF-031, R35, R48, R51g) and "Edit in
 * EditorialOrbit again": the two confirmations, shared by the task page's More menu and the
 * managed-post notice on `post.php` (SCR-WF-08). "Detach" and "re-attach" are code words only
 * (ux-guidelines §3).
 *
 * - Move: a reason of 10–5,000 characters is required; there is no typed confirmation, the
 *   named red button and the reason are enough (R51g). `POST /tasks/{id}/detach {reason}`.
 * - Move back: `POST /tasks/{id}/reattach {confirm: true}`; the post's current text becomes
 *   the editor's text as a new version and EditorialOrbit updates the post again.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Dialog, FormField, Textarea } from '@editorialorbit/ui';

export const REASON_MIN = 10;
export const REASON_MAX = 5000;

/**
 * The REST calls.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {{detach: Function, reattach: Function}} Calls.
 */
export function moveCalls( fetcher ) {
	return {
		detach: ( id, reason ) =>
			fetcher( `/tasks/${ id }/detach`, {
				method: 'POST',
				data: { reason },
			} ),
		reattach: ( id ) =>
			fetcher( `/tasks/${ id }/reattach`, {
				method: 'POST',
				data: { confirm: true },
			} ),
	};
}

/**
 * Why the reason can't be sent yet, or '' when it can.
 *
 * @param {string} reason Reason as typed.
 * @return {string} Text.
 */
export function reasonProblem( reason ) {
	const length = String( reason || '' ).trim().length;
	if ( length < REASON_MIN ) {
		return sprintf(
			/* translators: %d: shortest reason, in characters. */
			__(
				'Say why in at least %d characters. It’s saved to the Activity log.',
				'editorialorbit'
			),
			REASON_MIN
		);
	}
	if ( length > REASON_MAX ) {
		return __(
			'Keep the reason under 5,000 characters.',
			'editorialorbit'
		);
	}
	return '';
}

/**
 * What moving the post means, in plain words.
 *
 * @param {number} sites Other sites it publishes to.
 * @return {string} Text.
 */
export function moveImpact( sites ) {
	const base = __(
		'EditorialOrbit stops updating this post, and it opens in the WordPress editor. Comments in the text, suggestions and versions stay in EditorialOrbit but no longer reach the post. The steps and the approval check still apply.',
		'editorialorbit'
	);
	if ( ! sites ) {
		return base;
	}
	return `${ base } ${ sprintf(
		/* translators: %d: number of other sites. */
		_n(
			'Its copy on %d other site stays as it is.',
			'Its copies on %d other sites stay as they are.',
			sites,
			'editorialorbit'
		),
		sites
	) }`;
}

/**
 * Edit in WordPress instead (SCR-WF-07).
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {number}   [props.sites]      Other sites the task publishes to.
 * @param {Function} props.onConfirm    `( reason ) => Promise`; a rejection shows in the dialog.
 */
export function MoveToWordPressDialog( {
	open,
	onOpenChange,
	sites = 0,
	onConfirm,
} ) {
	const [ reason, setReason ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setReason( '' );
		}
	}, [ open ] );

	const problem = reasonProblem( reason );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __(
				'Edit this post in WordPress instead?',
				'editorialorbit'
			) }
			description={ moveImpact( sites ) }
			primaryAction={ {
				label: __( 'Edit in WordPress instead', 'editorialorbit' ),
				tone: 'danger',
				disabledReason: problem || undefined,
				onAction: () => onConfirm( reason.trim() ),
			} }
		>
			<FormField
				label={ __( 'Reason', 'editorialorbit' ) }
				required
				help={ __( 'Saved to the Activity log.', 'editorialorbit' ) }
				counter={
					reason.length > REASON_MAX * 0.9
						? { value: reason.length, max: REASON_MAX }
						: undefined
				}
			>
				<Textarea
					rows={ 3 }
					maxRows={ 8 }
					maxLength={ REASON_MAX }
					value={ reason }
					placeholder={ __(
						'For example: needs a custom block layout for the partner portal.',
						'editorialorbit'
					) }
					onChange={ ( next ) => setReason( next ) }
				/>
			</FormField>
		</Dialog>
	);
}

/**
 * Edit in EditorialOrbit again (the re-attach confirmation, EO-WF-031 AC4, EO-WF-032 AC2).
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Function} props.onConfirm    `() => Promise`; a rejection shows in the dialog.
 */
export function MoveBackDialog( { open, onOpenChange, onConfirm } ) {
	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __(
				'Edit this post in EditorialOrbit again?',
				'editorialorbit'
			) }
			description={ __(
				'The post’s current text, including changes made in WordPress, becomes the text in EditorialOrbit as a new version. After that, EditorialOrbit updates the post again and the WordPress editor is locked.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: __( 'Edit in EditorialOrbit again', 'editorialorbit' ),
				onAction: () => onConfirm(),
			} }
		/>
	);
}

/**
 * Which of the two the person may do now: `detach` (a managed post), `reattach` (a post
 * edited in WordPress) or '' (no `eorb_detach_post`, or no post EditorialOrbit wrote).
 *
 * @param {Object|null} task The Task shape (`can.detach`, `managed`, `detached`).
 * @return {''|'detach'|'reattach'} Action.
 */
export function moveAction( task ) {
	if ( ! task?.can?.detach || ! task.post_id ) {
		return '';
	}
	if ( task.detached ) {
		return 'reattach';
	}
	return task.managed ? 'detach' : '';
}

/**
 * The task page's side of it: the More menu item, both dialogs, and `detach=1` (the link of
 * the managed-post notice without JavaScript) or `reattach=1` (the Classic Editor notice's
 * link) opening its dialog once.
 *
 * @param {Object}   options
 * @param {Object}   options.task      The task (null while loading).
 * @param {Function} options.api       Fetcher from createApi().
 * @param {Object}   options.toast     useToast().
 * @param {Function} options.fetchTask `( {quiet} ) => Promise`: reload the task.
 * @return {{items: Object[], dialogs: Element}} More menu items and the dialogs.
 */
export function useMoveToWordPress( { task, api, toast, fetchTask } ) {
	const calls = useMemo( () => moveCalls( api ), [ api ] );
	const [ open, setOpen ] = useState( '' );
	const asked = useRef( false );
	const action = moveAction( task );

	useEffect( () => {
		if ( asked.current || ! task ) {
			return;
		}
		asked.current = true;
		const url = new URL( window.location.href );
		// `reattach=1`: the Classic Editor notice's link without a dialog of its own (M1-T91).
		const asks = [ 'detach', 'reattach' ].find(
			( key ) => url.searchParams.get( key ) === '1'
		);
		if ( ! asks ) {
			return;
		}
		url.searchParams.delete( asks );
		window.history.replaceState( null, '', url.toString() );
		if ( moveAction( task ) === asks ) {
			setOpen( asks );
		}
	}, [ task ] );

	const items = [];
	if ( action === 'detach' ) {
		items.push( {
			id: 'detach',
			label: __( 'Edit in WordPress instead…', 'editorialorbit' ),
			onSelect: () => setOpen( 'detach' ),
		} );
	} else if ( action === 'reattach' ) {
		items.push( {
			id: 'reattach',
			label: __( 'Edit in EditorialOrbit again…', 'editorialorbit' ),
			onSelect: () => setOpen( 'reattach' ),
		} );
	}

	const close = ( next ) => ! next && setOpen( '' );

	const dialogs = (
		<>
			<MoveToWordPressDialog
				open={ open === 'detach' }
				onOpenChange={ close }
				sites={ Math.max( 0, ( task?.targets?.length || 0 ) - 1 ) }
				onConfirm={ async ( reason ) => {
					await calls.detach( task.id, reason );
					toast.show( {
						variant: 'success',
						message: __(
							'Moved to WordPress. The post now opens in the WordPress editor.',
							'editorialorbit'
						),
					} );
					await fetchTask( { quiet: true } );
				} }
			/>
			<MoveBackDialog
				open={ open === 'reattach' }
				onOpenChange={ close }
				onConfirm={ async () => {
					const result = await calls.reattach( task.id );
					const warnings = result?.warnings?.length || 0;
					toast.show( {
						variant: warnings ? 'neutral' : 'success',
						message: warnings
							? sprintf(
									/* translators: %d: number of parts kept as HTML. */
									_n(
										'Back in EditorialOrbit. %d part of the post is kept as HTML.',
										'Back in EditorialOrbit. %d parts of the post are kept as HTML.',
										warnings,
										'editorialorbit'
									),
									warnings
							  )
							: __( 'Back in EditorialOrbit.', 'editorialorbit' ),
					} );
					await fetchTask( { quiet: true } );
				} }
			/>
		</>
	);

	return { items, dialogs };
}
