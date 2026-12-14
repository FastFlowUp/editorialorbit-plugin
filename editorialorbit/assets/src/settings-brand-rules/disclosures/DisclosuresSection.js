/**
 * Settings › Brand rules › Disclosures (SCR-SET-18; EO-SET-018, EO-AI-016; M3-T42, M3-T47).
 *
 * The rule list (`GET /brand-rules/disclosures?include_counts=1`) with Move up / Move down
 * (`PUT …/order`), the rule dialog (`POST`, `PATCH`, `DELETE`) and, when the AI module or
 * Agent access is on, the AI-use note card, which saves `eorb_settings_brand_rules` through
 * the Settings shell's save bar (`GET|PUT /settings/brand-rules`).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import {
	howText,
	move,
	openTasksText,
	whenSummary,
} from '../../common/disclosures';
import { RuleDialog, useRuleChoices } from './RuleDialog';
import { AiNoteCard } from './AiNoteCard';
import './disclosures.scss';

/**
 * @param {Object}   props
 * @param {Function} props.api REST client (paths under `editorialorbit/v1`).
 */
export default function DisclosuresSection( { api } ) {
	const toast = useToast();
	const [ rules, setRules ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ removing, setRemoving ] = useState( null );
	const choices = useRuleChoices( api );
	const aiNote = Boolean( window.eorbGovernance?.aiNoteVisible );

	const load = useCallback( async () => {
		setError( '' );
		try {
			setRules(
				await api( '/brand-rules/disclosures?include_counts=1' )
			);
		} catch ( failure ) {
			setRules( [] );
			setError( errorMessage( failure ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const reorder = useCallback(
		async ( id, delta ) => {
			const ids = move(
				( rules || [] ).map( ( rule ) => rule.id ),
				id,
				delta
			);
			try {
				const ordered = await api( '/brand-rules/disclosures/order', {
					method: 'PUT',
					data: { ids },
				} );
				const counts = Object.fromEntries(
					( rules || [] ).map( ( rule ) => [
						rule.id,
						rule.open_tasks,
					] )
				);
				setRules(
					ordered.map( ( rule ) => ( {
						...rule,
						open_tasks: counts[ rule.id ],
					} ) )
				);
			} catch ( failure ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( failure ),
				} );
			}
		},
		[ api, rules, toast ]
	);

	const names = choices.names;
	const columns = useMemo(
		() => [
			{
				id: 'name',
				header: __( 'Rule', 'editorialorbit' ),
				minWidth: 180,
				cell: ( { row } ) => (
					<span className="eo-disclosures__name">
						{ row.original.name }
					</span>
				),
			},
			{
				id: 'when',
				header: __( 'When', 'editorialorbit' ),
				minWidth: 200,
				wrap: true,
				cell: ( { row } ) => whenSummary( row.original.when, names ),
			},
			{
				id: 'how',
				header: __( 'How', 'editorialorbit' ),
				minWidth: 160,
				hideBelow: 640,
				cell: ( { row } ) => howText( row.original ),
			},
			{
				id: 'applies',
				header: __( 'Applies to', 'editorialorbit' ),
				align: 'end',
				minWidth: 110,
				hideBelow: 720,
				cell: ( { row } ) =>
					openTasksText( row.original.open_tasks || 0 ),
			},
			{
				id: 'actions',
				header: () => (
					<span className="screen-reader-text">
						{ __( 'Actions', 'editorialorbit' ) }
					</span>
				),
				align: 'end',
				cell: ( { row } ) => {
					const index = ( rules || [] ).findIndex(
						( rule ) => rule.id === row.original.id
					);
					return (
						<span className="eo-disclosures__actions">
							<IconButton
								icon={ IconChevronUp }
								label={ sprintf(
									/* translators: %s: rule name. */
									__( 'Move %s up', 'editorialorbit' ),
									row.original.name
								) }
								size="sm"
								variant="ghost"
								disabled={ index <= 0 }
								onClick={ () => reorder( row.original.id, -1 ) }
							/>
							<IconButton
								icon={ IconChevronDown }
								label={ sprintf(
									/* translators: %s: rule name. */
									__( 'Move %s down', 'editorialorbit' ),
									row.original.name
								) }
								size="sm"
								variant="ghost"
								disabled={ index >= ( rules || [] ).length - 1 }
								onClick={ () => reorder( row.original.id, 1 ) }
							/>
							<Button
								size="sm"
								variant="tertiary"
								onClick={ () => setEditing( row.original ) }
							>
								{ __( 'Edit', 'editorialorbit' ) }
							</Button>
						</span>
					);
				},
			},
		],
		[ names, reorder, rules ]
	);

	const hasRules = Array.isArray( rules ) && rules.length > 0;

	return (
		<div className="eo-disclosures">
			<div className="eo-disclosures__head">
				<p className="eo-disclosures__lead">
					{ __(
						'Notes some posts must carry, such as a sponsorship note or a financial disclaimer. Checked when a task is submitted or approved.',
						'editorialorbit'
					) }
				</p>
				{ hasRules && (
					<Button
						variant="secondary"
						onClick={ () => setEditing( {} ) }
					>
						{ __( 'Add disclosure rule', 'editorialorbit' ) }
					</Button>
				) }
			</div>

			<DataTable
				className="eo-disclosures__table"
				caption={ __( 'Disclosure rules', 'editorialorbit' ) }
				columns={ columns }
				data={ rules || [] }
				getRowId={ ( row ) => String( row.id ) }
				busy={ rules === null }
				virtualize={ false }
				error={
					error ? (
						<Banner
							kind="error"
							actions={
								<Button variant="secondary" onClick={ load }>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							}
						>
							{ error }
						</Banner>
					) : undefined
				}
				empty={
					<EmptyState
						size="inline"
						message={ __(
							'Make sure sponsored or regulated posts always carry the right note.',
							'editorialorbit'
						) }
						action={
							<Button
								variant="primary"
								onClick={ () => setEditing( {} ) }
							>
								{ __(
									'Add disclosure rule',
									'editorialorbit'
								) }
							</Button>
						}
					/>
				}
			/>

			{ aiNote && <AiNoteCard /> }

			<RuleDialog
				open={ editing !== null }
				rule={ editing }
				api={ api }
				choices={ choices }
				onOpenChange={ ( open ) => ! open && setEditing( null ) }
				onDelete={ ( rule ) => {
					setEditing( null );
					setRemoving( rule );
				} }
				onSaved={ () => {
					setEditing( null );
					toast.show( {
						variant: 'success',
						message: __( 'Rule saved.', 'editorialorbit' ),
					} );
					load();
				} }
			/>

			<Dialog
				open={ removing !== null }
				onOpenChange={ ( open ) => ! open && setRemoving( null ) }
				title={ __( 'Delete this rule?', 'editorialorbit' ) }
				description={ __(
					'Notes it added are taken out of each post the next time it’s updated.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Delete rule', 'editorialorbit' ),
					tone: 'danger',
					onAction: async () => {
						try {
							await api(
								`/brand-rules/disclosures/${ removing.id }`,
								{ method: 'DELETE' }
							);
							setRemoving( null );
							toast.show( {
								variant: 'success',
								message: __(
									'Rule deleted.',
									'editorialorbit'
								),
							} );
							load();
						} catch ( failure ) {
							toast.show( {
								variant: 'error',
								message: errorMessage( failure ),
							} );
						}
					},
				} }
			/>
		</div>
	);
}
