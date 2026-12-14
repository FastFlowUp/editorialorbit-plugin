/**
 * Test sign-in (EO-SSO-015): a pop-up runs the provider's sign-in, the page polls the result
 * every 2 seconds (and listens for the pop-up's "done" message), then shows the checklist and
 * "What would happen". The admin's own session never changes.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Checklist,
	Fold,
	useAnnounce,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';
import {
	attributeRows,
	testChecklist,
	testReport,
	wouldSentence,
} from './sso-utils';

const POLL_MS = 2000;
const GIVE_UP_MS = 15 * 60 * 1000;

/**
 * Run test sign-ins for a connection.
 *
 * @param {Function} api          REST fetcher.
 * @param {number}   connectionId Connection.
 * @param {Function} [onDone]     Called with the finished result.
 * @return {{start: Function, state: string, result: Object|null, error: string}} State.
 */
export function useTestSignIn( api, connectionId, onDone ) {
	const [ state, setState ] = useState( 'idle' );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );
	const timer = useRef( null );
	const started = useRef( 0 );
	const testId = useRef( '' );
	const doneRef = useRef( onDone );
	doneRef.current = onDone;
	const announce = useAnnounce();

	const stop = () => {
		if ( timer.current ) {
			window.clearTimeout( timer.current );
			timer.current = null;
		}
	};

	const poll = useCallback( async () => {
		stop();
		if ( ! testId.current ) {
			return;
		}
		try {
			const next = await api(
				`/sso/tests/${ encodeURIComponent( testId.current ) }`
			);
			if ( next && next.status === 'done' ) {
				setResult( next );
				setState( 'done' );
				testId.current = '';
				announce?.(
					next.passed
						? __(
								'Test passed. You can turn it on.',
								'editorialorbit'
						  )
						: __(
								'Test didn’t pass. See what to fix below.',
								'editorialorbit'
						  ),
					'polite'
				);
				doneRef.current?.( next );
				return;
			}
			if ( next && next.status === 'expired' ) {
				setState( 'expired' );
				testId.current = '';
				return;
			}
		} catch ( failure ) {
			if ( failure?.data?.status === 404 ) {
				setState( 'expired' );
				testId.current = '';
				return;
			}
		}
		if ( Date.now() - started.current > GIVE_UP_MS ) {
			setState( 'expired' );
			return;
		}
		timer.current = window.setTimeout( poll, POLL_MS );
	}, [ api, announce ] );

	useEffect( () => {
		const onMessage = ( event ) => {
			if (
				event.origin === window.location.origin &&
				event.data &&
				event.data.eorbSsoTest === 'done' &&
				testId.current
			) {
				poll();
			}
		};
		window.addEventListener( 'message', onMessage );
		return () => {
			window.removeEventListener( 'message', onMessage );
			stop();
		};
	}, [ poll ] );

	const start = useCallback( async () => {
		// Open the window inside the click so pop-up blockers allow it, then point it at the provider.
		const popup = window.open(
			'about:blank',
			'eorb-sso-test',
			'popup,width=560,height=720'
		);
		setError( '' );
		setResult( null );
		setState( 'starting' );
		try {
			const response = await api(
				`/sso/connections/${ connectionId }/test`,
				{
					method: 'POST',
				}
			);
			testId.current = response.test_id;
			started.current = Date.now();
			if ( popup && ! popup.closed ) {
				popup.location.href = response.start_url;
			} else {
				window.open( response.start_url, 'eorb-sso-test' );
			}
			setState( 'waiting' );
			announce?.(
				__( 'Test sign-in opened in a new window.', 'editorialorbit' ),
				'polite'
			);
			timer.current = window.setTimeout( poll, POLL_MS );
		} catch ( failure ) {
			popup?.close();
			setState( 'idle' );
			setError( errorMessage( failure ) );
		}
	}, [ api, connectionId, poll, announce ] );

	return { start, state, result, error };
}

/**
 * The checklist, "What would happen", Copy report and what the provider sent.
 *
 * @param {Object} props
 * @param {Object} props.result     Finished test result.
 * @param {Object} props.connection Connection.
 */
export function TestResult( { result, connection } ) {
	const toast = useToast();
	const items = testChecklist( result );
	const would = wouldSentence( result.would, ( reason ) => reason );
	const attributes = attributeRows( result.attributes );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText(
				testReport( result, connection )
			);
			toast.show( {
				variant: 'success',
				message: __( 'Report copied.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: __(
					'Couldn’t copy. Select the text instead.',
					'editorialorbit'
				),
			} );
		}
	};

	return (
		<div className="eo-sso-test" aria-live="polite">
			<Banner
				kind={ result.passed ? 'success' : 'error' }
				title={
					result.passed
						? __(
								'Test passed. You can turn it on.',
								'editorialorbit'
						  )
						: __(
								'Test didn’t pass. See what to fix below.',
								'editorialorbit'
						  )
				}
				actions={
					<Button variant="secondary" size="sm" onClick={ copy }>
						{ __( 'Copy report', 'editorialorbit' ) }
					</Button>
				}
			/>
			{ items.length > 0 && (
				<Checklist
					variant="check"
					items={ items }
					title={ __( 'What we checked', 'editorialorbit' ) }
				/>
			) }
			{ would && (
				<div className="eo-sso-test__would">
					<span className="eo-sso-test__would-label">
						{ __( 'What would happen', 'editorialorbit' ) }
					</span>
					<p className="eo-sso-test__would-text">{ would }</p>
				</div>
			) }
			{ attributes.length > 0 && (
				<Fold
					title={ __(
						'Show what the provider sent',
						'editorialorbit'
					) }
					summary={ __(
						'Attribute names and values, no signatures or tokens',
						'editorialorbit'
					) }
					variant="plain"
				>
					<dl className="eo-sso-test__attributes">
						{ attributes.map( ( row ) => (
							<div key={ row.name } className="eo-sso__fact">
								<dt>{ row.name }</dt>
								<dd>{ row.values.join( ', ' ) }</dd>
							</div>
						) ) }
					</dl>
				</Fold>
			) }
		</div>
	);
}

/**
 * Button, waiting line and result for one connection.
 *
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 * @param {Function} [props.onDone]   Called with a finished result.
 * @param {boolean}  [props.readOnly] Read-only.
 * @param {string}   [props.variant]  Button variant.
 */
export function TestSignIn( {
	api,
	connection,
	onDone,
	readOnly = false,
	variant = 'secondary',
} ) {
	const test = useTestSignIn( api, connection.id, onDone );
	const busy = test.state === 'starting' || test.state === 'waiting';

	return (
		<div className="eo-sso-test-run">
			<div className="eo-sso-test-run__bar">
				<Button
					variant={ variant }
					onClick={ test.start }
					loading={ test.state === 'starting' }
					disabled={ readOnly }
				>
					{ test.result
						? __( 'Test again', 'editorialorbit' )
						: __( 'Test sign-in', 'editorialorbit' ) }
				</Button>
				{ busy && (
					<span className="eo-sso-test-run__waiting">
						{ __(
							'Waiting for the sign-in in the other window…',
							'editorialorbit'
						) }
					</span>
				) }
				{ test.state === 'expired' && (
					<span className="eo-sso-test-run__waiting">
						{ __(
							'The test expired. Start it again.',
							'editorialorbit'
						) }
					</span>
				) }
			</div>
			{ test.error && <Banner kind="error">{ test.error }</Banner> }
			{ test.result && (
				<TestResult result={ test.result } connection={ connection } />
			) }
		</div>
	);
}
