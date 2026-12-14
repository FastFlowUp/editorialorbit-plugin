/**
 * Quick create a task (EO-PLAN-008; SCR-PLAN-01 "+ Add", SCR-PLAN-02 "Add task",
 * SCR-CORE-04 "+ New › Task"): Title (required, up to 200 characters), Planned date,
 * Assignee, Campaign, Post type (when there is more than one) and "Create linked post"
 * (checked). Saves with `POST /tasks` through the Plan store, so the task shows in every view
 * at once.
 *
 *   // In a dialog (+ New):
 *   <QuickCreateDialog open={ open } onOpenChange={ setOpen } onCreated={ ( task ) => … } />
 *
 *   // In a popover on a day or a board column:
 *   <QuickCreatePopover
 *     trigger={ <Button size="sm" icon={ IconPlus }>Add</Button> }
 *     defaults={ { day: '2026-12-10' } }            // or { status: 'draft' }
 *     onCreated={ ( task ) => toast.show( { message: 'Task created' } ) }
 *   />
 *
 * Options (people, campaigns, post types) come from `GET /tasks/filters` (the store's meta).
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Checkbox,
	Combobox,
	Dialog,
	FormField,
	Input,
	Popover,
	PopoverFooter,
	Select,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage, fieldErrors } from '../api';
import { dayToInstant } from '../dates';
import { getPlanStore, useStore } from '../stores';
import './quick-create.scss';

/** Longest title `POST /tasks` takes. */
export const TITLE_MAX = 200;

/**
 * The form's starting values.
 *
 * @param {Object} [defaults] `{title?, day?, status?, assignee_id?, campaign_id?, post_type?}`.
 * @return {Object} Values.
 */
export function initialValues( defaults = {} ) {
	return {
		title: defaults.title || '',
		day: defaults.day || '',
		assignee: defaults.assignee_id ? String( defaults.assignee_id ) : '',
		campaign: defaults.campaign_id ? String( defaults.campaign_id ) : '',
		post_type: defaults.post_type || '',
		create_post: defaults.create_post !== false,
		status: defaults.status || '',
	};
}

/**
 * Check the form; returns field => message.
 *
 * @param {Object}  values                    Values.
 * @param {Object}  [options]
 * @param {boolean} [options.requireCampaign] "Require a campaign" is on (EO-PLAN-030).
 * @return {Object<string, string>} Errors.
 */
export function validate( values, { requireCampaign = false } = {} ) {
	const errors = {};
	const title = values.title.trim();
	if ( ! title ) {
		errors.title = __( 'Give the task a title.', 'editorialorbit' );
	} else if ( title.length > TITLE_MAX ) {
		errors.title = __( 'Use 200 characters or fewer.', 'editorialorbit' );
	}
	if ( requireCampaign && ! values.campaign ) {
		errors.campaign = __( 'Choose a campaign', 'editorialorbit' );
	}
	return errors;
}

/**
 * Whether quick create must have a campaign: the `GET /tasks/filters` says so
 * (`require_campaign`, EO-PLAN-030) and campaigns are offered.
 *
 * @param {Object|null} meta `GET /tasks/filters` body.
 * @return {boolean} Required.
 */
export function campaignRequired( meta ) {
	return !! meta?.require_campaign && Array.isArray( meta?.campaigns );
}

/**
 * The `POST /tasks` body.
 *
 * @param {Object} values Values.
 * @return {Object} Body.
 */
export function toRequest( values ) {
	const body = {
		title: values.title.trim(),
		create_post: !! values.create_post,
	};
	const planned = dayToInstant( values.day );
	if ( planned ) {
		body.planned_at = planned;
		body.planned_all_day = true;
	}
	if ( values.assignee ) {
		body.assignee_id = Number( values.assignee );
	}
	if ( values.campaign ) {
		body.campaign_id = Number( values.campaign );
	}
	if ( values.post_type ) {
		body.post_type = values.post_type;
	}
	if ( values.status && values.status !== 'draft' ) {
		body.status = values.status;
	}
	return body;
}

/**
 * Server errors on fields: `rest_invalid_param` params, and "Require a campaign" (EO-PLAN-030).
 *
 * @param {any} error Rejection.
 * @return {Object<string, string>|null} Field errors.
 */
export function serverFieldErrors( error ) {
	if ( error?.code === 'eorb_campaign_required' ) {
		return { campaign: __( 'Choose a campaign', 'editorialorbit' ) };
	}
	const params = fieldErrors( error );
	if ( ! params ) {
		return null;
	}
	const map = {
		assignee_id: 'assignee',
		campaign_id: 'campaign',
		planned_at: 'day',
	};
	return Object.fromEntries(
		Object.entries( params ).map( ( [ key, message ] ) => [
			map[ key ] || key,
			message,
		] )
	);
}

/**
 * The form state and its submit.
 *
 * @param {Object}   args
 * @param {Object}   [args.defaults]  Starting values.
 * @param {Object}   [args.store]     Plan store.
 * @param {Function} [args.onCreated] Called with the new task.
 * @return {Object} `{values, set, errors, submit, meta, reset}`.
 */
export function useQuickCreate( {
	defaults,
	store = getPlanStore(),
	onCreated,
} ) {
	const [ values, setValues ] = useState( () => initialValues( defaults ) );
	const [ errors, setErrors ] = useState( {} );
	const meta = useStore( store, ( state ) => state.meta );

	useEffect( () => {
		store.loadMeta();
	}, [ store ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	/**
	 * Validate and save. Rejects with an Error whose message is shown by the dialog.
	 *
	 * @return {Promise<Object>} The new task.
	 */
	const submit = async () => {
		const found = validate( values, {
			requireCampaign: campaignRequired( meta ),
		} );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		try {
			const task = await store.createTask( toRequest( values ) );
			onCreated?.( task );
			return task;
		} catch ( error ) {
			const fields = serverFieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			}
			throw new Error(
				fields
					? __( 'Fix the fields marked below.', 'editorialorbit' )
					: errorMessage(
							error,
							__(
								'Couldn’t create the task. Try again.',
								'editorialorbit'
							)
					  )
			);
		}
	};

	return {
		values,
		set,
		errors,
		submit,
		meta,
		reset: () => {
			setValues( initialValues( defaults ) );
			setErrors( {} );
		},
	};
}

/**
 * The campaign choices: "No campaign" first unless a campaign is required.
 *
 * @param {Array}   campaigns `{id, title}` list.
 * @param {boolean} required  "Require a campaign" is on.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function campaignOptions( campaigns, required ) {
	const list = ( campaigns || [] ).map( ( campaign ) => ( {
		value: String( campaign.id ),
		label: campaign.title,
	} ) );
	return required
		? list
		: [
				{ value: '', label: __( 'No campaign', 'editorialorbit' ) },
				...list,
		  ];
}

/**
 * The fields, shared by the dialog and the popover.
 *
 * @param {Object}   props
 * @param {Object}   props.form       From useQuickCreate().
 * @param {Object}   [props.titleRef] Ref for the title input.
 * @param {Function} [props.onEnter]  Enter in the title submits.
 */
export function QuickCreateFields( { form, titleRef, onEnter } ) {
	const { values, set, errors, meta } = form;
	const people = useMemo(
		() =>
			( meta?.users || [] ).map( ( user ) => ( {
				value: String( user.id ),
				label: user.name,
				kind: 'person',
				avatarId: user.id,
			} ) ),
		[ meta ]
	);
	const campaigns = Array.isArray( meta?.campaigns ) ? meta.campaigns : null;
	const required = campaignRequired( meta );
	const postTypes = meta?.post_types || [];

	return (
		<div className="eo-quick-create">
			<FormField
				label={ __( 'Title', 'editorialorbit' ) }
				required
				error={ errors.title }
				counter={ { value: values.title.length, max: TITLE_MAX } }
			>
				<Input
					ref={ titleRef }
					value={ values.title }
					onChange={ ( value ) => set( 'title', value ) }
					width="full"
					maxLength={ TITLE_MAX + 20 }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' && onEnter ) {
							event.preventDefault();
							onEnter();
						}
					} }
				/>
			</FormField>
			<div className="eo-quick-create__row">
				<FormField
					label={ __( 'Planned date', 'editorialorbit' ) }
					error={ errors.day }
				>
					<DatePicker
						mode="date"
						value={ values.day || null }
						onChange={ ( value ) =>
							set( 'day', typeof value === 'string' ? value : '' )
						}
						clearable
					/>
				</FormField>
				<FormField
					label={ __( 'Assignee', 'editorialorbit' ) }
					error={ errors.assignee }
				>
					<Combobox
						variant="people"
						value={ values.assignee }
						onChange={ ( value ) =>
							set(
								'assignee',
								Array.isArray( value )
									? value[ 0 ] || ''
									: value || ''
							)
						}
						options={ people }
						placeholder={ __( 'Unassigned', 'editorialorbit' ) }
					/>
				</FormField>
			</div>
			{ ( campaigns || postTypes.length > 1 ) && (
				<div className="eo-quick-create__row">
					{ campaigns && (
						<FormField
							label={ __( 'Campaign', 'editorialorbit' ) }
							error={ errors.campaign }
							required={ required }
							optional={ ! required }
						>
							<Select
								value={ values.campaign }
								onChange={ ( value ) =>
									set( 'campaign', value )
								}
								placeholder={
									required
										? __(
												'Choose a campaign',
												'editorialorbit'
										  )
										: __( 'No campaign', 'editorialorbit' )
								}
								options={ campaignOptions(
									campaigns,
									required
								) }
							/>
						</FormField>
					) }
					{ postTypes.length > 1 && (
						<FormField
							label={ __( 'Post type', 'editorialorbit' ) }
							error={ errors.post_type }
						>
							<Select
								value={
									values.post_type || postTypes[ 0 ].slug
								}
								onChange={ ( value ) =>
									set( 'post_type', value )
								}
								options={ postTypes.map( ( type ) => ( {
									value: type.slug,
									label: type.label,
								} ) ) }
							/>
						</FormField>
					) }
				</div>
			) }
			<Checkbox
				label={ __( 'Create linked post', 'editorialorbit' ) }
				description={ __(
					'Starts a draft post for the writing.',
					'editorialorbit'
				) }
				checked={ values.create_post }
				onChange={ ( checked ) => set( 'create_post', checked ) }
			/>
		</div>
	);
}

/**
 * Quick create in a Dialog (+ New › Task).
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Object}   [props.defaults]   Starting values.
 * @param {Function} [props.onCreated]  Called with the new task.
 * @param {Object}   [props.store]      Plan store.
 */
export function QuickCreateDialog( {
	open,
	onOpenChange,
	defaults,
	onCreated,
	store,
} ) {
	const titleRef = useRef( null );
	const form = useQuickCreate( { defaults, store, onCreated } );
	const { reset } = form;

	useEffect( () => {
		if ( open ) {
			reset();
		}
		// Reset only when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'New task', 'editorialorbit' ) }
			size="md"
			initialFocus={ titleRef }
			primaryAction={ {
				label: __( 'Create task', 'editorialorbit' ),
				onAction: () => form.submit().then( () => undefined ),
			} }
		>
			<QuickCreateFields form={ form } titleRef={ titleRef } />
		</Dialog>
	);
}

/**
 * Quick create in a Popover on a day or a board column.
 *
 * @param {Object}      props
 * @param {JSX.Element} props.trigger     The "+ Add" control.
 * @param {Object}      [props.defaults]  Starting values (`day`, `status`).
 * @param {Function}    [props.onCreated] Called with the new task.
 * @param {Object}      [props.store]     Plan store.
 * @param {string}      [props.placement] Popover placement.
 */
export function QuickCreatePopover( {
	trigger,
	defaults,
	onCreated,
	store,
	placement = 'bottom-start',
} ) {
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( '' );
	const titleRef = useRef( null );
	const form = useQuickCreate( {
		defaults,
		store,
		onCreated: ( task ) => {
			setOpen( false );
			onCreated?.( task );
		},
	} );
	const { reset } = form;

	useEffect( () => {
		if ( open ) {
			reset();
			setMessage( '' );
		}
		// Reset only when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const save = () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		setMessage( '' );
		form.submit()
			.catch( ( error ) => setMessage( error.message ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			modal
			size="lg"
			placement={ placement }
			title={ __( 'New task', 'editorialorbit' ) }
			initialFocus={ titleRef }
			trigger={ trigger }
		>
			<QuickCreateFields
				form={ form }
				titleRef={ titleRef }
				onEnter={ save }
			/>
			{ message && (
				<p className="eo-quick-create__error" role="alert">
					{ message }
				</p>
			) }
			<PopoverFooter>
				<Button variant="tertiary" onClick={ () => setOpen( false ) }>
					{ __( 'Cancel', 'editorialorbit' ) }
				</Button>
				<Button variant="primary" loading={ busy } onClick={ save }>
					{ __( 'Create task', 'editorialorbit' ) }
				</Button>
			</PopoverFooter>
		</Popover>
	);
}
