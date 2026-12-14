/**
 * Another image optimiser is active (SCR-IMG-06; EO-IMG-008): replaces the page body.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Banner, Button, EmptyState, useToast } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';

/**
 * @param {Object}   props
 * @param {Object}   props.boot `window.eorbImages`.
 * @param {Function} props.api  REST client.
 */
export default function ConflictBody( { boot, api } ) {
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const plugin = boot.activePlugin || boot.conflict?.plugin || '';
	const pluginsUrl = boot.pluginsUrl || 'plugins.php';

	const turnOn = async () => {
		setBusy( true );
		setError( '' );
		try {
			await api( '/modules', {
				method: 'PUT',
				data: { modules: { images: true } },
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Image optimisation is on', 'editorialorbit' ),
			} );
			window.location.reload();
		} catch ( failure ) {
			setError( errorMessage( failure ) );
			setBusy( false );
		}
	};

	const goToPlugins = (
		<Button
			variant="secondary"
			// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
			render={ <a href={ pluginsUrl } /> }
		>
			{ __( 'Go to Plugins', 'editorialorbit' ) }
		</Button>
	);

	if ( boot.activePlugin ) {
		return (
			<div className="eo-img eo-img--conflict">
				{ boot.conflict && (
					<Banner kind="warning">{ boot.conflict.message }</Banner>
				) }
				<EmptyState
					size="page"
					message={ sprintf(
						/* translators: %s: plugin name, e.g. "Smush". */
						__(
							'Using %s instead? You can leave this off.',
							'editorialorbit'
						),
						plugin
					) }
					action={ goToPlugins }
				/>
			</div>
		);
	}

	return (
		<div className="eo-img eo-img--conflict">
			<Banner
				kind={ error ? 'error' : 'info' }
				actions={
					<Button
						variant="primary"
						onClick={ turnOn }
						loading={ busy }
					>
						{ __(
							'Turn image optimisation back on',
							'editorialorbit'
						) }
					</Button>
				}
			>
				{ error ||
					sprintf(
						/* translators: %s: plugin name. */
						__( '%s is no longer active.', 'editorialorbit' ),
						plugin
					) }
			</Banner>
		</div>
	);
}
