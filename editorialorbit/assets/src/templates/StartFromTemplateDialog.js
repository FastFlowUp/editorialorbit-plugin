/**
 * "+ New › Start from template…" (ux-guidelines §1.2, SCR-CORE-04; EO-PLAN-029 AC2,
 * EO-PLAN-008): a picker listing the campaign and task templates this person may use, each
 * with its one-line description, then the form pre-filled from the chosen one: Title (the
 * template's) and Start date (when its dates are relative; offsets count from it).
 * `POST /campaigns` or `POST /tasks` with `template_id` + `start_date`, then the new campaign
 * or task opens. Settings › Templates "Use" opens it with the template already chosen.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	FormField,
	Input,
	RadioGroup,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage, fieldErrors } from '../common/api';
import {
	TITLE_MAX,
	campaignCreatedText,
	createsText,
	hasPlaceholders,
	payloadTitle,
	skippedCount,
	startErrors,
	startRequest,
	todayDay,
} from './templates';

/**
 * The templates this person can use, campaign ones first.
 *
 * @param {Array}  list Templates.
 * @param {Object} can  `{manage_campaigns, create_tasks}`.
 * @return {Array} Templates.
 */
export function usableTemplates( list, can = {} ) {
	return ( list || [] )
		.filter( ( template ) =>
			template.can ? template.can.use !== false : true
		)
		.filter( ( template ) =>
			template.type === 'task'
				? can.create_tasks !== false
				: can.manage_campaigns !== false
		)
		.sort(
			( a, b ) =>
				( a.type === 'campaign' ? 0 : 1 ) -
					( b.type === 'campaign' ? 0 : 1 ) ||
				String( a.name ).localeCompare( String( b.name ) )
		);
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open          Open.
 * @param {Function} props.onOpenChange  Open state change.
 * @param {Function} props.api           REST client.
 * @param {Object}   [props.can]         `{manage_campaigns, create_tasks, manage_settings}`.
 * @param {number}   [props.templateId]  Template chosen already (Settings › Use).
 * @param {string}   [props.today]       Site's today, `YYYY-MM-DD`.
 * @param {string}   [props.settingsUrl] Settings › Templates (empty state link).
 * @param {Function} [props.onCreated]   `( record, template ) => void`; by default the new
 *                                       campaign or task opens.
 */
export function StartFromTemplateDialog( {
	open,
	onOpenChange,
	api,
	can = {},
	templateId = 0,
	today,
	settingsUrl,
	onCreated,
} ) {
	const toast = useToast();
	const titleRef = useRef( null );
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ chosenId, setChosenId ] = useState( '' );
	const [ full, setFull ] = useState( {} );
	const [ values, setValues ] = useState( {
		title: '',
		titleEdited: false,
		start_date: todayDay( today ),
	} );
	const [ errors, setErrors ] = useState( {} );

	const load = () => {
		setLoadError( '' );
		setList( null );
		api( '/templates' )
			.then( ( data ) =>
				setList(
					usableTemplates( Array.isArray( data ) ? data : [], can )
				)
			)
			.catch( ( error ) =>
				setLoadError(
					errorMessage(
						error,
						__(
							'Couldn’t load templates. Check your connection and try again.',
							'editorialorbit'
						)
					)
				)
			);
	};

	useEffect( () => {
		if ( open ) {
			setChosenId( templateId ? String( templateId ) : '' );
			setValues( {
				title: '',
				titleEdited: false,
				start_date: todayDay( today ),
			} );
			setErrors( {} );
			load();
		}
		// Reset when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const chosen = useMemo(
		() =>
			( list || [] ).find(
				( template ) => String( template.id ) === chosenId
			) || null,
		[ list, chosenId ]
	);

	// The chosen template's payload, for its title (the form is pre-filled from it).
	useEffect( () => {
		if ( ! open || ! chosen || full[ chosen.id ] ) {
			return undefined;
		}
		let live = true;
		api( `/templates/${ chosen.id }` )
			.then( ( data ) => {
				if ( live ) {
					setFull( ( current ) => ( {
						...current,
						[ chosen.id ]: data,
					} ) );
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ open, chosen, full, api ] );

	useEffect( () => {
		if ( chosen && ! values.titleEdited ) {
			const title = payloadTitle( full[ chosen.id ] );
			setValues( ( current ) => ( {
				...current,
				title: hasPlaceholders( title ) ? '' : title,
			} ) );
		}
		// Only when the template or its payload changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ chosen, full ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( {
			...current,
			[ key ]: value,
			...( key === 'title' ? { titleEdited: true } : {} ),
		} ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	const choose = ( id ) => {
		setChosenId( id );
		setValues( ( current ) => ( { ...current, titleEdited: false } ) );
		setErrors( {} );
	};

	const create = async () => {
		const problems = startErrors( chosen, values );
		if ( Object.keys( problems ).length ) {
			setErrors( problems );
			throw new Error(
				problems.template ||
					__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		const { path, data } = startRequest( chosen, values );
		let record;
		try {
			record = await api( path, { method: 'POST', data } );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields?.title || fields?.start_date ) {
				setErrors( fields );
				throw new Error(
					__( 'Fix the fields marked below.', 'editorialorbit' )
				);
			}
			throw new Error(
				errorMessage(
					error,
					chosen.type === 'task'
						? __(
								'Couldn’t create the task. Try again.',
								'editorialorbit'
						  )
						: __(
								'Couldn’t create the campaign. Try again.',
								'editorialorbit'
						  )
				)
			);
		}
		if ( chosen.type === 'campaign' ) {
			const skipped = skippedCount( record );
			toast.show( {
				variant: 'success',
				message: skipped
					? sprintf(
							/* translators: 1: "Campaign created with 8 tasks", 2: number of skipped items. */
							__(
								'%1$s. %2$d things weren’t copied.',
								'editorialorbit'
							),
							campaignCreatedText( record ),
							skipped
					  )
					: campaignCreatedText( record ),
			} );
		} else {
			toast.show( {
				variant: 'success',
				message: __( 'Task created', 'editorialorbit' ),
			} );
		}
		if ( onCreated ) {
			onCreated( record, chosen );
			return;
		}
		if ( record?.page_url ) {
			const url = new URL( record.page_url, window.location.href );
			if ( chosen.type === 'task' ) {
				url.searchParams.set( 'tab', 'write' );
			}
			window.location.assign( url.toString() );
		}
	};

	const options = ( type ) =>
		( list || [] )
			.filter( ( template ) => template.type === type )
			.map( ( template ) => ( {
				value: String( template.id ),
				label: template.name,
				description: [ template.description, createsText( template ) ]
					.filter( Boolean )
					.join( ' · ' ),
			} ) );

	let picker;
	if ( loadError ) {
		picker = (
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
	} else if ( list === null ) {
		picker = (
			<SkeletonText
				lines={ 3 }
				label={ __( 'Loading templates', 'editorialorbit' ) }
			/>
		);
	} else if ( ! list.length ) {
		picker = (
			<EmptyState
				size="inline"
				headingLevel={ 3 }
				message={ __(
					'No templates yet. Save any campaign as a template from its ⋯ menu.',
					'editorialorbit'
				) }
				action={
					can.manage_settings && settingsUrl ? (
						<Button
							variant="secondary"
							// eslint-disable-next-line jsx-a11y/anchor-has-content
							render={ <a href={ settingsUrl } /> }
						>
							{ __( 'Manage templates', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
		);
	} else {
		const campaignOptions = options( 'campaign' );
		const taskOptions = options( 'task' );
		picker = (
			<div className="eo-template-start__lists">
				{ campaignOptions.length > 0 && (
					<RadioGroup
						label={ __( 'Campaign templates', 'editorialorbit' ) }
						variant="card"
						value={ chosenId }
						onChange={ choose }
						options={ campaignOptions }
						invalid={ Boolean( errors.template ) }
					/>
				) }
				{ taskOptions.length > 0 && (
					<RadioGroup
						label={ __( 'Task templates', 'editorialorbit' ) }
						variant="card"
						value={ chosenId }
						onChange={ choose }
						options={ taskOptions }
						invalid={ Boolean( errors.template ) }
					/>
				) }
			</div>
		);
	}

	const isTask = chosen?.type === 'task';
	const relative = chosen && chosen.dates !== 'none';
	const templateTitle = chosen ? payloadTitle( full[ chosen.id ] ) : '';

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Start from template', 'editorialorbit' ) }
			description={ __(
				'Pick a template, then the day it starts. Dates in the template count from that day.',
				'editorialorbit'
			) }
			size="lg"
			className="eo-template-dialog eo-template-start"
			primaryAction={
				list && list.length
					? {
							label: isTask
								? __( 'Create task', 'editorialorbit' )
								: __( 'Create campaign', 'editorialorbit' ),
							onAction: create,
							disabledReason: chosen
								? undefined
								: __(
										'Choose a template first.',
										'editorialorbit'
								  ),
					  }
					: undefined
			}
		>
			<div className="eo-template-form">
				{ picker }
				{ chosen && (
					<div className="eo-template-start__form">
						<FormField
							label={
								isTask
									? __( 'Task title', 'editorialorbit' )
									: __( 'Campaign title', 'editorialorbit' )
							}
							help={
								hasPlaceholders( templateTitle ) &&
								! values.titleEdited
									? sprintf(
											/* translators: %s: title with placeholders like {month}. */
											__(
												'Leave empty to use “%s”, filled in with the start date.',
												'editorialorbit'
											),
											templateTitle
									  )
									: undefined
							}
							error={ errors.title }
							counter={ {
								value: values.title.length,
								max: TITLE_MAX,
							} }
						>
							<Input
								ref={ titleRef }
								value={ values.title }
								onChange={ ( value ) => set( 'title', value ) }
								width="full"
								maxLength={ TITLE_MAX + 20 }
							/>
						</FormField>
						{ relative && (
							<FormField
								label={ __( 'Start date', 'editorialorbit' ) }
								required
								help={
									isTask
										? __(
												'The due date counts from this day.',
												'editorialorbit'
										  )
										: __(
												'The campaign starts this day; its tasks’ dates count from it.',
												'editorialorbit'
										  )
								}
								error={ errors.start_date }
							>
								<DatePicker
									mode="date"
									value={ values.start_date || null }
									onChange={ ( value ) =>
										set(
											'start_date',
											typeof value === 'string'
												? value
												: ''
										)
									}
								/>
							</FormField>
						) }
					</div>
				) }
			</div>
		</Dialog>
	);
}

export default StartFromTemplateDialog;
