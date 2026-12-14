/**
 * **Image tools on this server** (SCR-IMG-01; EO-IMG-001): one pill per format, Check again.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Banner, Button, Card, StatusPill, Tooltip } from '@editorialorbit/ui';
import { editorLine, LABELS, pillState } from './utils';

const SHOWN = [ 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic' ];

// Hex colours: StatusPill derives a custom pill's text, fill and border from a hex value.
const TONES = {
	yes: '#1f7a4d',
	read: '#9a6200',
	no: '#6b6f76',
};

/**
 * @param {Object}      props
 * @param {Object|null} props.caps     `GET /images/capabilities`, null while checking.
 * @param {boolean}     props.checking A check is running.
 * @param {Function}    props.onCheck  Check again.
 */
export default function ServerTools( { caps, checking, onCheck } ) {
	const checkedAt = caps?.checked_at ? new Date( caps.checked_at ) : null;
	const via = caps?.editor === 'imagick' ? 'Imagick' : 'GD';

	return (
		<Card
			as="section"
			title={ __( 'Image tools on this server', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-img__card eo-img__tools"
			actions={
				<Button
					variant="secondary"
					size="sm"
					onClick={ onCheck }
					loading={ checking }
				>
					{ __( 'Check again', 'editorialorbit' ) }
				</Button>
			}
		>
			{ checking || ! caps ? (
				<p className="eo-img__muted" role="status">
					{ __( 'Checking this server…', 'editorialorbit' ) }
				</p>
			) : (
				<>
					{ caps.error ? (
						<Banner kind="warning">
							{ __(
								'Couldn’t check this server’s image tools. Check again.',
								'editorialorbit'
							) }
						</Banner>
					) : (
						<p className="eo-img__muted">
							{ editorLine( caps ) }
							{ checkedAt &&
								` · ${ sprintf(
									/* translators: %s: time, e.g. "08:12". */
									__( 'checked at %s', 'editorialorbit' ),
									checkedAt.toLocaleTimeString( [], {
										hour: '2-digit',
										minute: '2-digit',
									} )
								) }` }
						</p>
					) }
					<ul className="eo-img__pills">
						{ SHOWN.map( ( key ) => {
							const state = pillState( caps.formats?.[ key ] );
							const label = `${ LABELS[ key ] }: ${ state.word }`;
							return (
								<li key={ key } data-tone={ state.tone }>
									<Tooltip
										content={ sprintf(
											/* translators: 1: format, 2: Imagick or GD. */
											__(
												'%1$s via %2$s',
												'editorialorbit'
											),
											LABELS[ key ],
											via
										) }
									>
										<span>
											<StatusPill
												variant="custom"
												label={ label }
												color={ TONES[ state.tone ] }
												size="sm"
											/>
										</span>
									</Tooltip>
								</li>
							);
						} ) }
					</ul>
				</>
			) }
		</Card>
	);
}
