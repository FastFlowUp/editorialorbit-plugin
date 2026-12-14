/**
 * The done screen: one action, "Go to Home" (TC-SET-008j). Home lists anything skipped.
 */
import { __ } from '@wordpress/i18n';
import { Button, IconCheck } from '@editorialorbit/ui';
import { StepHeading } from './StepHeading';

/**
 * @param {Object} props
 * @param {Object} props.headingRef Heading ref.
 * @param {string} props.homeUrl    Home URL.
 */
export function DoneStep( { headingRef, homeUrl } ) {
	return (
		<div className="eo-welcome__done">
			<StepHeading
				icon={ IconCheck }
				tint="mint"
				headingRef={ headingRef }
				title={ __( 'You’re ready to go', 'editorialorbit' ) }
				lead={ __(
					'Home lists anything you skipped, so you can finish it when you like. Run setup again any time from Settings › General.',
					'editorialorbit'
				) }
			/>
			<Button
				variant="primary"
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
				render={ <a href={ homeUrl } /> }
			>
				{ __( 'Go to Home', 'editorialorbit' ) }
			</Button>
		</div>
	);
}
