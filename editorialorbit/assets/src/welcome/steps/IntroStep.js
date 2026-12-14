/**
 * Step 1, Welcome: what EditorialOrbit is and the ready checks in plain words.
 */
import { __ } from '@wordpress/i18n';
import { IconCheck, iconDefaults, IconRocket } from '@editorialorbit/ui';
import { StepHeading } from './StepHeading';

/**
 * @param {Object} props
 * @param {Object} props.headingRef Heading ref.
 */
export function IntroStep( { headingRef } ) {
	const checks = [
		__( 'Your WordPress is ready.', 'editorialorbit' ),
		__(
			'Editors and writers get the clean, light EditorialOrbit look.',
			'editorialorbit'
		),
	].filter( Boolean );

	return (
		<div className="eo-welcome__intro">
			<StepHeading
				icon={ IconRocket }
				tint="lilac"
				headingRef={ headingRef }
				title={ __( 'Welcome to EditorialOrbit', 'editorialorbit' ) }
				lead={ __(
					'Plan, write, review and publish your content in WordPress. Setup takes about three minutes, and you can change everything later.',
					'editorialorbit'
				) }
			/>
			<ul className="eo-welcome__checks">
				{ checks.map( ( text ) => (
					<li key={ text } className="eo-welcome__check">
						<span className="eo-welcome__tick" aria-hidden="true">
							<IconCheck { ...iconDefaults } size={ 14 } />
						</span>
						{ text }
					</li>
				) ) }
			</ul>
		</div>
	);
}
