/**
 * The button for a background file: "Download zip" → "Preparing zip…" → "Zip ready · Download".
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@editorialorbit/ui';

/**
 * @param {Object}   props
 * @param {Object}   props.job        useExport() result.
 * @param {string}   props.label      Idle label ("Download zip", "Export CSV").
 * @param {string}   props.preparing  Busy label ("Preparing zip…").
 * @param {string}   props.ready      Ready label ("Zip ready · Download").
 * @param {Function} props.onStart    Start the export.
 * @param {boolean}  [props.disabled] Can't start now.
 */
export function ExportButton( {
	job,
	label,
	preparing,
	ready,
	onStart,
	disabled = false,
} ) {
	if ( job.state === 'ready' ) {
		return (
			<Button
				variant="secondary"
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
				render={ <a href={ job.url } download /> }
				onClick={ () => window.setTimeout( job.reset, 0 ) }
			>
				{ ready }
			</Button>
		);
	}
	if ( job.state === 'preparing' ) {
		return (
			<Button variant="secondary" loading disabled>
				{ preparing }
			</Button>
		);
	}
	return (
		<span className="eo-library__export">
			{ job.state === 'failed' && (
				<span className="eo-library__export-error" role="alert">
					{ job.error }
				</span>
			) }
			<Button
				variant="secondary"
				disabled={ disabled }
				onClick={ onStart }
			>
				{ job.state === 'failed'
					? __( 'Try again', 'editorialorbit' )
					: label }
			</Button>
		</span>
	);
}
