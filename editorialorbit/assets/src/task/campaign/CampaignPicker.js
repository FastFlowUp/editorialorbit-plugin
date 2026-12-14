/**
 * The campaign breadcrumb as a picker (EO-PLAN-033 "the campaign can be changed inline",
 * SCR-WF-05 "Campaign breadcrumb", M1-T70). The header renders it when
 * the task has `campaign` and the person can edit the task. Loads in its own
 * chunk the first time the header shows it.
 *
 * Opens a popover with the campaigns, sub-campaigns under their parents, and "No campaign"
 * (hidden while "Require a campaign" is on, R244). Choosing one saves with
 * `PATCH /tasks/{id}` `campaign_id`, refreshes the task and shows a toast with Undo.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Combobox,
	IconChevronDown,
	Popover,
	PopoverFooter,
	Skeleton,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { NO_CAMPAIGN, moveCampaign, pickerOptions } from './model';
import './campaign-picker.scss';

/**
 * The trigger's look: the campaign dot and name, like the breadcrumb link it replaces.
 *
 * @param {Object} props
 * @param {Object} props.campaign `{title, color}` or null.
 */
function CrumbLabel( { campaign } ) {
	return (
		<>
			{ campaign?.color && (
				<span
					className="eo-task-campaign__dot"
					style={ { background: dotColor( campaign.color ) } }
					aria-hidden="true"
				/>
			) }
			<span className="eo-task-campaign__name">
				{ campaign?.title || __( 'No campaign', 'editorialorbit' ) }
			</span>
		</>
	);
}

/**
 * A campaign colour name (`violet`) or a hex colour, as CSS.
 *
 * @param {string} color Colour.
 * @return {string} CSS colour.
 */
function dotColor( color ) {
	return /^[a-z]+$/.test( color )
		? `var(--eo-color-campaign-${ color })`
		: color;
}

/**
 * @param {Object}   props
 * @param {Object}   props.task      Task with `id` and `campaign`.
 * @param {Function} props.api       Fetcher from createApi().
 * @param {Function} props.onChanged Reload the task quietly.
 */
export function CampaignPicker( { task, api, onChanged } ) {
	const toast = useToast();
	const input = useRef( null );
	const [ open, setOpen ] = useState( false );
	const [ meta, setMeta ] = useState( { status: 'idle', options: [] } );
	const [ saving, setSaving ] = useState( false );
	const campaign = task.campaign;

	const load = useCallback( async () => {
		setMeta( { status: 'loading', options: [] } );
		try {
			const filters = await api( '/tasks/filters' );
			setMeta( {
				status: 'ready',
				options: pickerOptions(
					filters,
					__( 'No campaign', 'editorialorbit' )
				),
			} );
		} catch ( error ) {
			setMeta( {
				status: 'error',
				options: [],
				message: errorMessage(
					error,
					__( 'Couldn’t load the campaigns.', 'editorialorbit' )
				),
			} );
		}
	}, [ api ] );

	// The list arrives after the popover opens: put focus in its search box then.
	useEffect( () => {
		if ( open && meta.status === 'ready' ) {
			input.current?.focus();
		}
	}, [ open, meta.status ] );

	const onOpenChange = ( next ) => {
		setOpen( next );
		if ( next && meta.status !== 'ready' && meta.status !== 'loading' ) {
			load();
		}
	};

	const choose = async ( value ) => {
		setOpen( false );
		const to = value && value !== NO_CAMPAIGN ? Number( value ) : null;
		const picked = meta.options.find(
			( option ) => option.value === value
		);
		setSaving( true );
		try {
			await moveCampaign( {
				patch: ( data ) =>
					api( `/tasks/${ task.id }`, { method: 'PATCH', data } ),
				refresh: onChanged,
				toast,
				from: campaign?.id || null,
				to,
				title: picked?.label,
				copy: {
					moved: ( title ) =>
						sprintf(
							/* translators: %s: campaign name. */
							__( 'Moved to %s', 'editorialorbit' ),
							title
						),
					removed: __(
						'Removed from its campaign',
						'editorialorbit'
					),
					failed: ( error ) =>
						errorMessage(
							error,
							__(
								'Couldn’t change the campaign. Try again.',
								'editorialorbit'
							)
						),
					undoFailed: ( error ) =>
						errorMessage(
							error,
							__(
								'Couldn’t undo the campaign change.',
								'editorialorbit'
							)
						),
				},
			} );
		} finally {
			setSaving( false );
		}
	};

	let body;
	if ( meta.status === 'error' ) {
		body = (
			<p className="eo-task-campaign__error" role="alert">
				{ meta.message }
			</p>
		);
	} else if ( meta.status !== 'ready' ) {
		body = (
			<Skeleton
				width="100%"
				height={ 32 }
				aria-label={ __( 'Loading campaigns', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<Combobox
				ref={ input }
				aria-label={ __( 'Campaign', 'editorialorbit' ) }
				placeholder={ __( 'Find a campaign', 'editorialorbit' ) }
				options={ meta.options }
				value={ campaign?.id ? String( campaign.id ) : NO_CAMPAIGN }
				onChange={ ( value ) => choose( String( value ) ) }
			/>
		);
	}

	// The picker takes the place of the campaign link, so the link moves inside it.
	const footer = campaign?.url ? (
		<PopoverFooter>
			<Button
				variant="tertiary"
				size="sm"
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
				render={ <a href={ campaign.url } /> }
			>
				{ __( 'Open campaign', 'editorialorbit' ) }
			</Button>
		</PopoverFooter>
	) : null;

	return (
		<Popover
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Move to campaign', 'editorialorbit' ) }
			size="md"
			placement="bottom-start"
			className="eo-task-campaign__popover"
			trigger={
				<button
					type="button"
					className="eo-task-campaign__trigger"
					style={
						campaign?.color
							? {
									'--eo-campaign-tag': dotColor(
										campaign.color
									),
							  }
							: undefined
					}
					disabled={ saving }
					aria-label={ sprintf(
						/* translators: %s: campaign name, or "No campaign". */
						__( 'Change campaign: %s', 'editorialorbit' ),
						campaign?.title || __( 'No campaign', 'editorialorbit' )
					) }
				>
					<CrumbLabel campaign={ campaign } />
					<IconChevronDown size={ 12 } aria-hidden="true" />
				</button>
			}
		>
			{ body }
			{ footer }
		</Popover>
	);
}

export default CampaignPicker;
