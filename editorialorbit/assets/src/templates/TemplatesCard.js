/**
 * Settings › Templates › Campaign and task templates (SCR-PLAN-14, EO-PLAN-029 AC3): tabs
 * Campaign templates | Task templates (`&type=campaign|task`), search and owner filters, and
 * a table (Name · Creates · Steps · Used) with **Use** and a row menu (Edit, Duplicate,
 * Delete). Delete happens at once and the toast's Undo brings the template back
 * (`POST /templates/{id}/restore`); records made from a template never change.
 * "New template" is the page's only primary button.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	CardHeader,
	EmptyState,
	IconButton,
	IconMore,
	Input,
	Menu,
	Select,
	SkeletonText,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { host } from './host';
import { TemplateEditDialog } from './TemplateEditDialog';
import {
	createsText,
	filterTemplates,
	ownerOptions,
	stepsText,
	typeFromSearch,
	typeUrl,
} from './templates';

/**
 * @param {Object}   props
 * @param {Function} props.api   REST client.
 * @param {Object}   [props.can] `{manage_campaigns, create_tasks}`.
 */
export function TemplatesCard( { api, can = {} } ) {
	const toast = useToast();
	const [ type, setType ] = useState( () =>
		typeFromSearch( window.location.search )
	);
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const [ owner, setOwner ] = useState( '' );
	const [ editing, setEditing ] = useState( null );

	const canWrite = can.manage_campaigns !== false;

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			const data = await api( '/templates' );
			setList( Array.isArray( data ) ? data : [] );
		} catch ( error ) {
			setLoadError(
				errorMessage(
					error,
					__(
						'Couldn’t load templates. Check your connection and try again.',
						'editorialorbit'
					)
				)
			);
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// A template saved from elsewhere on the page shows at once.
	useEffect(
		() =>
			host.onEvent( ( event ) => {
				if ( event.type === 'saved' ) {
					load();
				}
			} ),
		[ load ]
	);

	const chooseType = ( next ) => {
		setType( next );
		window.history.replaceState(
			window.history.state,
			'',
			typeUrl( window.location.href, next )
		);
	};

	const upsert = ( template ) =>
		setList( ( current ) => [
			...( current || [] ).filter( ( row ) => row.id !== template.id ),
			template,
		] );

	const duplicate = async ( template ) => {
		try {
			const copy = await api( `/templates/${ template.id }/duplicate`, {
				method: 'POST',
			} );
			upsert( copy );
			toast.show( {
				variant: 'success',
				message: __( 'Template duplicated', 'editorialorbit' ),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__(
						'Couldn’t duplicate the template. Try again.',
						'editorialorbit'
					)
				),
			} );
		}
	};

	const remove = async ( template ) => {
		try {
			await api( `/templates/${ template.id }`, { method: 'DELETE' } );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__(
						'Couldn’t delete the template. Try again.',
						'editorialorbit'
					)
				),
			} );
			return;
		}
		setList( ( current ) =>
			( current || [] ).filter( ( row ) => row.id !== template.id )
		);
		toast.show( {
			message: __( 'Template deleted', 'editorialorbit' ),
			onUndo: async () => {
				const back = await api( `/templates/${ template.id }/restore`, {
					method: 'POST',
				} );
				upsert( { ...template, ...back } );
			},
		} );
	};

	const owners = useMemo( () => ownerOptions( list ), [ list ] );
	const rows = useMemo(
		() => filterTemplates( list, { type, q, owner } ),
		[ list, type, q, owner ]
	);
	const ofType = ( list || [] ).filter( ( row ) => row.type === type );

	const rowMenu = ( template ) => [
		{
			id: 'edit',
			label: __( 'Edit', 'editorialorbit' ),
			onSelect: () => setEditing( { template } ),
		},
		{
			id: 'duplicate',
			label: __( 'Duplicate', 'editorialorbit' ),
			onSelect: () => duplicate( template ),
		},
		'separator',
		{
			id: 'delete',
			label: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
			onSelect: () => remove( template ),
		},
	];

	const table = () => {
		if ( loadError ) {
			return (
				<div className="eo-templates__pad">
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
				</div>
			);
		}
		if ( list === null ) {
			return (
				<div className="eo-templates__pad">
					<SkeletonText
						lines={ 3 }
						label={ __( 'Loading templates', 'editorialorbit' ) }
					/>
				</div>
			);
		}
		if ( ! ofType.length ) {
			return (
				<EmptyState
					size="inline"
					headingLevel={ 3 }
					message={
						type === 'task'
							? __(
									'No task templates yet. Save any task as a template from its More menu.',
									'editorialorbit'
							  )
							: __(
									'No templates yet. Save any campaign as a template from its ⋯ menu.',
									'editorialorbit'
							  )
					}
					action={
						canWrite ? (
							<Button
								variant="secondary"
								onClick={ () =>
									setEditing( { template: null } )
								}
							>
								{ __( 'New template', 'editorialorbit' ) }
							</Button>
						) : undefined
					}
				/>
			);
		}
		if ( ! rows.length ) {
			return (
				<EmptyState
					size="inline"
					kind="filtered"
					headingLevel={ 3 }
					message={ __(
						'No templates match these filters.',
						'editorialorbit'
					) }
					onClearFilters={ () => {
						setQ( '' );
						setOwner( '' );
					} }
				/>
			);
		}
		return (
			<div className="eo-templates__table-wrap">
				<table className="eo-templates__table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Name', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Creates', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Steps', 'editorialorbit' ) }
							</th>
							<th scope="col" className="eo-templates__used">
								{ __( 'Used', 'editorialorbit' ) }
							</th>
							<th scope="col">
								<span className="eo-visually-hidden">
									{ __( 'Actions', 'editorialorbit' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( template ) => (
							<tr key={ template.id }>
								<th scope="row">
									<span className="eo-templates__name">
										{ template.name }
									</span>
									{ template.visibility === 'me' && (
										<>
											{ ' ' }
											<Badge>
												{ __(
													'Only me',
													'editorialorbit'
												) }
											</Badge>
										</>
									) }
									{ template.description && (
										<span className="eo-templates__muted">
											{ template.description }
										</span>
									) }
									<span className="eo-templates__muted">
										{ sprintf(
											/* translators: %s: person's name. */
											__(
												'Saved by %s',
												'editorialorbit'
											),
											template.created_by_name ||
												__(
													'someone',
													'editorialorbit'
												)
										) }
									</span>
								</th>
								<td>{ createsText( template ) }</td>
								<td>{ stepsText( template ) }</td>
								<td className="eo-templates__used">
									{ Number( template.used || 0 ) }
								</td>
								<td className="eo-templates__actions">
									<div className="eo-templates__row-actions">
										{ template.can?.use !== false && (
											<Button
												variant="secondary"
												size="sm"
												onClick={ () =>
													host.open( 'start', {
														templateId: template.id,
													} )
												}
											>
												{ __(
													'Use',
													'editorialorbit'
												) }
												<span className="eo-visually-hidden">
													{ ' ' }
													{ template.name }
												</span>
											</Button>
										) }
										{ canWrite &&
											template.can?.edit !== false && (
												<Menu
													placement="bottom-end"
													trigger={
														<IconButton
															icon={ IconMore }
															label={ sprintf(
																/* translators: %s: template name. */
																__(
																	'More actions for %s',
																	'editorialorbit'
																),
																template.name
															) }
														/>
													}
													items={ rowMenu(
														template
													) }
												/>
											) }
									</div>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		);
	};

	return (
		<Card
			as="section"
			padding="none"
			aria-labelledby="eo-templates-title"
			className="eo-templates"
		>
			<CardHeader
				title={ __( 'Campaign and task templates', 'editorialorbit' ) }
				titleId="eo-templates-title"
				description={ __(
					'Start campaigns and tasks from a saved structure. Save any campaign or task as a template from its ⋯ menu.',
					'editorialorbit'
				) }
				headingLevel={ 2 }
				actions={
					canWrite ? (
						<Button
							variant="primary"
							disabled={ list === null }
							onClick={ () => setEditing( { template: null } ) }
						>
							{ __( 'New template', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
			<Tabs selectedId={ type } onSelect={ chooseType } variant="panel">
				<TabList
					className="eo-templates__tabs"
					aria-label={ __( 'Template types', 'editorialorbit' ) }
				>
					<Tab id="campaign">
						{ __( 'Campaign templates', 'editorialorbit' ) }
					</Tab>
					<Tab id="task">
						{ __( 'Task templates', 'editorialorbit' ) }
					</Tab>
				</TabList>
				{ [ 'campaign', 'task' ].map( ( key ) => (
					<TabPanel key={ key } tabId={ key }>
						{ ofType.length > 0 && (
							<div className="eo-templates__toolbar">
								<Input
									variant="search"
									value={ q }
									onChange={ setQ }
									placeholder={ __(
										'Search templates',
										'editorialorbit'
									) }
									aria-label={ __(
										'Search templates',
										'editorialorbit'
									) }
									clearable
								/>
								{ owners.length > 2 && (
									<Select
										variant="compact"
										value={ owner }
										onChange={ setOwner }
										options={ owners }
										aria-label={ __(
											'Owner',
											'editorialorbit'
										) }
									/>
								) }
							</div>
						) }
						{ key === type && table() }
					</TabPanel>
				) ) }
			</Tabs>
			<TemplateEditDialog
				open={ Boolean( editing ) }
				onOpenChange={ ( next ) => ! next && setEditing( null ) }
				template={ editing?.template || null }
				type={ type }
				api={ api }
				onSaved={ ( saved, isNew ) => {
					upsert( saved );
					setEditing( null );
					toast.show( {
						variant: 'success',
						message: isNew
							? __( 'Template created', 'editorialorbit' )
							: __( 'Template saved', 'editorialorbit' ),
					} );
				} }
			/>
		</Card>
	);
}

export default TemplatesCard;
