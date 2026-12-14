/**
 * File details extras in the attachment details panel of the Media Library and every media
 * modal (SCR-LIB-03; EO-LIB-003, EO-LIB-005, EO-LIB-007, EO-LIB-009, EO-STO-005): folder,
 * labels, rights and expiry, where the file is used, Archive or Restore, and the storage line.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Badge,
	Button,
	Combobox,
	FormField,
	Input,
	Select,
	Skeleton,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage, fieldErrors } from '../common/api';
import { expiryBadge } from '../common/expiry';
import { api, folderStore, useFolders } from './store';
import { flattenTree, folderPath } from './tree';
import {
	offloadLine,
	rightsFields,
	rightsOptions,
	rightsPatch,
	usageRows,
} from './asset';

/**
 * Today as the server counted it, from the date and the server's day count, so the badge
 * agrees with the filters whatever the browser's time zone.
 *
 * @param {Object} rights `asset.rights`.
 * @return {string} `YYYY-MM-DD`.
 */
function serverToday( rights ) {
	const days = rights?.expiry?.days;
	if ( ! rights?.expires_on || typeof days !== 'number' ) {
		return new Date().toISOString().slice( 0, 10 );
	}
	return new Date(
		Date.parse( `${ rights.expires_on }T00:00:00Z` ) - days * 86400000
	)
		.toISOString()
		.slice( 0, 10 );
}

const terms = new Map();
function loadTerms( taxonomy ) {
	if ( ! terms.has( taxonomy ) ) {
		terms.set(
			taxonomy,
			apiFetch( {
				path: `/wp/v2/${ encodeURIComponent(
					taxonomy
				) }?per_page=100&orderby=name&_fields=id,name`,
			} ).catch( () => [] )
		);
	}
	return terms.get( taxonomy );
}

/**
 * One label type: tokens, or a picker when the user can edit the file.
 *
 * @param {Object}   props
 * @param {Object}   props.type     `{taxonomy, name}`.
 * @param {Array}    props.assigned Assigned terms `[{id, name}]`.
 * @param {boolean}  props.editable Can edit.
 * @param {Function} props.onSave   `( taxonomy, ids )`.
 */
function LabelField( { type, assigned, editable, onSave } ) {
	const [ options, setOptions ] = useState( [] );
	useEffect( () => {
		if ( ! editable ) {
			return;
		}
		let live = true;
		loadTerms( type.taxonomy ).then(
			( list ) =>
				live &&
				setOptions(
					( list || [] ).map( ( term ) => ( {
						value: String( term.id ),
						label: term.name,
					} ) )
				)
		);
		return () => {
			live = false;
		};
	}, [ type.taxonomy, editable ] );

	if ( ! editable ) {
		return (
			<div className="eo-mf-details__row">
				<span className="eo-mf-details__key">{ type.name }</span>
				<span className="eo-mf-details__value">
					{ assigned.length
						? assigned.map( ( term ) => (
								<Badge key={ term.id } size="sm">
									{ term.name }
								</Badge>
						  ) )
						: '—' }
				</span>
			</div>
		);
	}
	return (
		<FormField label={ type.name }>
			<Combobox
				multiple
				size="sm"
				options={ options }
				value={ assigned.map( ( term ) => String( term.id ) ) }
				onChange={ ( value ) =>
					onSave(
						type.taxonomy,
						( Array.isArray( value ) ? value : [ value ] )
							.filter( Boolean )
							.map( Number )
					)
				}
				placeholder={ __( 'Add a label', 'editorialorbit' ) }
			/>
		</FormField>
	);
}

/**
 * The panel.
 *
 * @param {Object}   props
 * @param {number}   props.id         Attachment.
 * @param {Object}   props.boot       `window.editorialOrbitMediaFolders`.
 * @param {Function} [props.onChange] Called after a change that can take the file out of a view.
 */
export function FileDetails( { id, boot, onChange } ) {
	const [ asset, setAsset ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ fields, setFields ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const { folders } = useFolders();
	const toast = useToast();

	useEffect( () => {
		let live = true;
		setAsset( null );
		setError( null );
		folderStore.load();
		api( `/assets/${ id }` ).then(
			( data ) => {
				if ( live ) {
					setAsset( data );
					setFields( rightsFields( data ) );
				}
			},
			( reason ) => live && setError( reason )
		);
		return () => {
			live = false;
		};
	}, [ id ] );

	const loaded = useMemo( () => rightsFields( asset ), [ asset ] );
	const changes = fields ? rightsPatch( loaded, fields ) : {};
	const dirty = Object.keys( changes ).length > 0;

	if ( error ) {
		// 404 for a file the module can't see (e.g. still uploading): show nothing.
		return error?.data?.status === 404 ? null : (
			<p className="eo-mf-details__error">
				{ errorMessage(
					error,
					__( 'Couldn’t load the file’s details.', 'editorialorbit' )
				) }
			</p>
		);
	}
	if ( ! asset ) {
		return (
			<div className="eo-mf-details" aria-busy="true">
				<Skeleton variant="text" />
				<Skeleton variant="text" />
			</div>
		);
	}

	const can = asset.can || {};
	const update = async (
		data,
		message = __( 'Saved', 'editorialorbit' )
	) => {
		const next = await api( `/assets/${ id }`, {
			method: 'PATCH',
			data,
		} );
		setAsset( next );
		toast.show( { variant: 'success', message } );
		return next;
	};

	const saveRights = async () => {
		setSaving( true );
		setErrors( {} );
		try {
			const next = await update( changes );
			setFields( rightsFields( next ) );
			onChange?.();
		} catch ( reason ) {
			const params = fieldErrors( reason );
			if ( params ) {
				setErrors( params );
			} else {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						reason,
						__( 'Couldn’t save the rights.', 'editorialorbit' )
					),
				} );
			}
		} finally {
			setSaving( false );
		}
	};

	const saveLabels = async ( taxonomy, ids ) => {
		try {
			await update( { labels: { [ taxonomy ]: ids } } );
		} catch ( reason ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					reason,
					__( 'Couldn’t save the labels.', 'editorialorbit' )
				),
			} );
		}
	};

	const moveTo = async ( value ) => {
		const to = parseInt( value, 10 ) || 0;
		try {
			await folderStore.move( [ id ], to );
			setAsset( {
				...asset,
				folder: to ? { id: to, path: folderPath( folders, to ) } : null,
			} );
			toast.show( {
				variant: 'success',
				message: to
					? sprintf(
							/* translators: %s: folder name. */
							__( 'Moved to %s', 'editorialorbit' ),
							folderPath( folders, to ).split( ' › ' ).pop()
					  )
					: __( 'Moved to Unfiled', 'editorialorbit' ),
			} );
			onChange?.();
		} catch ( reason ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					reason,
					__( 'Couldn’t move the file.', 'editorialorbit' )
				),
			} );
		}
	};

	const archive = async () => {
		const restoring = !! asset.archived_at;
		setBusy( true );
		try {
			await api( restoring ? '/assets/restore' : '/assets/archive', {
				method: 'POST',
				data: { ids: [ id ] },
			} );
			setAsset( {
				...asset,
				archived_at: restoring ? null : new Date().toISOString(),
			} );
			toast.show( {
				variant: 'success',
				message: restoring
					? __( 'Restored', 'editorialorbit' )
					: __( 'Archived', 'editorialorbit' ),
			} );
			onChange?.();
		} catch ( reason ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					reason,
					restoring
						? __( 'Couldn’t restore the file.', 'editorialorbit' )
						: __( 'Couldn’t archive the file.', 'editorialorbit' )
				),
			} );
		} finally {
			setBusy( false );
		}
	};

	const badge = expiryBadge(
		asset.rights?.expires_on,
		serverToday( asset.rights )
	);
	const usage = usageRows( asset );
	const storage = offloadLine( asset.offload );
	const rightsLabel =
		rightsOptions().find(
			( option ) => option.value === asset.rights?.type
		)?.label || __( 'Not set', 'editorialorbit' );
	const types = ( boot.labels || [] ).map( ( type ) => ( {
		...type,
		assigned:
			( asset.labels || [] ).find(
				( label ) => label.taxonomy === type.taxonomy
			)?.terms || [],
	} ) );
	const set = ( key ) => ( value ) =>
		setFields( { ...fields, [ key ]: value ?? '' } );

	return (
		<section
			className="eo-mf-details"
			aria-label={ __( 'File details', 'editorialorbit' ) }
		>
			<h3 className="eo-mf-details__heading">
				{ __( 'Library', 'editorialorbit' ) }
				{ asset.archived_at && (
					<Badge tone="off" size="sm">
						{ __( 'Archived', 'editorialorbit' ) }
					</Badge>
				) }
				{ asset.missing_labels && (
					<Badge tone="warn" size="sm">
						{ __( 'Missing labels', 'editorialorbit' ) }
					</Badge>
				) }
			</h3>

			{ can.manage ? (
				<FormField label={ __( 'Folder', 'editorialorbit' ) }>
					<Select
						size="sm"
						value={ String( asset.folder?.id || 0 ) }
						onChange={ moveTo }
						options={ [
							{
								value: '0',
								label: __( 'Unfiled', 'editorialorbit' ),
							},
							...flattenTree( folders ).map( ( folder ) => ( {
								value: String( folder.id ),
								label: `${ '\u00A0\u00A0'.repeat(
									folder.level - 1
								) }${ folder.name }`,
							} ) ),
						] }
					/>
				</FormField>
			) : (
				<div className="eo-mf-details__row">
					<span className="eo-mf-details__key">
						{ __( 'Folder', 'editorialorbit' ) }
					</span>
					<span className="eo-mf-details__value">
						{ asset.folder?.path ||
							__( 'Unfiled', 'editorialorbit' ) }
					</span>
				</div>
			) }

			{ types.map( ( type ) => (
				<LabelField
					key={ type.taxonomy }
					type={ type }
					assigned={ type.assigned }
					editable={ !! can.edit }
					onSave={ saveLabels }
				/>
			) ) }

			<h4 className="eo-mf-details__subheading">
				{ __( 'Rights and expiry', 'editorialorbit' ) }
				{ badge?.text && (
					<Badge
						tone={ badge.tone === 'error' ? 'error' : 'warn' }
						variant="result"
						size="sm"
					>
						{ badge.text }
					</Badge>
				) }
			</h4>
			{ can.manage ? (
				<div className="eo-mf-details__form">
					<FormField
						label={ __( 'Rights', 'editorialorbit' ) }
						error={ errors.rights_type }
					>
						<Select
							size="sm"
							value={ fields.rights_type }
							placeholder={ __( 'Not set', 'editorialorbit' ) }
							onChange={ set( 'rights_type' ) }
							options={ rightsOptions() }
						/>
					</FormField>
					<FormField
						label={ __( 'Credit', 'editorialorbit' ) }
						error={ errors.credit }
					>
						<Input
							size="sm"
							width="full"
							value={ fields.credit }
							onChange={ set( 'credit' ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Source URL', 'editorialorbit' ) }
						error={ errors.source_url }
					>
						<Input
							size="sm"
							width="full"
							type="url"
							value={ fields.source_url }
							onChange={ set( 'source_url' ) }
						/>
					</FormField>
					<FormField
						label={ __( 'License notes', 'editorialorbit' ) }
						error={ errors.license_notes }
					>
						<Textarea
							rows={ 2 }
							value={ fields.license_notes }
							onChange={ set( 'license_notes' ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Expiry date', 'editorialorbit' ) }
						error={ errors.expires_on }
					>
						<DatePicker
							size="sm"
							clearable
							value={ fields.expires_on || null }
							onChange={ ( value ) =>
								set( 'expires_on' )(
									typeof value === 'string' ? value : ''
								)
							}
						/>
					</FormField>
					<Button
						variant="secondary"
						size="sm"
						loading={ saving }
						disabled={ ! dirty }
						disabledReason={
							dirty
								? undefined
								: __( 'Nothing has changed.', 'editorialorbit' )
						}
						onClick={ saveRights }
					>
						{ __( 'Save rights', 'editorialorbit' ) }
					</Button>
				</div>
			) : (
				<dl className="eo-mf-details__list">
					<dt>{ __( 'Rights', 'editorialorbit' ) }</dt>
					<dd>{ rightsLabel }</dd>
					{ asset.rights?.credit && (
						<>
							<dt>{ __( 'Credit', 'editorialorbit' ) }</dt>
							<dd>{ asset.rights.credit }</dd>
						</>
					) }
					{ asset.rights?.source_url && (
						<>
							<dt>{ __( 'Source URL', 'editorialorbit' ) }</dt>
							<dd>
								<a
									href={ asset.rights.source_url }
									target="_blank"
									rel="noreferrer noopener"
								>
									{ asset.rights.source_url }
								</a>
							</dd>
						</>
					) }
					{ asset.rights?.notes && (
						<>
							<dt>{ __( 'License notes', 'editorialorbit' ) }</dt>
							<dd>{ asset.rights.notes }</dd>
						</>
					) }
					<dt>{ __( 'Expiry date', 'editorialorbit' ) }</dt>
					<dd>
						{ asset.rights?.expires_on ||
							__( 'No expiry', 'editorialorbit' ) }
					</dd>
				</dl>
			) }

			<h4 className="eo-mf-details__subheading">
				{ sprintf(
					/* translators: %d: number of posts using the file. */
					__( 'Where it’s used (%d)', 'editorialorbit' ),
					usage.length
				) }
			</h4>
			{ usage.length ? (
				<ul className="eo-mf-details__usage">
					{ usage.map( ( use ) => (
						<li key={ use.post_id }>
							<a href={ use.edit_url }>
								{ use.title ||
									__( '(no title)', 'editorialorbit' ) }
							</a>
							<Badge size="sm" tone="neutral">
								{ use.status_label }
							</Badge>
						</li>
					) ) }
				</ul>
			) : (
				<p className="eo-mf-details__muted">
					{ __( 'Not used in any post yet.', 'editorialorbit' ) }
				</p>
			) }

			{ storage && (
				<p
					className="eo-mf-details__storage"
					data-tone={ storage.tone }
				>
					{ storage.text }
				</p>
			) }

			{ can.archive && boot.canArchive && (
				<div className="eo-mf-details__actions">
					<Button
						variant="tertiary"
						size="sm"
						loading={ busy }
						onClick={ archive }
					>
						{ asset.archived_at
							? __( 'Restore', 'editorialorbit' )
							: __( 'Archive', 'editorialorbit' ) }
					</Button>
					{ ! asset.archived_at && usage.length > 0 && (
						<span className="eo-mf-details__muted">
							{ sprintf(
								/* translators: %d: number of posts. */
								_n(
									'Still shows in %d post after archiving.',
									'Still shows in %d posts after archiving.',
									usage.length,
									'editorialorbit'
								),
								usage.length
							) }
						</span>
					) }
				</div>
			) }
		</section>
	);
}
