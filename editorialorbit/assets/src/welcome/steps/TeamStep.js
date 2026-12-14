/**
 * Invite your team (the `team` step, R258): email and role rows, sent together with
 * `POST /onboarding/invites`. Each person gets an account with that role and the invite
 * email (the same flow as Users › Add New, R116). Skip leaves it for Home's checklist.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	FormField,
	IconUsers,
	Input,
	Select,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../../common/api';
import {
	MAX_INVITES,
	filledRows,
	inviteBody,
	newRow,
	roleOptions,
	rowErrors,
} from '../invites';
import { StepHeading } from './StepHeading';

/**
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.headingRef Heading ref.
 * @param {Object}   props.saveRef    Gets this step's save.
 */
export function TeamStep( { api, headingRef, saveRef } ) {
	const toast = useToast();
	const [ roles, setRoles ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ rows, setRows ] = useState( [] );
	const [ errors, setErrors ] = useState( {} );

	useEffect( () => {
		let live = true;
		api( '/roles' ).then(
			( data ) => {
				if ( ! live ) {
					return;
				}
				const found = roleOptions( data );
				setRoles( found );
				setRows( [ newRow( found.initial ) ] );
			},
			( failure ) => live && setLoadError( errorMessage( failure ) )
		);
		return () => {
			live = false;
		};
	}, [ api ] );

	const change = ( id, patch ) => {
		setRows( ( current ) =>
			current.map( ( row ) =>
				row.id === id ? { ...row, ...patch } : row
			)
		);
		setErrors( ( current ) => {
			const next = { ...current };
			delete next[ id ];
			return next;
		} );
	};

	saveRef.current = async () => {
		const filled = filledRows( rows );
		if ( ! filled.length ) {
			throw new Error(
				__(
					'Add an email address, or skip this step.',
					'editorialorbit'
				)
			);
		}
		try {
			const result = await api( '/onboarding/invites', {
				method: 'POST',
				data: inviteBody( filled ),
			} );
			const sent = Number( result?.invited || 0 );
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %d: number of people invited. */
					_n(
						'%d invite sent',
						'%d invites sent',
						sent,
						'editorialorbit'
					),
					sent
				),
			} );
		} catch ( error ) {
			const params = fieldErrors( error );
			if ( params ) {
				setErrors( rowErrors( filled, params ) );
				throw new Error(
					params.invites ||
						__(
							'Fix the marked rows to continue.',
							'editorialorbit'
						)
				);
			}
			throw error;
		}
	};

	let body;
	if ( loadError ) {
		body = <Banner kind="error">{ loadError }</Banner>;
	} else if ( ! roles ) {
		body = (
			<SkeletonText
				lines={ 3 }
				label={ __( 'Loading roles', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<>
				<ul className="eo-welcome__invites">
					{ rows.map( ( row, index ) => (
						<li key={ row.id } className="eo-welcome__invite">
							<FormField
								label={ sprintf(
									/* translators: %d: row number. */
									__( 'Email %d', 'editorialorbit' ),
									index + 1
								) }
								hideLabel={ index > 0 }
								error={ errors[ row.id ]?.email }
							>
								<Input
									type="email"
									width="full"
									value={ row.email }
									placeholder={ __(
										'name@example.com',
										'editorialorbit'
									) }
									invalid={ Boolean(
										errors[ row.id ]?.email
									) }
									onChange={ ( email ) =>
										change( row.id, { email } )
									}
								/>
							</FormField>
							<FormField
								label={ sprintf(
									/* translators: %d: row number. */
									__( 'Role %d', 'editorialorbit' ),
									index + 1
								) }
								hideLabel={ index > 0 }
								error={ errors[ row.id ]?.role }
							>
								<Select
									value={ row.role }
									options={ roles.options }
									invalid={ Boolean(
										errors[ row.id ]?.role
									) }
									onChange={ ( role ) =>
										change( row.id, { role } )
									}
								/>
							</FormField>
							{ rows.length > 1 && (
								<Button
									variant="tertiary"
									size="sm"
									className="eo-welcome__invite-remove"
									onClick={ () =>
										setRows( ( current ) =>
											current.filter(
												( item ) => item.id !== row.id
											)
										)
									}
								>
									{ __( 'Remove', 'editorialorbit' ) }
								</Button>
							) }
						</li>
					) ) }
				</ul>
				{ rows.length < MAX_INVITES && (
					<Button
						variant="secondary"
						size="sm"
						onClick={ () =>
							setRows( ( current ) => [
								...current,
								newRow( roles.initial ),
							] )
						}
					>
						{ __( 'Add another person', 'editorialorbit' ) }
					</Button>
				) }
			</>
		);
	}

	return (
		<div>
			<StepHeading
				icon={ IconUsers }
				tint="peach"
				headingRef={ headingRef }
				title={ __( 'Invite your team', 'editorialorbit' ) }
				lead={ __(
					'Add the people who write, review and approve. Each one gets an email with a link to set their password.',
					'editorialorbit'
				) }
			/>
			{ body }
		</div>
	);
}
