/**
 * Review steps (the `workflow` step): who approves before publishing, and which content
 * needs that approval. Saves with the routes of Settings › Steps (EO-SET-005, EO-WF-001):
 * `PUT /workflows/{id}` for the default set's approvers (a new version, so tasks in
 * progress keep theirs) and `PUT /settings/workflows` for `gated_post_types`. On a new site
 * Posts is ticked as an offer; no type has review steps until this step is saved (R1002).
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Checkbox,
	FormField,
	IconSteps,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { ApproverField } from '../../settings/sections/StepsEditDialog';
import {
	asObject,
	assigneeKey,
	eligibleTypes,
	stepsForSave,
} from '../../settings/sections/steps-utils';
import { offeredTypes, sameSet, toggleGated } from '../flow';
import { StepHeading } from './StepHeading';

const APPROVER_ROLE = 'eorb_approver';

/**
 * A Combobox loader for approvers: the Approver role, then people who can approve.
 *
 * @param {Function} api REST fetcher.
 * @return {Function} Loader with a `known` map.
 */
function approverLoader( api ) {
	const known = new Map();
	const loader = async ( query ) => {
		const typed = query.trim();
		const roleName = __( 'Approver', 'editorialorbit' );
		const options = [];
		if (
			! typed ||
			roleName.toLowerCase().includes( typed.toLowerCase() )
		) {
			options.push( {
				value: `role:${ APPROVER_ROLE }`,
				label: roleName,
				hint: __( 'Everyone with this role', 'editorialorbit' ),
				group: __( 'Roles', 'editorialorbit' ),
				kind: 'team',
			} );
		}
		if ( typed.length >= 2 ) {
			const people = await api( '/users', {
				query: { search: typed, can: 'approve', per_page: 20 },
			} );
			( Array.isArray( people ) ? people : [] ).forEach( ( person ) =>
				options.push( {
					value: `user:${ person.id }`,
					label: person.name,
					group: __( 'People', 'editorialorbit' ),
					kind: 'person',
					avatarId: person.id,
				} )
			);
		}
		options.forEach( ( option ) => known.set( option.value, option ) );
		return options;
	};
	loader.known = known;
	return loader;
}

/**
 * Approval step assignees by step key.
 *
 * @param {Object} workflow `GET /workflows/{id}`.
 * @return {Object<string, Array>} Step key => assignees.
 */
function approversOf( workflow ) {
	const map = {};
	( workflow?.steps || [] ).forEach( ( step ) => {
		if ( step.is_approval ) {
			map[ step.step_key ] = step.assignees || [];
		}
	} );
	return map;
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot       Boot data.
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.headingRef Heading ref.
 * @param {Object}   props.saveRef    Gets this step's save.
 * @param {boolean}  props.done       Whether the step was saved before.
 */
export function WorkflowStep( { boot, api, headingRef, saveRef, done } ) {
	const savedBefore = useRef( done );
	const toast = useToast();
	const [ workflow, setWorkflow ] = useState( null );
	const [ approvers, setApprovers ] = useState( {} );
	const [ savedGated, setSavedGated ] = useState( [] );
	const [ gated, setGated ] = useState( [] );
	const [ types, setTypes ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = useMemo( () => approverLoader( api ), [ api ] );

	useEffect( () => {
		let live = true;
		const typesUrl =
			String( boot.restRoot || '' )
				.replace( /\/+$/, '' )
				.replace( /editorialorbit\/v1$/, 'wp/v2' ) +
			'/types?context=edit';

		Promise.all( [
			api( '/workflows' ).then( ( list ) => {
				const chosen =
					( list || [] ).find( ( item ) => item.is_default ) ||
					( list || [] )[ 0 ];
				return chosen ? api( `/workflows/${ chosen.id }` ) : null;
			} ),
			api( '/settings/workflows' ),
			apiFetch( {
				url: typesUrl,
				headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
			} ).catch( () => ( {} ) ),
		] ).then(
			( [ body, settings, postTypes ] ) => {
				if ( ! live ) {
					return;
				}
				const current = settings?.values?.gated_post_types || [];
				setWorkflow( body );
				setApprovers( approversOf( body ) );
				setSavedGated( current );
				setGated( offeredTypes( current, savedBefore.current ) );
				setTypes( asObject( postTypes ) );
			},
			( failure ) => live && setError( errorMessage( failure ) )
		);
		return () => {
			live = false;
		};
	}, [ api, boot ] );

	saveRef.current = async () => {
		let saved = false;
		const before = approversOf( workflow );
		const changed = Object.keys( approvers ).some(
			( key ) =>
				! sameSet(
					( before[ key ] || [] ).map( assigneeKey ),
					approvers[ key ].map( assigneeKey )
				)
		);
		if ( workflow && changed ) {
			const body = await api( `/workflows/${ workflow.id }`, {
				method: 'PUT',
				data: {
					name: workflow.name,
					steps: stepsForSave( workflow.steps, approvers ),
				},
			} );
			setWorkflow( body );
			saved = true;
		}
		if ( ! sameSet( gated, savedGated ) ) {
			await api( '/settings/workflows', {
				method: 'PUT',
				data: { values: { gated_post_types: gated } },
			} );
			setSavedGated( gated );
			saved = true;
		}
		if ( saved ) {
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
		}
	};

	const rows = eligibleTypes( types || {}, gated );
	const approvalSteps = ( workflow?.steps || [] ).filter(
		( step ) => step.is_approval
	);

	let body;
	if ( error ) {
		body = <Banner kind="error">{ error }</Banner>;
	} else if ( ! types ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading review steps', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<div className="eo-welcome__workflow">
				{ workflow && (
					<ol className="eo-welcome__chain">
						{ workflow.steps.map( ( step, index ) => (
							<li
								key={ step.step_key }
								className="eo-welcome__link"
							>
								<span
									className="eo-welcome__number"
									aria-hidden="true"
								>
									{ index + 1 }
								</span>
								<div className="eo-welcome__link-body">
									<p className="eo-welcome__link-name">
										{ step.name }
									</p>
									{ ! step.is_approval && (
										<p className="eo-welcome__link-who">
											{ ( step.assignees || [] )
												.map( ( item ) => item.name )
												.join( ', ' ) ||
												__(
													'The task’s owner',
													'editorialorbit'
												) }
										</p>
									) }
								</div>
							</li>
						) ) }
					</ol>
				) }

				{ approvalSteps.map( ( step ) => (
					<FormField
						key={ step.step_key }
						label={ __( 'Who approves', 'editorialorbit' ) }
						help={ __(
							'A person or everyone with the Approver role. Admins can always approve.',
							'editorialorbit'
						) }
					>
						<ApproverField
							value={ approvers[ step.step_key ] || [] }
							onChange={ ( list ) =>
								setApprovers( ( current ) => ( {
									...current,
									[ step.step_key ]: list,
								} ) )
							}
							load={ load }
							stepName={ step.name }
						/>
					</FormField>
				) ) }

				<fieldset className="eo-welcome__types">
					<legend className="eo-welcome__subheading">
						{ __( 'What needs approval', 'editorialorbit' ) }
					</legend>
					{ rows.map( ( row ) => (
						<Checkbox
							key={ row.slug }
							label={ row.label }
							checked={ gated.includes( row.slug ) }
							onChange={ ( on ) =>
								setGated( ( current ) =>
									toggleGated( current, row.slug, on )
								)
							}
						/>
					) ) }
					<p className="eo-welcome__types-help">
						{ __(
							'For the content you choose, Add New in WordPress opens the EditorialOrbit editor and publishing waits for approval. Everything else in WordPress stays as it is.',
							'editorialorbit'
						) }
					</p>
				</fieldset>
			</div>
		);
	}

	return (
		<div>
			<StepHeading
				icon={ IconSteps }
				tint="lilac"
				headingRef={ headingRef }
				title={ __(
					'Who approves before publishing?',
					'editorialorbit'
				) }
				lead={ __(
					'Content you choose here is published only after the last step is approved. You can add steps later in Settings › Steps.',
					'editorialorbit'
				) }
			/>
			{ body }
		</div>
	);
}
