/**
 * Statuses and roles (the `statuses_roles` step): the six statuses every task moves
 * through and who does what by default. Nothing to fill in: Continue accepts them, and
 * Settings › General and Settings › Users change them later.
 */
import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Banner, IconLabels, SkeletonRows } from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { StepHeading } from './StepHeading';

/**
 * Who does what by default (capabilities.md role grants), in plain words.
 *
 * @return {Array<{role: string, does: string}>} Rows.
 */
function roleRows() {
	return [
		{
			role: __( 'Administrators', 'editorialorbit' ),
			does: __(
				'Set up EditorialOrbit and can do everything.',
				'editorialorbit'
			),
		},
		{
			role: __( 'Editors', 'editorialorbit' ),
			does: __( 'Plan, edit and publish every task.', 'editorialorbit' ),
		},
		{
			role: __( 'Approvers', 'editorialorbit' ),
			does: __(
				'Review and approve before anything is published.',
				'editorialorbit'
			),
		},
		{
			role: __( 'Authors and contributors', 'editorialorbit' ),
			does: __( 'Write the tasks they are given.', 'editorialorbit' ),
		},
	];
}

/**
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.headingRef Heading ref.
 * @param {Object}   props.boot       Boot data.
 */
export function StatusesStep( { api, headingRef, boot } ) {
	const [ statuses, setStatuses ] = useState( null );
	const [ error, setError ] = useState( '' );
	const base = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );

	useEffect( () => {
		let live = true;
		api( '/statuses' ).then(
			( list ) =>
				live && setStatuses( Array.isArray( list ) ? list : [] ),
			( failure ) => live && setError( errorMessage( failure ) )
		);
		return () => {
			live = false;
		};
	}, [ api ] );

	let list;
	if ( error ) {
		list = <Banner kind="error">{ error }</Banner>;
	} else if ( ! statuses ) {
		list = (
			<SkeletonRows
				rows={ 6 }
				rowHeight={ 36 }
				label={ __( 'Loading statuses', 'editorialorbit' ) }
			/>
		);
	} else {
		list = (
			<ol className="eo-welcome__statuses">
				{ statuses.map( ( status ) => (
					<li key={ status.slug } className="eo-welcome__status">
						<span
							className="eo-welcome__dot"
							style={ { background: status.color } }
							aria-hidden="true"
						/>
						{ status.label }
					</li>
				) ) }
			</ol>
		);
	}

	return (
		<div>
			<StepHeading
				icon={ IconLabels }
				tint="pink"
				headingRef={ headingRef }
				title={ __(
					'How tasks move and who does what',
					'editorialorbit'
				) }
				lead={ __(
					'Every task moves through these statuses. They work for most teams as they are.',
					'editorialorbit'
				) }
			/>
			{ list }
			<h2 className="eo-welcome__subheading">
				{ __( 'Who does what', 'editorialorbit' ) }
			</h2>
			<dl className="eo-welcome__roles">
				{ roleRows().map( ( row ) => (
					<div key={ row.role } className="eo-welcome__role">
						<dt>{ row.role }</dt>
						<dd>{ row.does }</dd>
					</div>
				) ) }
			</dl>
			<p className="eo-welcome__note">
				{ createInterpolateElement(
					__(
						'Change these later in <general>Settings › General</general> and <users>Settings › Users</users>.',
						'editorialorbit'
					),
					{
						general: (
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text comes from the translation.
							<a
								href={ `${ base }admin.php?page=eorb-settings&tab=general` }
							/>
						),
						users: (
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text comes from the translation.
							<a
								href={ `${ base }admin.php?page=eorb-settings&tab=users` }
							/>
						),
					}
				) }
			</p>
		</div>
	);
}
