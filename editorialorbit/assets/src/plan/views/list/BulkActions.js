/**
 * The bulk bar's actions (EO-PLAN-006, SCR-PLAN-03 "Bulk bar"): Change status, Assign, Move
 * dates, Labels, Move to campaign (while the campaigns module is on, `GET /tasks/filters` lists
 * `campaigns`) and Edit… (the Bulk edit dialog, EO-PLAN-041). Each calls `onApply( changes )`,
 * which sends `POST /tasks/bulk` and shows the result with Undo.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Combobox,
	FormField,
	Input,
	Menu,
	MenuButton,
	Popover,
	PopoverFooter,
	Select,
} from '@editorialorbit/ui';
import {
	bulkStatuses,
	campaignChange,
	campaignOptions,
	parseShift,
} from './bulk';

const UNASSIGNED = '0';

/**
 * "Assign": a people picker from the Plan's users, with Unassigned.
 *
 * @param {Object}   props
 * @param {Object}   props.meta    `GET /tasks/filters`.
 * @param {Function} props.onApply Called with the changes.
 * @param {boolean}  props.busy    A bulk edit is running.
 */
function AssignAction( { meta, onApply, busy } ) {
	const [ open, setOpen ] = useState( false );
	const options = [
		{
			value: UNASSIGNED,
			label: __( 'Unassigned', 'editorialorbit' ),
		},
		...( meta?.users || [] ).map( ( user ) => ( {
			value: String( user.id ),
			label: user.name,
			avatarId: user.id,
		} ) ),
	];
	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Assign to', 'editorialorbit' ) }
			size="md"
			trigger={
				<MenuButton size="sm" disabled={ busy }>
					{ __( 'Assign', 'editorialorbit' ) }
				</MenuButton>
			}
		>
			<Combobox
				variant="people"
				aria-label={ __( 'Assign to', 'editorialorbit' ) }
				placeholder={ __( 'Type a name', 'editorialorbit' ) }
				options={ options }
				onChange={ ( value ) => {
					const id = parseInt( String( value ), 10 );
					setOpen( false );
					onApply( { assignee_id: id > 0 ? id : null } );
				} }
			/>
		</Popover>
	);
}

/**
 * "Move to campaign" (R126): move the tasks to a campaign, or to "No campaign".
 *
 * @param {Object}   props
 * @param {Object}   props.meta    `GET /tasks/filters` (with `campaigns`).
 * @param {Function} props.onApply Called with the changes.
 * @param {boolean}  props.busy    A bulk edit is running.
 */
function CampaignAction( { meta, onApply, busy } ) {
	const [ open, setOpen ] = useState( false );
	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Move to campaign', 'editorialorbit' ) }
			size="md"
			trigger={
				<MenuButton size="sm" disabled={ busy }>
					{ __( 'Move to campaign', 'editorialorbit' ) }
				</MenuButton>
			}
		>
			<Combobox
				aria-label={ __( 'Campaign', 'editorialorbit' ) }
				placeholder={ __( 'Type a campaign', 'editorialorbit' ) }
				options={ campaignOptions(
					meta?.campaigns,
					__( 'No campaign', 'editorialorbit' )
				) }
				onChange={ ( value ) => {
					const campaign = campaignChange( value );
					if ( campaign === undefined ) {
						return;
					}
					setOpen( false );
					onApply( { campaign_id: campaign } );
				} }
			/>
		</Popover>
	);
}

/**
 * "Move dates": shift planned dates by ±N days.
 *
 * @param {Object}   props
 * @param {Function} props.onApply Called with the changes.
 * @param {boolean}  props.busy    A bulk edit is running.
 */
function ShiftAction( { onApply, busy } ) {
	const [ open, setOpen ] = useState( false );
	const [ text, setText ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const apply = ( event ) => {
		event?.preventDefault?.();
		const days = parseShift( text );
		if ( days === null ) {
			setError(
				__(
					'Type a whole number of days, like 3 or -2 (up to 365).',
					'editorialorbit'
				)
			);
			return;
		}
		setOpen( false );
		setText( '' );
		setError( '' );
		onApply( { shift_days: days } );
	};
	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Move planned dates', 'editorialorbit' ) }
			size="sm"
			trigger={
				<MenuButton size="sm" disabled={ busy }>
					{ __( 'Move dates', 'editorialorbit' ) }
				</MenuButton>
			}
		>
			<form onSubmit={ apply }>
				<FormField
					label={ __( 'Days', 'editorialorbit' ) }
					help={ __(
						'Use a minus sign to move earlier. Tasks without a planned date stay as they are.',
						'editorialorbit'
					) }
					error={ error || undefined }
				>
					<Input
						variant="number"
						inputMode="numeric"
						value={ text }
						placeholder="3"
						onChange={ ( value ) => {
							setText( value );
							setError( '' );
						} }
					/>
				</FormField>
				<PopoverFooter>
					<Button
						variant="tertiary"
						onClick={ () => setOpen( false ) }
					>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
					<Button type="submit" variant="primary">
						{ __( 'Move', 'editorialorbit' ) }
					</Button>
				</PopoverFooter>
			</form>
		</Popover>
	);
}

/**
 * "Labels": add or remove labels of one type.
 *
 * @param {Object}   props
 * @param {Object}   props.meta    `GET /tasks/filters`.
 * @param {Function} props.onApply Called with the changes.
 * @param {boolean}  props.busy    A bulk edit is running.
 */
function LabelsAction( { meta, onApply, busy } ) {
	const types = ( meta?.label_types || [] ).filter(
		( type ) => ( type.terms || [] ).length
	);
	const [ open, setOpen ] = useState( false );
	const [ typeSlug, setTypeSlug ] = useState( '' );
	const [ terms, setTerms ] = useState( [] );
	if ( ! types.length ) {
		return null;
	}
	const type =
		types.find( ( entry ) => entry.slug === typeSlug ) || types[ 0 ];
	const apply = ( key ) => {
		if ( ! terms.length ) {
			return;
		}
		setOpen( false );
		setTerms( [] );
		onApply( { [ key ]: { [ type.slug ]: terms } } );
	};
	return (
		<Popover
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Labels', 'editorialorbit' ) }
			size="md"
			trigger={
				<MenuButton size="sm" disabled={ busy }>
					{ __( 'Labels', 'editorialorbit' ) }
				</MenuButton>
			}
		>
			<div className="eo-list-view__label-form">
				{ types.length > 1 && (
					<FormField label={ __( 'Label type', 'editorialorbit' ) }>
						<Select
							value={ type.slug }
							options={ types.map( ( entry ) => ( {
								value: entry.slug,
								label: entry.name || entry.slug,
							} ) ) }
							onChange={ ( value ) => {
								setTypeSlug( value );
								setTerms( [] );
							} }
						/>
					</FormField>
				) }
				<FormField label={ type.name || type.slug }>
					<Combobox
						multiple
						value={ terms }
						options={ ( type.terms || [] ).map( ( term ) => ( {
							value: term.slug,
							label: term.name || term.slug,
						} ) ) }
						placeholder={ __( 'Choose labels', 'editorialorbit' ) }
						onChange={ ( value ) =>
							setTerms( Array.isArray( value ) ? value : [] )
						}
					/>
				</FormField>
			</div>
			<PopoverFooter>
				<Button
					variant="secondary"
					disabled={ ! terms.length }
					onClick={ () => apply( 'labels_remove' ) }
				>
					{ __( 'Remove', 'editorialorbit' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ ! terms.length }
					onClick={ () => apply( 'labels_add' ) }
				>
					{ __( 'Add', 'editorialorbit' ) }
				</Button>
			</PopoverFooter>
		</Popover>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.meta     `GET /tasks/filters`.
 * @param {boolean}  props.busy     A bulk edit is running.
 * @param {Function} props.onApply  `( changes ) => Promise`.
 * @param {Function} [props.onEdit] Opens the Bulk edit dialog.
 */
export function BulkActions( { meta, busy, onApply, onEdit } ) {
	const statuses = bulkStatuses( meta );
	return (
		<span className="eo-list-view__bulk-actions">
			<Menu
				trigger={
					<MenuButton size="sm" disabled={ busy }>
						{ __( 'Change status', 'editorialorbit' ) }
					</MenuButton>
				}
				items={ statuses.map( ( status ) => ( {
					id: status.slug,
					label: status.label,
					onSelect: () => onApply( { status: status.slug } ),
				} ) ) }
			/>
			<AssignAction meta={ meta } onApply={ onApply } busy={ busy } />
			<ShiftAction onApply={ onApply } busy={ busy } />
			<LabelsAction meta={ meta } onApply={ onApply } busy={ busy } />
			{ Array.isArray( meta?.campaigns ) && (
				<CampaignAction
					meta={ meta }
					onApply={ onApply }
					busy={ busy }
				/>
			) }
			{ onEdit && (
				<Button
					size="sm"
					variant="secondary"
					disabled={ busy }
					onClick={ onEdit }
				>
					{ __( 'Edit…', 'editorialorbit' ) }
				</Button>
			) }
		</span>
	);
}

export default BulkActions;
