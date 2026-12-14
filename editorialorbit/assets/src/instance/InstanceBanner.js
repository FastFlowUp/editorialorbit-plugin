/**
 * SCR-CORE-06: the page banner while publishing is paused because this site's address or
 * environment changed, the calm copy and staging banners afterwards, and the restored toast
 * (EO-CORE-018, EO-CORE-019). PHP prints the same banner first (`InstanceBanner.php`), so
 * nothing waits for JavaScript; this mounts over it with the button, the "What's paused"
 * fold and the "What is this site?" dialog (SCR-CORE-07).
 */
import { __, sprintf } from '@wordpress/i18n';
import { useCallback, useEffect, useState } from '@wordpress/element';
import {
	Banner,
	Button,
	DescriptionList,
	Fold,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import { InstanceDialog, COPY, host } from './InstanceDialog';
import { environmentLabel, pausedSummary } from './words';

/**
 * REST calls for the banner.
 *
 * @param {Function} api createApi().
 * @return {Object} Calls.
 */
export function instanceCalls( api ) {
	return {
		load: () => api( '/instance' ),
		markCopy: ( staging ) =>
			api( '/instance/mark-copy', {
				method: 'POST',
				data: { staging: !! staging },
			} ),
		markMoved: () =>
			api( '/instance/mark-moved', {
				method: 'POST',
				data: { confirm: true },
			} ),
		useAsStaging: () =>
			api( '/instance/use-as-staging', { method: 'POST' } ),
		dismiss: () => api( '/instance/dismiss-banner', { method: 'POST' } ),
	};
}

/**
 * The words of a calm banner after a choice.
 *
 * @param {string} kind     `copy` or `staging`.
 * @param {string} original The original address.
 * @return {string} Text.
 */
export function copyText( kind, original ) {
	return kind === 'staging'
		? sprintf(
				/* translators: %s: the original site's address. */
				__(
					"Staging copy of %s. It won't publish to your production sites.",
					'editorialorbit'
				),
				original
		  )
		: sprintf(
				/* translators: %s: the original site's address. */
				__(
					'This is a copy of %s. Publishing is paused.',
					'editorialorbit'
				),
				original
		  );
}

/**
 * The toast after "This is the new home".
 *
 * @param {string} from     The old address.
 * @param {string} to       The new address.
 * @param {number} notified Connected sites asked to approve it.
 * @return {string} Message.
 */
export function movedMessage( from, to, notified ) {
	if ( notified > 0 ) {
		return sprintf(
			/* translators: 1: old address, 2: new address, 3: number of connected sites. */
			__(
				'%1$s now lives at %2$s. %3$d sites were asked to approve it.',
				'editorialorbit'
			),
			from,
			to,
			notified
		);
	}
	return sprintf(
		/* translators: 1: old address, 2: new address. */
		__( '%1$s now lives at %2$s.', 'editorialorbit' ),
		from,
		to
	);
}

/**
 * The banner.
 *
 * @param {Object} props
 * @param {Object} props.data  Server state (`data-eo-instance`).
 * @param {Object} props.calls instanceCalls().
 * @return {Element|null} Banner.
 */
export function InstanceBanner( { data, calls } ) {
	const toast = useToast();
	const [ kind, setKind ] = useState( data.kind );
	const [ original, setOriginal ] = useState( data.original || '' );
	const [ open, setOpen ] = useState( !! data.openDialog );
	const [ instance, setInstance ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ hidden, setHidden ] = useState( false );
	const paused = kind === 'paused';

	useEffect( () => {
		if ( data.restored ) {
			toast.show( { variant: 'success', message: data.restored } );
		}
		// Shown once, on the first render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const load = useCallback( () => {
		setFailed( false );
		calls.load().then(
			( body ) => setInstance( body ),
			() => setFailed( true )
		);
	}, [ calls ] );

	useEffect( () => {
		if ( data.canManage && ( paused || open ) && ! instance ) {
			load();
		}
	}, [ data.canManage, paused, open, instance, load ] );

	const choose = async ( choice, staging ) => {
		try {
			if ( choice === COPY ) {
				const body = await calls.markCopy( staging );
				const next = body?.instance;
				setOriginal( host( next?.copy_of?.url ) || data.recorded?.url );
				setInstance( next || null );
				setKind( staging ? 'staging' : 'copy' );
				toast.show( {
					variant: 'success',
					message: __( 'Marked as a copy', 'editorialorbit' ),
				} );
				return;
			}
			const body = await calls.markMoved();
			setKind( null );
			toast.show( {
				variant: 'success',
				message: movedMessage(
					host( instance?.url ) || data.recorded?.url,
					host( body?.instance?.url ),
					body?.sites_notified || 0
				),
			} );
		} catch ( error ) {
			if ( error?.code === 'eorb_not_in_safe_mode' ) {
				setOpen( false );
				setKind( null );
				toast.show( { message: error.message } );
				return;
			}
			throw new Error(
				__(
					"Couldn't save. Nothing changed. Try again.",
					'editorialorbit'
				)
			);
		}
	};

	const useAsStaging = async () => {
		try {
			await calls.useAsStaging();
			setKind( 'staging' );
			toast.show( {
				variant: 'success',
				message: __(
					'This copy is now a staging site',
					'editorialorbit'
				),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message:
					error?.message ||
					__(
						"Couldn't save. Nothing changed. Try again.",
						'editorialorbit'
					),
			} );
		}
	};

	const dismiss = () => {
		setHidden( true );
		calls.dismiss().catch( () => {} );
	};

	const dialog = data.canManage && (
		<InstanceDialog
			open={ open }
			onOpenChange={ setOpen }
			instance={ instance }
			failed={ failed }
			onChoose={ choose }
		/>
	);

	if ( hidden || ! kind ) {
		return dialog || null;
	}

	if ( kind === 'paused_readonly' ) {
		return (
			<Banner kind="warning" placement="page">
				<p>
					{ __(
						'Publishing is paused while an administrator checks this site.',
						'editorialorbit'
					) }
				</p>
			</Banner>
		);
	}

	if ( kind === 'copy' || kind === 'staging' ) {
		return (
			<>
				<Banner
					kind="info"
					placement="page"
					className="eo-instance-banner__calm"
					dismissible
					onDismiss={ dismiss }
					actions={
						<>
							<StatusPill
								status={
									kind === 'staging' ? 'staging' : 'copy'
								}
								label={
									kind === 'staging'
										? environmentLabel( 'staging' )
										: __( 'Copy', 'editorialorbit' )
								}
								size="sm"
							/>
							{ kind === 'copy' && (
								<Button
									variant="secondary"
									size="sm"
									onClick={ useAsStaging }
								>
									{ __( 'Use as staging', 'editorialorbit' ) }
								</Button>
							) }
						</>
					}
				>
					<p>{ copyText( kind, original ) }</p>
				</Banner>
				{ dialog }
			</>
		);
	}

	const summary = pausedSummary( instance?.safe_mode?.held );

	return (
		<>
			<Banner
				kind="error"
				placement="page"
				// role="alert" on the first page only; later pages are a plain labelled
				// region, so screen readers aren't interrupted on every page.
				role={ data.first ? 'alert' : undefined }
				actions={
					<Button
						variant="primary"
						size="sm"
						onClick={ () => setOpen( true ) }
					>
						{ __( 'Choose what this site is', 'editorialorbit' ) }
					</Button>
				}
			>
				<p>{ data.banner?.text }</p>
				<Fold
					variant="plain"
					title={ __( "What's paused", 'editorialorbit' ) }
					summary={
						summary ||
						__(
							'Scheduled tasks · connected sites · emails · background jobs',
							'editorialorbit'
						)
					}
					className="eo-instance-banner__fold"
				>
					{ failed && (
						<p>
							{ __(
								"Couldn't load the details. Reload the page.",
								'editorialorbit'
							) }
						</p>
					) }
					{ instance && (
						<DescriptionList
							variant="compact"
							items={ [
								{
									term: __( 'Recorded', 'editorialorbit' ),
									value: `${
										instance.url
									} · ${ environmentLabel(
										instance.environment
									) }`,
								},
								{
									term: __( 'Now', 'editorialorbit' ),
									value: `${
										instance.current?.url
									} · ${ environmentLabel(
										instance.current?.environment
									) }`,
								},
								{
									term: __( 'Paused', 'editorialorbit' ),
									value:
										summary ||
										__(
											'Nothing waiting',
											'editorialorbit'
										),
								},
							] }
						/>
					) }
				</Fold>
			</Banner>
			{ dialog }
		</>
	);
}
