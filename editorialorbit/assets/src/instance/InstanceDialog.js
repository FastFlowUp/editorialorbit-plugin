/**
 * SCR-CORE-07 "What is this site?" (EO-CORE-019): one decision, two plain choices with
 * their consequences listed under each, one primary button whose label follows the choice.
 * No typed confirmation (R51g). "Safe mode", "install ID" and "pairing" never appear.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import {
	Banner,
	Checkbox,
	DescriptionList,
	Dialog,
	RadioGroup,
	Radio,
	Skeleton,
} from '@editorialorbit/ui';
import { environmentLabel, pausedSummary } from './words';

export const COPY = 'copy';
export const MOVED = 'moved';

/**
 * The consequences of each choice.
 *
 * @param {string} choice   `copy` or `moved`.
 * @param {Object} instance `GET /instance`.
 * @return {string[]} Lines.
 */
export function consequences( choice, instance ) {
	const original = instance?.url ? host( instance.url ) : '';
	const counts = instance?.safe_mode?.held || {};
	if ( choice === COPY ) {
		const lines = [
			__( 'This site gets its own identity.', 'editorialorbit' ),
			sprintf(
				/* translators: %s: the original address. */
				__(
					'Connections and the license from %s are removed here only. The original keeps them.',
					'editorialorbit'
				),
				original
			),
			__( 'Emails are off on this copy.', 'editorialorbit' ),
		];
		if ( counts.scheduled_tasks > 0 ) {
			lines.push(
				sprintf(
					/* translators: %d: number of scheduled tasks. */
					_n(
						"%d scheduled task won't publish on this copy.",
						"%d scheduled tasks won't publish on this copy.",
						counts.scheduled_tasks,
						'editorialorbit'
					),
					counts.scheduled_tasks
				)
			);
		} else {
			lines.push(
				__( "Scheduled tasks here won't publish.", 'editorialorbit' )
			);
		}
		return lines;
	}
	const lines = [
		sprintf(
			/* translators: %s: the original address. */
			__( 'The address of %s moves here.', 'editorialorbit' ),
			original
		),
		__( 'Publishing carries on from this address.', 'editorialorbit' ),
	];
	if ( counts.connected_sites > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of connected sites. */
				_n(
					'Your %d connected site will be asked to approve the new address.',
					'Your %d connected sites will be asked to approve the new address.',
					counts.connected_sites,
					'editorialorbit'
				),
				counts.connected_sites
			)
		);
	}
	return lines;
}

/**
 * The primary button label for a choice.
 *
 * @param {string|null} choice `copy`, `moved` or null.
 * @return {string} Label.
 */
export function primaryLabel( choice ) {
	return choice === MOVED
		? __( 'Make this the new home', 'editorialorbit' )
		: __( 'Mark as a copy', 'editorialorbit' );
}

/**
 * A plain host from an address.
 *
 * @param {string} url Address.
 * @return {string} Host and path.
 */
export function host( url ) {
	return String( url || '' )
		.replace( /^[a-z][a-z0-9+.-]*:\/\//i, '' )
		.replace( /\/+$/, '' );
}

/**
 * Keep a choice from reaching the dialog's edit tracking.
 *
 * @param {Event} event Change or input event.
 */
function keepClean( event ) {
	event.stopPropagation();
}

/**
 * The dialog.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open change.
 * @param {Object}   props.instance     `GET /instance`, or null while loading.
 * @param {boolean}  props.failed       `GET /instance` failed.
 * @param {Function} props.onChoose     `( choice, staging ) => Promise`; rejects to keep it open.
 * @return {Element} Dialog.
 */
export function InstanceDialog( {
	open,
	onOpenChange,
	instance,
	failed,
	onChoose,
} ) {
	const [ choice, setChoice ] = useState( null );
	const current = instance?.current?.environment || '';
	const [ staging, setStaging ] = useState( current !== 'production' );

	useEffect( () => {
		if ( open ) {
			setChoice( null );
			setStaging( ( current || 'production' ) !== 'production' );
		}
	}, [ open, current ] );

	const loading = ! instance && ! failed;
	const summary = pausedSummary( instance?.safe_mode?.held );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'What is this site?', 'editorialorbit' ) }
			size="md"
			className="eo-instance-dialog"
			primaryAction={ {
				label: primaryLabel( choice ),
				onAction: () => onChoose( choice, choice === COPY && staging ),
				disabledReason:
					! choice || loading
						? __(
								'Choose what this site is first.',
								'editorialorbit'
						  )
						: undefined,
			} }
		>
			{ loading && (
				<div className="eo-instance-dialog__loading">
					<Skeleton width="60%" />
					<Skeleton width="50%" />
				</div>
			) }
			{ failed && (
				<Banner kind="error">
					{ __(
						"Couldn't load the details. Reload the page.",
						'editorialorbit'
					) }
				</Banner>
			) }
			{ instance && (
				<DescriptionList
					variant="compact"
					className="eo-instance-dialog__addresses"
					items={ [
						{
							term: __( 'Recorded', 'editorialorbit' ),
							value: `${ host(
								instance.url
							) } · ${ environmentLabel(
								instance.environment
							) }`,
						},
						{
							term: __( 'Now', 'editorialorbit' ),
							value: `${ host(
								instance.current?.url
							) } · ${ environmentLabel( current ) }`,
						},
					] }
				/>
			) }
			{ /* A choice, not an edit: Esc and Cancel close without "Discard changes?" (SCR-CORE-07). */ }
			<div onChange={ keepClean } onInput={ keepClean }>
				<RadioGroup
					label={ __( 'What is this site?', 'editorialorbit' ) }
					variant="card"
					value={ choice ?? '' }
					onChange={ setChoice }
					className="eo-instance-dialog__choices"
				>
					<Radio
						value={ COPY }
						label={ __( 'This is a copy', 'editorialorbit' ) }
						description={
							<>
								<span className="eo-instance-dialog__lead">
									{ sprintf(
										/* translators: %s: the original address. */
										__(
											"A staging copy, a backup restore or a test site. It stays paused, gets its own identity and stops using %s's connections.",
											'editorialorbit'
										),
										host( instance?.url )
									) }
								</span>
								<ul className="eo-instance-dialog__list">
									{ consequences( COPY, instance ).map(
										( line ) => (
											<li key={ line }>{ line }</li>
										)
									) }
								</ul>
							</>
						}
					/>
					<div className="eo-instance-dialog__staging">
						<Checkbox
							checked={ staging }
							onChange={ setStaging }
							disabled={ choice === MOVED }
							label={ __(
								'Use it as a staging site',
								'editorialorbit'
							) }
							description={ __(
								'Publishing here works, but never to your production sites.',
								'editorialorbit'
							) }
						/>
					</div>
					<Radio
						value={ MOVED }
						label={ __( 'This is the new home', 'editorialorbit' ) }
						description={
							<>
								<span className="eo-instance-dialog__lead">
									{ sprintf(
										/* translators: %s: the original address. */
										__(
											'%s moved here. Publishing carries on from this address.',
											'editorialorbit'
										),
										host( instance?.url )
									) }
								</span>
								<ul className="eo-instance-dialog__list">
									{ consequences( MOVED, instance ).map(
										( line ) => (
											<li key={ line }>{ line }</li>
										)
									) }
								</ul>
							</>
						}
					/>
				</RadioGroup>
			</div>
			{ choice === MOVED && current && current !== 'production' && (
				<Banner kind="warning">
					{ __(
						"This site says it's a staging site. If it's really your new home, set WP_ENVIRONMENT_TYPE to production first.",
						'editorialorbit'
					) }
				</Banner>
			) }
			{ summary && (
				<p className="eo-instance-dialog__paused">
					{ sprintf(
						/* translators: %s: what is paused, e.g. "7 scheduled tasks · 2 connected sites". */
						__( 'Paused now: %s', 'editorialorbit' ),
						summary
					) }
				</p>
			) }
		</Dialog>
	);
}
