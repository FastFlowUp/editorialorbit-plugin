/**
 * Your keys (the `service_keys` step): where the keys for Storage, AI, Analytics and Sites
 * go. Each opens its Settings tab, which tests the
 * connection; nothing is sent anywhere from this step (EO-CORE-011).
 */
import { __ } from '@wordpress/i18n';
import { Button, IconSignIn } from '@editorialorbit/ui';
import { StepHeading } from './StepHeading';

/**
 * The settings tabs that take keys, in the order of the journey (journeys.md §3, step 6).
 *
 * @return {Array<{tab: string, label: string, help: string}>} Rows.
 */
function keyRows() {
	return [
		{
			tab: 'storage',
			label: __( 'Storage', 'editorialorbit' ),
			help: __(
				'Keep media in your own storage space and serve it from a CDN.',
				'editorialorbit'
			),
		},
		{
			tab: 'ai',
			label: __( 'AI', 'editorialorbit' ),
			help: __(
				'Use your own AI key for brief drafts, titles and alt text. Only what you send is shared with the provider.',
				'editorialorbit'
			),
		},
		{
			tab: 'analytics',
			label: __( 'Analytics', 'editorialorbit' ),
			help: __(
				'Connect Google to see visits and searches for every post.',
				'editorialorbit'
			),
		},
		{
			tab: 'sites',
			label: __( 'Sites', 'editorialorbit' ),
			help: __(
				'Publish to your other WordPress sites from one place.',
				'editorialorbit'
			),
		},
	];
}

/**
 * A link that opens in a new tab, for Button's `render`.
 *
 * @param {string} href URL.
 * @return {JSX.Element} The anchor.
 */
function newTabLink( href ) {
	// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
	return <a href={ href } target="_blank" rel="noreferrer" />;
}

/**
 * @param {Object} props
 * @param {Object} props.boot       Boot data.
 * @param {Object} props.headingRef Heading ref.
 */
export function ServiceKeysStep( { boot, headingRef } ) {
	const base = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );

	return (
		<div>
			<StepHeading
				icon={ IconSignIn }
				tint="yellow"
				headingRef={ headingRef }
				title={ __( 'Connect your own services', 'editorialorbit' ) }
				lead={ __(
					'All optional: EditorialOrbit works without them. Each one opens in a new tab, where you can test the connection.',
					'editorialorbit'
				) }
			/>
			<ul className="eo-welcome__keys">
				{ keyRows().map( ( row ) => (
					<li key={ row.tab } className="eo-welcome__key">
						<div className="eo-welcome__key-text">
							<p className="eo-welcome__key-name">
								{ row.label }
							</p>
							<p className="eo-welcome__key-help">{ row.help }</p>
						</div>
						<Button
							variant="secondary"
							size="sm"
							render={ newTabLink(
								`${ base }admin.php?page=eorb-settings&tab=${ row.tab }`
							) }
						>
							{ __( 'Open', 'editorialorbit' ) }
						</Button>
					</li>
				) ) }
			</ul>
		</div>
	);
}
