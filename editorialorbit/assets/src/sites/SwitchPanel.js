/**
 * Switch main site? (SCR-HUB-08, EO-HUB-020, M2-T54) on a full-plugin site paired as a
 * destination: a code from another main site, or the main site's new address, waits for this
 * site's administrator. Uses `GET|POST /pairing/switch` (the Connector's routes, served by
 * the plugin's copy of connector-core).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Banner, Button, Card, Dialog, useToast } from '@editorialorbit/ui';

/**
 * Host of an address, for the buttons.
 *
 * @param {string} url Address.
 * @return {string} Host.
 */
export function hostOf( url ) {
	try {
		return new URL( url ).host;
	} catch {
		return String( url || '' );
	}
}

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Function} props.onChange Reload the card after a decision.
 */
export function SwitchPanel( { api, onChange } ) {
	const toast = useToast();
	const [ view, setView ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ error, setError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setView( ( await api( '/pairing/switch' ) )?.pending || null );
		} catch {
			setView( null );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( ! view ) {
		return null;
	}

	const current = view.current || {};
	const next = view.new || {};
	const decide = async ( decision, message ) => {
		setError( '' );
		try {
			await api( '/pairing/switch', {
				method: 'POST',
				data: { decision },
			} );
			toast.show( { variant: 'success', message } );
			setConfirming( false );
			setView( null );
			onChange();
		} catch ( failed ) {
			setError(
				failed?.message ||
					__( 'That didn’t work. Try again.', 'editorialorbit' )
			);
		}
	};

	if ( view.type === 'moved' ) {
		return (
			<Banner
				kind="warning"
				className="eo-sites__switch"
				actions={
					<>
						<Button
							variant="secondary"
							onClick={ () =>
								decide(
									'not_now',
									__( 'Nothing changed', 'editorialorbit' )
								)
							}
						>
							{ __( 'Not now', 'editorialorbit' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () =>
								decide(
									'approve_move',
									__(
										'New address approved',
										'editorialorbit'
									)
								)
							}
						>
							{ __(
								'Approve the new address',
								'editorialorbit'
							) }
						</Button>
					</>
				}
			>
				{ sprintf(
					/* translators: 1: main site, 2: its new address. */
					__( '%1$s says it moved to %2$s.', 'editorialorbit' ),
					hostOf( current.url ),
					hostOf( next.url )
				) }{ ' ' }
				{ sprintf(
					/* translators: %s: main site. */
					__(
						'The request is signed with %s’s security key. Approve only if you know about the move.',
						'editorialorbit'
					),
					hostOf( current.url )
				) }
				{ error && <p className="eo-sites__error">{ error }</p> }
			</Banner>
		);
	}

	return (
		<Card
			as="section"
			className="eo-sites__switch"
			title={ __( 'Switch main site?', 'editorialorbit' ) }
		>
			<ul className="eo-sites__switch-cards">
				<li>
					<h3>{ __( 'Now', 'editorialorbit' ) }</h3>
					<p>
						{ current.name } · { hostOf( current.url ) }
						{ current.environment
							? ` · ${ current.environment }`
							: '' }
					</p>
					{ typeof current.posts === 'number' && (
						<p>
							{ sprintf(
								/* translators: %d: number of posts. */
								__( '%d posts came from it', 'editorialorbit' ),
								current.posts
							) }
						</p>
					) }
				</li>
				<li>
					<h3>{ __( 'New', 'editorialorbit' ) }</h3>
					<p>
						{ next.name } · { hostOf( next.url ) }
						{ next.environment ? ` · ${ next.environment }` : '' }
					</p>
				</li>
			</ul>
			<p>
				{ sprintf(
					/* translators: %s: current main site. */
					__(
						'%s will stop sending content here. Posts it sent stay on this site.',
						'editorialorbit'
					),
					hostOf( current.url )
				) }
			</p>
			{ error && <Banner kind="error">{ error }</Banner> }
			<div className="eo-sites__switch-actions">
				<Button
					variant="secondary"
					onClick={ () =>
						decide(
							'keep',
							sprintf(
								/* translators: %s: current main site. */
								__( 'Still connected to %s', 'editorialorbit' ),
								hostOf( current.url )
							)
						)
					}
				>
					{ sprintf(
						/* translators: %s: current main site. */
						__( 'Keep %s', 'editorialorbit' ),
						hostOf( current.url )
					) }
				</Button>
				<Button
					variant="primary"
					onClick={ () => setConfirming( true ) }
				>
					{ sprintf(
						/* translators: %s: new main site. */
						__( 'Switch to %s', 'editorialorbit' ),
						hostOf( next.url )
					) }
				</Button>
			</div>
			<Dialog
				open={ confirming }
				onOpenChange={ ( open ) => ! open && setConfirming( false ) }
				size="sm"
				title={ sprintf(
					/* translators: %s: new main site. */
					__( 'Switch to %s?', 'editorialorbit' ),
					hostOf( next.url )
				) }
				description={ sprintf(
					/* translators: 1: current main site, 2: number of posts. */
					__(
						'%1$s won’t be able to update the %2$d posts it sent.',
						'editorialorbit'
					),
					hostOf( current.url ),
					Number( current.posts || 0 )
				) }
				primaryAction={ {
					label: __( 'Switch', 'editorialorbit' ),
					onAction: () =>
						decide(
							'switch',
							sprintf(
								/* translators: %s: new main site. */
								__( 'Now connected to %s', 'editorialorbit' ),
								hostOf( next.url )
							)
						),
				} }
			/>
		</Card>
	);
}
