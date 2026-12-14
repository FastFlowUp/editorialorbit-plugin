/**
 * Check connection (SCR-HUB-05, EO-HUB-005): asks the site for its health and structure now
 * (`POST /sites/{id}/refresh`) and lists what works in plain words, with "Details for support"
 * folded away.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Drawer,
	Fold,
	IconError,
	IconSuccess,
	IconWarning,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { seoPluginName } from './model';

/**
 * The checks of a refresh answer.
 *
 * @param {Object|null} site  Site after the check (from the answer or the error's data).
 * @param {Object|null} error The error, when the check failed.
 * @return {Array<{id: string, state: string, title: string, text: string}>} Checks.
 */
export function checksFor( site, error ) {
	const kind = error?.data?.kind || ( error ? 'unreachable' : 'ok' );
	const reached = ! error || kind !== 'unreachable';
	const trusted = ! error;
	const checks = [
		{
			id: 'reach',
			state: reached ? 'ok' : 'error',
			title: reached
				? __( 'Site can be reached', 'editorialorbit' )
				: __( 'Site can’t be reached', 'editorialorbit' ),
			text:
				reached && site?.elapsed_ms
					? sprintf(
							/* translators: %d: milliseconds. */
							__( 'Answered in %d ms.', 'editorialorbit' ),
							site.elapsed_ms
					  )
					: error?.message || '',
		},
		{
			id: 'trust',
			state: trusted ? 'ok' : 'error',
			title: trusted
				? __( 'Secure connection works', 'editorialorbit' )
				: __( 'Secure connection doesn’t work', 'editorialorbit' ),
			text: trusted
				? __(
						'Requests from this site are accepted.',
						'editorialorbit'
				  )
				: __(
						'The site may need connecting again with a new code.',
						'editorialorbit'
				  ),
		},
	];
	if ( ! trusted ) {
		return checks;
	}
	const health = site?.health || {};
	const outdated = ( site?.flags || [] ).includes( 'outdated' );
	checks.push(
		{
			id: 'version',
			state: outdated ? 'warn' : 'ok',
			title: outdated
				? sprintf(
						/* translators: %s: site name or address. */
						__( 'Update EditorialOrbit on %s', 'editorialorbit' ),
						site?.name || site?.host || ''
				  )
				: __( 'EditorialOrbit is up to date', 'editorialorbit' ),
			text: sprintf(
				/* translators: %s: version. */
				__( 'Version %s.', 'editorialorbit' ),
				site?.connector_version || health.plugin_version || '—'
			),
		},
		{
			id: 'seo',
			state: 'ok',
			title: site?.seo_plugin
				? sprintf(
						/* translators: %s: SEO plugin. */
						__( 'Search titles go to %s', 'editorialorbit' ),
						seoPluginName( site.seo_plugin )
				  )
				: __( 'No SEO plugin found', 'editorialorbit' ),
			text: site?.seo_plugin
				? __(
						'Each post gets its search title and description.',
						'editorialorbit'
				  )
				: __(
						'EditorialOrbit adds the search title and description itself.',
						'editorialorbit'
				  ),
		},
		{
			id: 'details',
			state: 'ok',
			title: sprintf(
				/* translators: 1: WordPress version, 2: PHP version. */
				__( 'WordPress %1$s · PHP %2$s', 'editorialorbit' ),
				health.wp_version || '—',
				health.php_version || '—'
			),
			text: [
				site?.timezone
					? sprintf(
							/* translators: %s: time zone. */
							__( 'Time zone %s.', 'editorialorbit' ),
							site.timezone
					  )
					: '',
				site?.acts_as?.name
					? sprintf(
							/* translators: %s: user name. */
							__( 'Posts are created as %s.', 'editorialorbit' ),
							site.acts_as.name
					  )
					: '',
			]
				.filter( Boolean )
				.join( ' ' ),
		}
	);
	return checks;
}

const ICONS = { ok: IconSuccess, warn: IconWarning, error: IconError };

/**
 * @param {Object}      props
 * @param {Function}    props.api       REST client.
 * @param {Object|null} props.site      The site to check; null closes.
 * @param {Function}    props.onClose   Close.
 * @param {Function}    props.onChanged The list should reload.
 */
export function ConnectionCheck( { api, site, onClose, onChanged } ) {
	const toast = useToast();
	const [ state, setState ] = useState( {
		busy: false,
		site: null,
		error: null,
		at: null,
	} );

	const run = useCallback( async () => {
		if ( ! site ) {
			return;
		}
		setState( { busy: true, site: null, error: null, at: null } );
		try {
			const fresh = await api( `/sites/${ site.id }/refresh`, {
				method: 'POST',
			} );
			setState( {
				busy: false,
				site: fresh,
				error: null,
				at: new Date(),
			} );
		} catch ( error ) {
			setState( {
				busy: false,
				site: error?.data?.site || site,
				error,
				at: new Date(),
			} );
		}
		onChanged?.();
	}, [ api, site, onChanged ] );

	useEffect( () => {
		run();
		// Once per opened site.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ site?.id ] );

	const checks = state.busy ? [] : checksFor( state.site, state.error );
	const report = checks
		.map( ( c ) => `${ c.state.toUpperCase() } ${ c.title }. ${ c.text }` )
		.join( '\n' );

	return (
		<Drawer
			open={ Boolean( site ) }
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ __( 'Check connection', 'editorialorbit' ) }
			size="md"
			footer={
				<div className="eo-sites__drawer-footer">
					<Button
						variant="tertiary"
						disabled={ state.busy }
						onClick={ async () => {
							try {
								await window.navigator.clipboard.writeText(
									report
								);
								toast.show( {
									message: __(
										'Report copied',
										'editorialorbit'
									),
								} );
							} catch {
								toast.show( {
									variant: 'error',
									message: __(
										'Couldn’t copy the report.',
										'editorialorbit'
									),
								} );
							}
						} }
					>
						{ __( 'Copy report', 'editorialorbit' ) }
					</Button>
					<Button
						variant="secondary"
						loading={ state.busy }
						onClick={ run }
					>
						{ __( 'Check again', 'editorialorbit' ) }
					</Button>
				</div>
			}
		>
			{ site && (
				<p className="eo-sites__check-site">
					<strong>{ site.name }</strong>{ ' ' }
					<span className="eo-sites__url">{ site.url }</span>
				</p>
			) }
			{ state.busy ? (
				<SkeletonText
					lines={ 5 }
					label={ __( 'Checking the connection', 'editorialorbit' ) }
				/>
			) : (
				<ul className="eo-sites__checks">
					{ checks.map( ( check ) => {
						const Icon = ICONS[ check.state ];
						return (
							<li
								key={ check.id }
								className="eo-sites__check"
								data-state={ check.state }
							>
								<Icon
									className="eo-sites__check-icon"
									aria-hidden="true"
								/>
								<span>
									<span className="eo-sites__check-title">
										{ check.title }
									</span>
									{ check.text && (
										<span className="eo-sites__check-text">
											{ check.text }
										</span>
									) }
								</span>
							</li>
						);
					} ) }
				</ul>
			) }
			{ ! state.busy && (
				<Fold
					title={ __( 'Details for support', 'editorialorbit' ) }
					variant="plain"
					headingLevel={ 3 }
				>
					<pre className="eo-sites__support">
						{ JSON.stringify(
							{
								url: site?.url,
								checked_at: state.at
									? state.at.toISOString()
									: null,
								error: state.error
									? {
											code: state.error.code,
											kind: state.error.data?.kind,
									  }
									: null,
								health: state.site?.health || null,
							},
							null,
							2
						) }
					</pre>
				</Fold>
			) }
		</Drawer>
	);
}
