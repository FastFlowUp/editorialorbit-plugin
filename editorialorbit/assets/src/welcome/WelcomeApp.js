/**
 * Set up EditorialOrbit (SCR-CORE-01, EO-CORE-012, M1-T55): a full-width wizard with
 * Welcome, This site (main or connected, EO-HUB-007), Features, Statuses and roles, Review steps, Your team (R258), Your keys
 * and First task.
 *
 * Each step saves through the same routes as its Settings tab (`PUT /modules`,
 * `PUT /workflows/{id}`, `PUT /settings/workflows`, `POST /onboarding/invites`,
 * `POST /tasks`), then records progress with `POST /onboarding/steps/{key}`. Every step can be skipped. "Finish later" and the
 * last step call `POST /onboarding/complete`, so the wizard doesn't open again; Home then
 * lists the steps not done.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	SkeletonText,
	Stepper,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import {
	DONE,
	WELCOME,
	nextKey,
	openKeys,
	previousKey,
	screenSteps,
	startKey,
	stepLabels,
	stepperSteps,
	urlForStep,
} from './flow';
import { IntroStep } from './steps/IntroStep';
import { SiteModeStep } from './steps/SiteModeStep';
import { FeaturesStep } from './steps/FeaturesStep';
import { StatusesStep } from './steps/StatusesStep';
import { WorkflowStep } from './steps/WorkflowStep';
import { TeamStep } from './steps/TeamStep';
import { ServiceKeysStep } from './steps/ServiceKeysStep';
import { FirstTaskStep } from './steps/FirstTaskStep';
import { DoneStep } from './steps/DoneStep';

const PANELS = {
	[ WELCOME ]: IntroStep,
	site_mode: SiteModeStep,
	modules: FeaturesStep,
	statuses_roles: StatusesStep,
	workflow: WorkflowStep,
	team: TeamStep,
	service_keys: ServiceKeysStep,
	first_task: FirstTaskStep,
	[ DONE ]: DoneStep,
};

/**
 * The primary button's words for a step.
 *
 * @param {string} key Step key.
 * @return {string} Label.
 */
function primaryLabel( key ) {
	switch ( key ) {
		case WELCOME:
			return __( 'Get started', 'editorialorbit' );
		case 'modules':
		case 'workflow':
			return __( 'Save and continue', 'editorialorbit' );
		case 'team':
			return __( 'Send invites', 'editorialorbit' );
		case 'first_task':
			return __( 'Create task', 'editorialorbit' );
		default:
			return __( 'Continue', 'editorialorbit' );
	}
}

/**
 * The `step` query argument.
 *
 * @return {string} Step key or ''.
 */
function stepFromUrl() {
	return new URL( window.location.href ).searchParams.get( 'step' ) || '';
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot Boot data.
 * @param {Function} props.api  REST fetcher (common/api.js).
 */
export function WelcomeApp( { boot, api } ) {
	const toast = useToast();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ current, setCurrent ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ stepError, setStepError ] = useState( '' );
	const headingRef = useRef( null );
	const saveRef = useRef( null );
	const firstRender = useRef( true );

	const base = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );
	const homeUrl = `${ base }admin.php?page=eorb-home`;

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			const data = await api( '/onboarding' );
			setState( data );
			setCurrent( startKey( screenSteps( data ), data, stepFromUrl() ) );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const steps = useMemo( () => screenSteps( state ), [ state ] );

	// Focus moves to the step heading on each step (SCR-CORE-01 accessibility notes).
	useEffect( () => {
		if ( ! current ) {
			return;
		}
		if ( firstRender.current ) {
			firstRender.current = false;
			return;
		}
		headingRef.current?.focus();
	}, [ current ] );

	const go = ( key ) => {
		saveRef.current = null;
		setStepError( '' );
		setCurrent( key );
		window.history.replaceState(
			{},
			'',
			urlForStep( window.location.href, key )
		);
	};

	const complete = ( skipped ) =>
		api( '/onboarding/complete', {
			method: 'POST',
			data: { skipped_steps: skipped },
		} );

	/**
	 * Save (or skip) the current step, record it and open the next one. After the last
	 * step setup is complete and the done screen shows.
	 *
	 * @param {'done'|'skipped'} status What happened to the step.
	 */
	const advance = async ( status ) => {
		setBusy( true );
		setStepError( '' );
		try {
			let next = state;
			if ( current !== WELCOME ) {
				if ( status === 'done' && saveRef.current ) {
					await saveRef.current();
				}
				next = await api( `/onboarding/steps/${ current }`, {
					method: 'POST',
					data: { status },
				} );
				setState( next );
			}
			const following = nextKey( screenSteps( next ), current );
			if ( following === DONE ) {
				setState( await complete( [] ) );
			}
			go( following );
		} catch ( error ) {
			setStepError( errorMessage( error ) );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Close setup: "Finish later" keeps open steps on Home's checklist; "Skip setup" marks
	 * them skipped. Either way the wizard doesn't open again.
	 *
	 * @param {boolean} skipAll Mark every open step skipped.
	 */
	const close = async ( skipAll ) => {
		setBusy( true );
		try {
			await complete( skipAll ? openKeys( steps ) : [] );
			window.location.assign( homeUrl );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
			setBusy( false );
		}
	};

	const labels = stepLabels();
	const total = steps.length;
	const index = steps.findIndex( ( step ) => step.key === current );
	const Panel = PANELS[ current ] || null;
	const back =
		current && current !== DONE ? previousKey( steps, current ) : null;

	let body;
	if ( loadError ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ loadError }
			</Banner>
		);
	} else if ( ! state || ! Panel ) {
		body = (
			<SkeletonText
				lines={ 5 }
				label={ __( 'Loading setup', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<Panel
				boot={ boot }
				api={ api }
				headingRef={ headingRef }
				saveRef={ saveRef }
				homeUrl={ homeUrl }
				done={ Boolean( steps[ index ]?.done ) }
			/>
		);
	}

	const showNav = state && current && current !== DONE && ! loadError;

	return (
		<div className="eo-welcome">
			<header className="eo-welcome__bar">
				<span className="eo-welcome__mark" aria-hidden="true" />
				<p className="eo-welcome__title">
					{ __( 'Set up EditorialOrbit', 'editorialorbit' ) }
				</p>
				<span className="eo-welcome__spacer" />
				{ index >= 0 && current !== DONE && (
					<span className="eo-welcome__count">
						{ sprintf(
							/* translators: 1: step number, 2: number of steps. */
							__( 'Step %1$d of %2$d', 'editorialorbit' ),
							index + 1,
							total
						) }
					</span>
				) }
				{ current !== DONE && (
					<Button
						variant="tertiary"
						size="sm"
						disabled={ busy || ! state }
						onClick={ () => close( false ) }
					>
						{ __( 'Finish later', 'editorialorbit' ) }
					</Button>
				) }
			</header>

			<main className="eo-welcome__main">
				{ state && current && (
					<Stepper
						className="eo-welcome__stepper"
						steps={ stepperSteps( steps, current ) }
						current={ current }
						busy={ busy }
						label={ __( 'Setup steps', 'editorialorbit' ) }
						onStepSelect={ busy ? undefined : go }
					/>
				) }

				<section
					className="eo-welcome__panel"
					aria-label={ labels[ current ] || undefined }
				>
					{ body }

					{ stepError && (
						<Banner kind="error" className="eo-welcome__error">
							{ stepError }
						</Banner>
					) }

					{ showNav && (
						<div className="eo-welcome__nav">
							{ current === WELCOME ? (
								<Button
									variant="tertiary"
									disabled={ busy }
									onClick={ () => close( true ) }
								>
									{ __( 'Skip setup', 'editorialorbit' ) }
								</Button>
							) : (
								<>
									{ back && (
										<Button
											variant="tertiary"
											disabled={ busy }
											onClick={ () => go( back ) }
										>
											{ __( 'Back', 'editorialorbit' ) }
										</Button>
									) }
									<Button
										variant="tertiary"
										disabled={ busy }
										onClick={ () => advance( 'skipped' ) }
									>
										{ __( 'Skip', 'editorialorbit' ) }
									</Button>
								</>
							) }
							<span className="eo-welcome__spacer" />
							<Button
								variant="primary"
								loading={ busy }
								onClick={ () => advance( 'done' ) }
							>
								{ primaryLabel( current ) }
							</Button>
						</div>
					) }
				</section>
			</main>
		</div>
	);
}
