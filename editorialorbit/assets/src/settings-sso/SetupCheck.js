/**
 * Check set-up (R751): do automatic account updates send the same ID people sign in with?
 * Reads `GET /sso/connections/{id}/check` and shows each warning with the people it is about
 * and a link to the provider's guide. Nothing is changed.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Banner, Button, useAnnounce } from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';

/**
 * The warnings of a check result.
 *
 * @param {Object} result `{checks: [...]}`.
 * @return {Array} Checks that didn't pass.
 */
export function setupWarnings( result ) {
	return ( result?.checks || [] ).filter(
		( check ) => ! check.ok && ! check.skipped
	);
}

/**
 * "{list}" and "and N more" for the people a warning is about.
 *
 * @param {Object} check A check.
 * @return {string} Sentence.
 */
export function peopleLine( check ) {
	const shown = ( check.people || [] ).join( ', ' );
	const more = ( check.count || 0 ) - ( check.people || [] ).length;
	if ( more <= 0 ) {
		return shown;
	}
	return sprintf(
		/* translators: 1: a list of people, 2: how many more. */
		_n(
			'%1$s and %2$d more',
			'%1$s and %2$d more',
			more,
			'editorialorbit'
		),
		shown,
		more
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 */
export function SetupCheck( { api, connection } ) {
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );
	const announce = useAnnounce();

	const run = async () => {
		setBusy( true );
		setError( '' );
		try {
			const next = await api(
				`/sso/connections/${ connection.id }/check`
			);
			setResult( next );
			announce(
				setupWarnings( next ).length
					? __(
							'Check set-up found something to fix.',
							'editorialorbit'
					  )
					: __(
							'Check set-up found nothing to fix.',
							'editorialorbit'
					  )
			);
		} catch ( failed ) {
			setError( errorMessage( failed ) );
		}
		setBusy( false );
	};

	const warnings = setupWarnings( result );

	return (
		<div className="eo-sso-check" aria-live="polite">
			<p className="eo-sso__help">
				{ __(
					'Checks that automatic account updates send the same ID people sign in with, so their first sign-in works.',
					'editorialorbit'
				) }
			</p>
			<Button variant="secondary" loading={ busy } onClick={ run }>
				{ __( 'Check set-up', 'editorialorbit' ) }
			</Button>
			{ error && <Banner kind="error">{ error }</Banner> }
			{ result && ! warnings.length && (
				<Banner kind="success">
					{ __( 'Nothing to fix.', 'editorialorbit' ) }{ ' ' }
					{ ( result.checks || [] )
						.map( ( check ) => check.message )
						.filter( Boolean )
						.join( ' ' ) }
				</Banner>
			) }
			{ warnings.map( ( check ) => (
				<Banner key={ check.key } kind="warning">
					<p>{ check.message }</p>
					{ check.count > 0 && (
						<p>
							{ sprintf(
								/* translators: %s: people, e.g. "maya@lumen.com, sam@lumen.com and 3 more". */
								__( 'Affected: %s', 'editorialorbit' ),
								peopleLine( check )
							) }
						</p>
					) }
					{ check.guide_url && (
						<p>
							<a
								href={ check.guide_url }
								target="_blank"
								rel="noreferrer"
							>
								{ __(
									'How to change the mapping (opens in a new tab)',
									'editorialorbit'
								) }
							</a>
						</p>
					) }
				</Banner>
			) ) }
		</div>
	);
}
