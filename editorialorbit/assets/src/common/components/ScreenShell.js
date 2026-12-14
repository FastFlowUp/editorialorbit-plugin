/**
 * The page for a screen that ships in a later version (Library, Reports).
 *
 * A page header and a whole-page empty state with one way forward (R277): no milestone
 * IDs, version numbers or second navigation, which the admin menu already gives.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	EmptyState,
	IconChartBar,
	IconLibrary,
	PageHeader,
} from '@editorialorbit/ui';
import './screen-shell.scss';

/**
 * Screen title, its sentence and its drawing.
 */
const SCREENS = {
	library: {
		title: __( 'Library', 'editorialorbit' ),
		illustration: 'empty-library',
		icon: IconLibrary,
	},
	reports: {
		title: __( 'Reports', 'editorialorbit' ),
		illustration: 'reports-not-connected',
		icon: IconChartBar,
	},
};

/**
 * @param {Object} props
 * @param {string} props.screen Screen key (the entry name).
 * @param {Object} props.boot   Boot data from the mount node.
 */
export function ScreenShell( { screen, boot } ) {
	const info = SCREENS[ screen ] || {
		title: screen,
		illustration: 'welcome',
	};
	const plan = ( boot.menu || [] ).find(
		( item ) => item.slug === 'eorb-plan'
	);

	return (
		<div className="eo-screen-shell">
			<PageHeader title={ info.title } icon={ info.icon } />
			<EmptyState
				size="page"
				illustration={ info.illustration }
				title={ sprintf(
					/* translators: %s: screen name, e.g. "Library". */
					__( '%s is on its way.', 'editorialorbit' ),
					info.title
				) }
				message={ __(
					'Until then, your tasks and their files live in Plan.',
					'editorialorbit'
				) }
				action={
					plan ? (
						<Button
							variant="primary"
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
							render={ <a href={ plan.url } /> }
						>
							{ __( 'Open Plan', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
		</div>
	);
}
