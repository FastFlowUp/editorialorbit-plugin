/**
 * Set up EditorialOrbit (SCR-CORE-05 admin block, EO-CORE-012): shown to people who can
 * open Settings until every item is done or they dismiss it. Each item is one sentence and
 * one secondary button that opens the right page.
 *
 * Everything comes from the server: `GET /home` sends `setup_checklist` (the setup wizard's
 * steps that are available here; "Invite your team" is always listed and done once someone
 * is invited, R258) to people with
 * `eorb_manage_settings` only, and Dismiss is stored with `POST /onboarding/complete`
 * `{dismiss_checklist: true}`, so it holds in every browser (M1-T55).
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Checklist,
	IconModules,
	IconPlus,
	IconSignIn,
	IconSteps,
	IconTile,
	IconUsers,
	IconLabels,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from './api';

/**
 * Words and links for each item key.
 *
 * @param {string} base wp-admin URL with a trailing slash.
 * @return {Object<string, Object>} Key => `{label, open, done, actionLabel, actionHref}`.
 */
function itemCopy( base ) {
	const settings = ( tab ) =>
		`${ base }admin.php?page=eorb-settings&tab=${ tab }`;

	return {
		modules: {
			label: __( 'Choose your features', 'editorialorbit' ),
			open: __(
				'Turn on what your team uses and leave the rest off.',
				'editorialorbit'
			),
			done: __( 'Your features are chosen.', 'editorialorbit' ),
			actionLabel: __( 'Choose features', 'editorialorbit' ),
			actionHref: settings( 'modules' ),
		},
		statuses_roles: {
			label: __( 'Check statuses and roles', 'editorialorbit' ),
			open: __(
				'See how tasks move and who does what.',
				'editorialorbit'
			),
			done: __( 'Statuses and roles are checked.', 'editorialorbit' ),
			actionLabel: __( 'Check statuses', 'editorialorbit' ),
			actionHref: settings( 'general' ),
		},
		workflow: {
			label: __( 'Choose your review steps', 'editorialorbit' ),
			open: __(
				'Decide who reviews and approves each task.',
				'editorialorbit'
			),
			done: __( 'Your tasks follow your own steps.', 'editorialorbit' ),
			actionLabel: __( 'Choose steps', 'editorialorbit' ),
			actionHref: settings( 'steps' ),
		},
		service_keys: {
			label: __( 'Connect your own services', 'editorialorbit' ),
			open: __(
				'Optional: add your own accounts for media storage, AI and Google Analytics. Everything else works without them.',
				'editorialorbit'
			),
			done: __( 'Your services are connected.', 'editorialorbit' ),
			actionLabel: __( 'Choose services', 'editorialorbit' ),
			// The wizard's step lists the Settings tabs that take keys.
			actionHref: `${ base }admin.php?page=eorb-welcome&step=service_keys`,
		},
		first_task: {
			label: __( 'Plan your first task', 'editorialorbit' ),
			open: __(
				'Add one piece of content, from idea to published post.',
				'editorialorbit'
			),
			done: __( 'Your first task is planned.', 'editorialorbit' ),
			actionLabel: __( 'Open Plan', 'editorialorbit' ),
			actionHref: `${ base }admin.php?page=eorb-plan`,
		},
		team: {
			label: __( 'Invite your team', 'editorialorbit' ),
			open: __(
				'Add the people who write, review and approve.',
				'editorialorbit'
			),
			done: __( 'You invited your team.', 'editorialorbit' ),
			actionLabel: __( 'Invite people', 'editorialorbit' ),
			// The wizard's step takes several people at once (R258).
			actionHref: `${ base }admin.php?page=eorb-welcome&step=team`,
		},
	};
}

/** A pastel tile per setup step (R869), the same pairs as the setup wizard's steps. */
const STEP_TILES = {
	modules: [ IconModules, 'sky' ],
	statuses_roles: [ IconLabels, 'pink' ],
	workflow: [ IconSteps, 'lilac' ],
	service_keys: [ IconSignIn, 'yellow' ],
	first_task: [ IconPlus, 'mint' ],
	team: [ IconUsers, 'peach' ],
};

/**
 * The checklist items from `setup_checklist`, in the server's order. Unknown keys are
 * left out.
 *
 * @param {Object} setup    `setup_checklist` from `GET /home`.
 * @param {string} adminUrl wp-admin URL.
 * @return {Object[]} Items with `id`, `label`, `description`, `status`, `actionLabel`, `actionHref`.
 */
export function setupItems( setup, adminUrl ) {
	const base = String( adminUrl || '' ).replace( /\/?$/, '/' );
	const copy = itemCopy( base );

	return ( setup?.items || [] )
		.filter( ( item ) => copy[ item.key ] )
		.map( ( item ) => {
			const words = copy[ item.key ];
			let description = item.done ? words.done : words.open;
			if ( ! item.done && item.skipped ) {
				description = `${ __(
					'Skipped during setup.',
					'editorialorbit'
				) } ${ words.open }`;
			}
			return {
				id: item.key,
				label: words.label,
				status: item.done ? 'done' : 'open',
				description,
				actionLabel: words.actionLabel,
				actionHref: words.actionHref,
			};
		} );
}

/**
 * Whether the card shows: sent, not dismissed and something left to do.
 *
 * @param {Object|null|undefined} setup `setup_checklist`.
 * @return {boolean} Shows.
 */
export function setupOpen( setup ) {
	return Boolean(
		setup &&
			! setup.dismissed &&
			( setup.items || [] ).some( ( item ) => ! item.done )
	);
}

/**
 * @param {Object}                props
 * @param {Object}                props.boot   Boot data.
 * @param {Object}                props.calls  homeCalls().
 * @param {Object|null|undefined} props.setup  `setup_checklist` from `GET /home`; undefined while Home loads, null when not sent.
 * @param {Function}              props.onOpen `( open: boolean ) => void`.
 */
export function SetupCard( { boot, calls, setup, onOpen } ) {
	const toast = useToast();
	const [ dismissed, setDismissed ] = useState( false );
	const loading = setup === undefined;
	const open = ! dismissed && ( loading || setupOpen( setup ) );

	useEffect( () => {
		onOpen( open && ! loading );
	}, [ open, loading, onOpen ] );

	if ( ! open ) {
		return null;
	}

	const items = loading ? [] : setupItems( setup, boot.adminUrl );
	// The next step to do gets the one outlined button; the rest stay quiet (R277).
	const next = items.find( ( item ) => item.status !== 'done' )?.id;

	return (
		<section className="eo-home__block eo-home__setup">
			<Checklist
				variant="setup"
				title={ __( 'Set up EditorialOrbit', 'editorialorbit' ) }
				busy={ loading }
				items={ items.map( ( item ) => ( {
					id: item.id,
					label: STEP_TILES[ item.id ] ? (
						<span className="eo-home__setup-label">
							<IconTile
								icon={ STEP_TILES[ item.id ][ 0 ] }
								tint={ STEP_TILES[ item.id ][ 1 ] }
								size="sm"
							/>
							{ item.label }
						</span>
					) : (
						item.label
					),
					description: item.description,
					status: item.status,
					action: (
						<Button
							variant={
								item.id === next ? 'secondary' : 'tertiary'
							}
							size="sm"
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
							render={ <a href={ item.actionHref } /> }
						>
							{ item.actionLabel }
						</Button>
					),
				} ) ) }
				onDismiss={ () => {
					setDismissed( true );
					calls.dismissSetup().catch( ( error ) => {
						setDismissed( false );
						toast.show( {
							variant: 'error',
							message: errorMessage( error ),
						} );
					} );
				} }
			/>
		</section>
	);
}
