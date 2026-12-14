/**
 * "Save current view…" and the Rename / Share dialog (SCR-PLAN-09): a name (required, up to
 * 80 characters) and Who sees it (Only me, or roles and people, EO-PLAN-015).
 *
 * Saving while one of your own views is selected updates it; "Save as new view" makes another.
 * Editing (from Manage views) changes only the name and who sees it.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	CheckboxGroup,
	Checkbox,
	Combobox,
	Dialog,
	FormField,
	Input,
	RadioGroup,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';
import { NAME_MAX, nameError } from './saved-views';

/**
 * Starting values.
 *
 * @param {Object|null} view View being changed, or null.
 * @return {Object} Form values.
 */
function formValues( view ) {
	const roles = view?.shared_roles || [];
	const users = ( view?.shared_users || [] ).map( String );
	return {
		name: view?.name || '',
		audience: roles.length || users.length ? 'shared' : 'me',
		roles,
		users,
	};
}

/**
 * @param {Object}        props
 * @param {boolean}       props.open         Open.
 * @param {Function}      props.onOpenChange Open state change.
 * @param {'save'|'edit'} props.mode         Save the screen, or edit name and sharing.
 * @param {Object|null}   props.view         Own view to update or edit; null for a new one.
 * @param {Function}      props.capture      `() => {view_type, state}` of the screen.
 * @param {Function}      props.api          REST client.
 * @param {Array}         props.roles        `{slug, name}` roles that can open Plan.
 * @param {Array}         props.people       `{id, name}` people who can open Plan.
 * @param {number}        props.userId       The current user (left out of the people list).
 * @param {Function}      props.onSaved      Called with the saved view and whether it is new.
 */
export function ViewDialog( {
	open,
	onOpenChange,
	mode,
	view,
	capture,
	api,
	roles = [],
	people = [],
	userId,
	onSaved,
} ) {
	const nameRef = useRef( null );
	const [ values, setValues ] = useState( () => formValues( view ) );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		if ( open ) {
			setValues( formValues( view ) );
			setErrors( {} );
		}
		// Reset when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	const body = ( withState ) => {
		const shared = values.audience === 'shared';
		return {
			name: values.name.trim(),
			shared_roles: shared ? values.roles : [],
			shared_users: shared ? values.users.map( Number ) : [],
			...( withState ? { namespace: 'plan', ...capture() } : {} ),
		};
	};

	const submit = async ( asNew ) => {
		const problem = nameError( values.name );
		if ( problem ) {
			setErrors( { name: problem } );
			nameRef.current?.focus();
			throw new Error(
				__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		const updating = !! view?.id && ! asNew;
		try {
			const saved = await api(
				updating ? `/saved-views/${ view.id }` : '/saved-views',
				{
					method: updating ? 'PATCH' : 'POST',
					data: body( mode === 'save' ),
				}
			);
			onSaved?.( saved, ! updating );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			}
			throw new Error(
				fields
					? __( 'Fix the fields marked below.', 'editorialorbit' )
					: errorMessage(
							error,
							__(
								'Couldn’t save the view. Try again.',
								'editorialorbit'
							)
					  )
			);
		}
	};

	const saveAsNew = async () => {
		setBusy( true );
		try {
			await submit( true );
		} catch ( error ) {
			// The fields show what's wrong; other errors stay in the message below.
			setErrors( ( current ) =>
				Object.keys( current ).length
					? current
					: { form: error.message }
			);
		} finally {
			setBusy( false );
		}
	};

	const peopleOptions = people
		.filter( ( person ) => Number( person.id ) !== Number( userId ) )
		.map( ( person ) => ( {
			value: String( person.id ),
			label: person.name,
			kind: 'person',
			avatarId: person.id,
		} ) );

	let title = __( 'Save view', 'editorialorbit' );
	if ( mode === 'edit' ) {
		title = __( 'Edit view', 'editorialorbit' );
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ title }
			description={
				mode === 'save'
					? __(
							'A view remembers the layout, filters, sort and zoom.',
							'editorialorbit'
					  )
					: undefined
			}
			size="md"
			initialFocus={ nameRef }
			className="eo-saved-view-dialog"
			primaryAction={ {
				label:
					mode === 'edit'
						? __( 'Save changes', 'editorialorbit' )
						: __( 'Save view', 'editorialorbit' ),
				onAction: () => submit( false ),
			} }
			footerStart={
				mode === 'save' && view?.id ? (
					<Button
						variant="tertiary"
						onClick={ saveAsNew }
						loading={ busy }
					>
						{ __( 'Save as new view', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		>
			<div className="eo-saved-view-form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					required
					error={ errors.name }
					counter={ { value: values.name.length, max: NAME_MAX } }
				>
					<Input
						ref={ nameRef }
						value={ values.name }
						onChange={ ( value ) => set( 'name', value ) }
						width="full"
						maxLength={ NAME_MAX + 20 }
						placeholder={ __( 'My Q4 drafts', 'editorialorbit' ) }
					/>
				</FormField>
				<RadioGroup
					label={ __( 'Who sees it', 'editorialorbit' ) }
					value={ values.audience }
					onChange={ ( value ) => set( 'audience', value ) }
					options={ [
						{
							value: 'me',
							label: __( 'Only me', 'editorialorbit' ),
						},
						{
							value: 'shared',
							label: __(
								'My team: choose roles or people',
								'editorialorbit'
							),
							description: __(
								'They can open it and make their own copy, but only you can change it.',
								'editorialorbit'
							),
						},
					] }
				/>
				{ values.audience === 'shared' && (
					<div className="eo-saved-view-form__share">
						{ roles.length > 0 && (
							<CheckboxGroup
								label={ __( 'Roles', 'editorialorbit' ) }
								value={ values.roles }
								onChange={ ( value ) => set( 'roles', value ) }
							>
								{ roles.map( ( role ) => (
									<Checkbox
										key={ role.slug }
										value={ role.slug }
										label={ role.name }
									/>
								) ) }
							</CheckboxGroup>
						) }
						<FormField
							label={ __( 'People', 'editorialorbit' ) }
							error={ errors.shared_users }
							optional
						>
							<Combobox
								variant="people"
								multiple
								value={ values.users }
								onChange={ ( value ) =>
									set(
										'users',
										Array.isArray( value ) ? value : []
									)
								}
								options={ peopleOptions }
								placeholder={ __(
									'Add people',
									'editorialorbit'
								) }
							/>
						</FormField>
						{ errors.shared_roles && (
							<p className="eo-saved-view-form__error">
								{ errors.shared_roles }
							</p>
						) }
					</div>
				) }
				{ errors.form && (
					<p className="eo-saved-view-form__error" role="alert">
						{ errors.form }
					</p>
				) }
			</div>
		</Dialog>
	);
}
