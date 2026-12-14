/**
 * **Image sizes** (SCR-IMG-01 table, SCR-IMG-02 drawer; EO-IMG-012, EO-IMG-016).
 */
import { useCallback, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	IconButton,
	IconMore,
	Menu,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import SizeDrawer from './SizeDrawer';
import { usedForText } from './utils';

/**
 * @param {Object}        props
 * @param {Array<Object>} props.presets    Sizes from `GET /images/presets`.
 * @param {Function}      props.setPresets Replace the list.
 * @param {Function}      props.api        REST client.
 */
export default function ImageSizes( { presets, setPresets, api } ) {
	const toast = useToast();
	const confirm = useConfirm();
	const addRef = useRef( null );
	const [ drawer, setDrawer ] = useState( { open: false, editing: null } );

	const reload = useCallback( async () => {
		setPresets( await api( '/images/presets' ) );
	}, [ api, setPresets ] );

	const act = useCallback(
		async ( run, message ) => {
			try {
				await run();
				toast.show( { variant: 'success', message } );
				await reload();
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( error ),
				} );
			}
		},
		[ reload, toast ]
	);

	const remove = useCallback(
		async ( preset ) => {
			const ok = await confirm( {
				title: sprintf(
					/* translators: %s: size name. */
					__( 'Delete %s?', 'editorialorbit' ),
					preset.name
				),
				description: __(
					'Its files are removed in the background. Content that used it shows the nearest larger size.',
					'editorialorbit'
				),
				confirmLabel: __( 'Delete size', 'editorialorbit' ),
				tone: 'danger',
			} );
			if ( ok ) {
				await act(
					() =>
						api( `/images/presets/${ preset.slug }`, {
							method: 'DELETE',
						} ),
					__(
						'Image size deleted. Its files are being removed.',
						'editorialorbit'
					)
				);
			}
		},
		[ act, api, confirm ]
	);

	const columns = useMemo(
		() => [
			{
				id: 'name',
				header: __( 'Name', 'editorialorbit' ),
				minWidth: 180,
				cell: ( { row } ) => (
					<span className="eo-img__size-name">
						{ row.original.name }
						{ row.original.builtin && (
							<Badge size="sm" tone="neutral">
								{ __( 'Built-in', 'editorialorbit' ) }
							</Badge>
						) }
						{ ! row.original.enabled && (
							<Badge size="sm" tone="off">
								{ __( 'Off', 'editorialorbit' ) }
							</Badge>
						) }
					</span>
				),
			},
			{
				id: 'size',
				header: __( 'Size', 'editorialorbit' ),
				minWidth: 110,
				cell: ( { row } ) =>
					`${ row.original.width } × ${ row.original.height }`,
			},
			{
				id: 'fit',
				header: __( 'Fit', 'editorialorbit' ),
				minWidth: 80,
				cell: ( { row } ) =>
					row.original.crop
						? __( 'Crop', 'editorialorbit' )
						: __( 'Fit inside', 'editorialorbit' ),
			},
			{
				id: 'used',
				header: __( 'Used for', 'editorialorbit' ),
				minWidth: 160,
				cell: ( { row } ) => usedForText( row.original.use_for ),
			},
			{
				id: 'sites',
				header: __( 'Sites', 'editorialorbit' ),
				minWidth: 150,
				cell: ( { row } ) =>
					row.original.sites?.length
						? sprintf(
								/* translators: %s: site names. */
								__( 'Used by %s', 'editorialorbit' ),
								row.original.sites.join( ', ' )
						  )
						: __( 'All sites', 'editorialorbit' ),
			},
			{
				id: 'actions',
				header: () => (
					<span className="eo-visually-hidden">
						{ __( 'Actions', 'editorialorbit' ) }
					</span>
				),
				align: 'end',
				minWidth: 56,
				cell: ( { row } ) => {
					const preset = row.original;
					const items = [
						{
							label: __( 'Edit', 'editorialorbit' ),
							onSelect: () =>
								setDrawer( { open: true, editing: preset } ),
						},
						{
							label: __(
								'Make for existing images',
								'editorialorbit'
							),
							disabled: ! preset.enabled,
							onSelect: () =>
								act(
									() =>
										api(
											`/images/presets/${ preset.slug }/generate`,
											{ method: 'POST' }
										),
									sprintf(
										/* translators: %s: size name. */
										__(
											'Making %s for existing images',
											'editorialorbit'
										),
										preset.name
									)
								),
						},
						{
							label: preset.enabled
								? __( 'Turn off', 'editorialorbit' )
								: __( 'Turn on', 'editorialorbit' ),
							onSelect: () =>
								act(
									() =>
										api(
											`/images/presets/${ preset.slug }`,
											{
												method: 'PUT',
												data: {
													enabled: ! preset.enabled,
												},
											}
										),
									preset.enabled
										? __(
												'Image size turned off',
												'editorialorbit'
										  )
										: __(
												'Image size turned on',
												'editorialorbit'
										  )
								),
						},
					];
					if ( ! preset.builtin ) {
						items.push( {
							label: __( 'Delete', 'editorialorbit' ),
							tone: 'danger',
							onSelect: () => remove( preset ),
						} );
					}
					return (
						<Menu
							placement="bottom-end"
							trigger={
								<IconButton
									icon={ IconMore }
									size="sm"
									label={ sprintf(
										/* translators: %s: size name. */
										__(
											'More actions for %s',
											'editorialorbit'
										),
										preset.name
									) }
								/>
							}
							items={ items }
						/>
					);
				},
			},
		],
		[ act, api, remove ]
	);

	return (
		<Card
			as="section"
			title={ __( 'Image sizes', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-img__card"
			actions={
				<Button
					ref={ addRef }
					variant="secondary"
					size="sm"
					onClick={ () => setDrawer( { open: true, editing: null } ) }
				>
					{ __( 'Add image size', 'editorialorbit' ) }
				</Button>
			}
		>
			<p className="eo-img__muted">
				{ __(
					'Named sizes for social images, heroes and connected sites.',
					'editorialorbit'
				) }
			</p>
			<DataTable
				caption={ __( 'Image sizes', 'editorialorbit' ) }
				columns={ columns }
				data={ presets || [] }
				getRowId={ ( row ) => row.slug }
				busy={ presets === null }
				virtualize={ false }
			/>
			<SizeDrawer
				open={ drawer.open }
				editing={ drawer.editing }
				presets={ presets || [] }
				api={ api }
				returnTo={ addRef }
				onClose={ () => setDrawer( { open: false, editing: null } ) }
				onSaved={ ( saved, added ) => {
					setDrawer( { open: false, editing: null } );
					toast.show( {
						variant: 'success',
						message: added
							? __( 'Image size added', 'editorialorbit' )
							: __( 'Image size saved', 'editorialorbit' ),
					} );
					reload();
				} }
			/>
		</Card>
	);
}
