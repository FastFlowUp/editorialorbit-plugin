/**
 * The connection code a site admin pastes in the Connector (SCR-HUB-02 step 2): selectable
 * mono text, Copy code, a countdown, the connect link, and "Generate a new code".
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, IconCopy, useToast } from '@editorialorbit/ui';
import { clock, secondsLeft } from './model';

/**
 * @param {Object}   props
 * @param {Object}   props.site    Site (`host`, `name`).
 * @param {Object}   props.pairing `{code, connect_url, connect_url_plugin, expires_at}`.
 * @param {Function} props.onRenew Generate a new code.
 */
export function PairingCode( { site, pairing, onRenew } ) {
	const toast = useToast();
	const [ left, setLeft ] = useState( () =>
		secondsLeft( pairing?.expires_at )
	);

	useEffect( () => {
		setLeft( secondsLeft( pairing?.expires_at ) );
		const timer = window.setInterval(
			() => setLeft( secondsLeft( pairing?.expires_at ) ),
			1000
		);
		return () => window.clearInterval( timer );
	}, [ pairing?.expires_at ] );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( pairing.code );
			toast.show( {
				message: __( 'Code copied', 'editorialorbit' ),
			} );
		} catch {
			toast.show( {
				variant: 'error',
				message: __(
					'Couldn’t copy. Select the code and copy it.',
					'editorialorbit'
				),
			} );
		}
	};

	const host = site?.host || site?.name || '';

	return (
		<div className="eo-pairing-code">
			<ol className="eo-pairing-code__steps">
				<li>
					{ sprintf(
						/* translators: %s: site address. */
						__(
							'On %s, install and activate EditorialOrbit from Plugins › Add New, then choose “Connect this site to a main site” in its setup.',
							'editorialorbit'
						),
						host
					) }
				</li>
				<li>
					{ __(
						'In EditorialOrbit › Main site on that site, paste this connection code.',
						'editorialorbit'
					) }
				</li>
			</ol>
			<div className="eo-pairing-code__box">
				<code className="eo-pairing-code__code" tabIndex={ 0 }>
					{ pairing?.code }
				</code>
				<div className="eo-pairing-code__meta">
					<span
						className="eo-pairing-code__expiry"
						aria-live="off"
						data-expired={ left === 0 ? 'true' : undefined }
					>
						{ left > 0
							? sprintf(
									/* translators: %s: minutes and seconds, e.g. 9:52. */
									__( 'Expires in %s', 'editorialorbit' ),
									clock( left )
							  )
							: __( 'This code expired.', 'editorialorbit' ) }
					</span>
					<Button
						size="sm"
						variant="secondary"
						icon={ IconCopy }
						onClick={ copy }
						disabled={ left === 0 }
					>
						{ __( 'Copy code', 'editorialorbit' ) }
					</Button>
					<Button size="sm" variant="tertiary" onClick={ onRenew }>
						{ __( 'Generate a new code', 'editorialorbit' ) }
					</Button>
				</div>
			</div>
			<p className="eo-pairing-code__links">
				{ pairing?.connect_url && (
					<a
						href={ pairing.connect_url }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ sprintf(
							/* translators: %s: site address. */
							__( 'Open Main site on %s', 'editorialorbit' ),
							host
						) }
					</a>
				) }
				{ pairing?.connect_url_plugin && (
					<span className="eo-pairing-code__hint">
						{ __(
							'If that site is a main site itself, paste the code in its Settings › Sites & feeds instead.',
							'editorialorbit'
						) }{ ' ' }
						<a
							href={ pairing.connect_url_plugin }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Open it there', 'editorialorbit' ) }
						</a>
					</span>
				) }
			</p>
		</div>
	);
}
