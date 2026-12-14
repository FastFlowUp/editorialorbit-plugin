/**
 * The Files panel (M1-T75, EO-PLAN-035, SCR-WF-02; on a campaign M1-T105, EO-PLAN-028,
 * SCR-PLAN-08): files on the task or campaign and Media Library items linked to it, each with a thumbnail or type tag, name, size, who added it and when, and the
 * expiry chip with the Library's expiry dates (EO-LIB-010). Drop files or browse to upload them (they become
 * Media Library items, checked against the site's upload size first and its allowed types on
 * the server); **Add from Media Library** links existing items. Removing a file only unlinks
 * it: it stays in the Media Library.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	FileDrop,
	IconButton,
	IconMore,
	List,
	ListItem,
	Menu,
	Skeleton,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { chooseFromLibrary, filesCalls, hasMediaFrame } from './api';
import {
	expiryChip,
	fileDetails,
	fileTag,
	hasImageThumb,
	mergeAttachments,
	uploadErrorMessage,
} from './model';
import './files.scss';
import { FileTypeTile } from '../../library/FileTypeTile';

let nextUploadId = 0;

/**
 * The words that name the object.
 *
 * @param {string} objectType `task` or `campaign`.
 * @return {Object} Words.
 */
function wordsFor( objectType ) {
	if ( objectType === 'campaign' ) {
		return {
			intro: __(
				'Files on this campaign and items linked from the Media Library.',
				'editorialorbit'
			),
			list: __( 'Files on this campaign', 'editorialorbit' ),
			empty: __( 'No files on this campaign.', 'editorialorbit' ),
			remove: __( 'Remove from campaign', 'editorialorbit' ),
			removed: __(
				'Removed from the campaign. It’s still in the Media Library.',
				'editorialorbit'
			),
			frame: __( 'Add to campaign', 'editorialorbit' ),
		};
	}
	return {
		intro: __(
			'Files on this task and items linked from the Media Library.',
			'editorialorbit'
		),
		list: __( 'Files on this task', 'editorialorbit' ),
		empty: __( 'No files on this task yet.', 'editorialorbit' ),
		remove: __( 'Remove from task', 'editorialorbit' ),
		removed: __(
			'Removed from the task. It’s still in the Media Library.',
			'editorialorbit'
		),
		frame: __( 'Add to task', 'editorialorbit' ),
	};
}

/**
 * The row's thumbnail or type tag.
 *
 * @param {Object} props
 * @param {Object} props.item Attachment.
 */
function FileIcon( { item } ) {
	if ( hasImageThumb( item ) ) {
		return (
			<img
				className="eo-task-files__thumb"
				src={ item.thumb }
				alt=""
				width={ 40 }
				height={ 40 }
				loading="lazy"
			/>
		);
	}
	// A pastel tile for the kind of file, with its extension under it (R872).
	return (
		<span className="eo-task-files__tag" aria-hidden="true">
			<FileTypeTile mime={ item.mime } name={ item.url || item.title } />
			<span className="eo-task-files__ext">{ fileTag( item ) }</span>
		</span>
	);
}

/**
 * @param {Object}   props
 * @param {number}   [props.taskId]     Task ID (same as `objectId` for a task).
 * @param {Object}   [props.task]       Task (for `can.edit`).
 * @param {Object}   props.boot         Boot data (`task.uploads`, `restRoot`, `restNonce`).
 * @param {Function} props.api          Fetcher from createApi().
 * @param {string}   [props.objectType] `task` (default) or `campaign`.
 * @param {number}   [props.objectId]   Task or campaign ID.
 * @param {boolean}  [props.canEdit]    May add and remove files (default `task.can.edit`).
 * @param {Object}   [props.uploads]    `{max_size, can_upload}` (default `boot.task.uploads`).
 */
export function FilesPanel( {
	taskId,
	task,
	boot,
	api,
	objectType = 'task',
	objectId,
	canEdit: canEditProp,
	uploads: uploadsProp,
} ) {
	const ownerId = objectId ?? taskId;
	const calls = useMemo(
		() => filesCalls( api, boot, objectType ),
		[ api, boot, objectType ]
	);
	const words = useMemo( () => wordsFor( objectType ), [ objectType ] );
	const toast = useToast();
	const dates = useDateAdapter();
	const uploads = uploadsProp || boot?.task?.uploads || {};
	const canEdit = Boolean( canEditProp ?? task?.can?.edit );
	const canUpload = canEdit && Boolean( uploads.can_upload );
	const maxSize = Number( uploads.max_size ) || undefined;

	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
		error: null,
	} );
	const [ pending, setPending ] = useState( [] );
	const files = useRef( new Map() );
	const controllers = useRef( new Map() );

	const load = useCallback( async () => {
		setState( ( previous ) => ( { ...previous, status: 'loading' } ) );
		try {
			const items = await calls.list( ownerId );
			setState( {
				status: 'ready',
				items: Array.isArray( items ) ? items : [],
				error: null,
			} );
		} catch ( error ) {
			setState( ( previous ) => ( {
				...previous,
				status: 'error',
				error,
			} ) );
		}
	}, [ calls, ownerId ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// Stop uploads still running when the panel goes away.
	useEffect( () => {
		const running = controllers.current;
		return () => running.forEach( ( controller ) => controller.abort() );
	}, [] );

	const patchPending = ( id, patch ) =>
		setPending( ( list ) =>
			list.map( ( row ) =>
				row.id === id ? { ...row, ...patch } : row
			)
		);

	const send = async ( id ) => {
		const file = files.current.get( id );
		if ( ! file ) {
			return;
		}
		const controller = new window.AbortController();
		controllers.current.set( id, controller );
		patchPending( id, { progress: 0, error: undefined } );
		try {
			const added = await calls.upload(
				ownerId,
				file,
				( progress ) => patchPending( id, { progress } ),
				controller.signal
			);
			files.current.delete( id );
			setPending( ( list ) => list.filter( ( row ) => row.id !== id ) );
			setState( ( previous ) => ( {
				...previous,
				items: mergeAttachments( previous.items, added ),
			} ) );
		} catch ( error ) {
			if ( error?.code === 'eorb_upload_aborted' ) {
				return;
			}
			patchPending( id, {
				progress: undefined,
				error: uploadErrorMessage( error ),
			} );
		} finally {
			controllers.current.delete( id );
		}
	};

	const onFiles = ( list ) => {
		const rows = list.map( ( file ) => {
			nextUploadId += 1;
			const id = `upload-${ nextUploadId }`;
			files.current.set( id, file );
			return { id, name: file.name, size: file.size, progress: 0 };
		} );
		setPending( ( previous ) => [ ...previous, ...rows ] );
		rows.forEach( ( row ) => send( row.id ) );
	};

	const dropPending = ( id ) => {
		controllers.current.get( id )?.abort();
		files.current.delete( id );
		setPending( ( list ) => list.filter( ( row ) => row.id !== id ) );
	};

	const addFromLibrary = () =>
		chooseFromLibrary(
			( ids ) => attachExisting( ids ),
			window,
			words.frame
		);

	const attachExisting = async ( ids ) => {
		try {
			const added = await calls.attach( ownerId, ids );
			setState( ( previous ) => ( {
				...previous,
				items: mergeAttachments( previous.items, added ),
			} ) );
			toast.show( {
				variant: 'success',
				message:
					ids.length === 1
						? __( 'File added', 'editorialorbit' )
						: sprintf(
								/* translators: %d: number of files. */
								__( '%d files added', 'editorialorbit' ),
								ids.length
						  ),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t add the files.', 'editorialorbit' )
				),
			} );
		}
	};

	const remove = async ( item ) => {
		try {
			await calls.remove( ownerId, item.id );
			setState( ( previous ) => ( {
				...previous,
				items: previous.items.filter( ( row ) => row.id !== item.id ),
			} ) );
			toast.show( {
				variant: 'success',
				message: words.removed,
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t remove the file.', 'editorialorbit' )
				),
			} );
		}
	};

	return (
		<div className="eo-task-files">
			<p className="eo-task-files__intro">{ words.intro }</p>

			{ state.status === 'loading' && ! state.items.length && (
				<div className="eo-task-files__loading" aria-busy="true">
					{ [ 0, 1 ].map( ( row ) => (
						<div className="eo-task-files__skeleton" key={ row }>
							<Skeleton width={ 40 } height={ 40 } />
							<Skeleton width={ `${ 70 - row * 15 }%` } />
						</div>
					) ) }
				</div>
			) }

			{ state.status === 'error' && (
				<Banner
					kind="error"
					actions={
						<Button size="sm" variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ errorMessage(
						state.error,
						__( 'Couldn’t load the files.', 'editorialorbit' )
					) }
				</Banner>
			) }

			{ state.items.length > 0 && (
				<List
					variant="flush"
					className="eo-task-files__list"
					label={ words.list }
				>
					{ state.items.map( ( item ) => {
						const expiry = expiryChip( item, dates );
						return (
							<ListItem
								key={ item.id }
								data-attachment-row={ item.id }
								leading={ <FileIcon item={ item } /> }
								title={
									<a
										className="eo-task-files__name"
										href={ item.url }
										target="_blank"
										rel="noreferrer"
									>
										{ item.title ||
											__(
												'Untitled file',
												'editorialorbit'
											) }
									</a>
								}
								secondary={ fileDetails( item, dates ) }
								meta={
									expiry ? (
										<Badge
											variant="result"
											tone={ expiry.tone }
											size="sm"
										>
											{ expiry.text }
										</Badge>
									) : undefined
								}
								actions={
									<Menu
										placement="bottom-end"
										trigger={
											<IconButton
												icon={ IconMore }
												size="sm"
												label={ sprintf(
													/* translators: %s: file name. */
													__(
														'Actions for %s',
														'editorialorbit'
													),
													item.title
												) }
											/>
										}
										items={ [
											{
												id: 'open',
												label: __(
													'Open file',
													'editorialorbit'
												),
												href: item.url,
											},
											...( canEdit
												? [
														{
															id: 'remove',
															label: words.remove,
															tone: 'danger',
															onSelect: () =>
																remove( item ),
														},
												  ]
												: [] ),
										] }
									/>
								}
							/>
						);
					} ) }
				</List>
			) }

			{ state.status === 'ready' &&
				! state.items.length &&
				! canUpload && (
					<p className="eo-task-files__empty">{ words.empty }</p>
				) }

			{ canUpload && (
				<FileDrop
					multiple
					maxSize={ maxSize }
					onFiles={ onFiles }
					items={ pending }
					onRetry={ send }
					onRemove={ dropPending }
					className="eo-task-files__drop"
				/>
			) }

			{ canUpload && hasMediaFrame() && (
				<Button
					variant="secondary"
					size="sm"
					className="eo-task-files__library"
					onClick={ addFromLibrary }
				>
					{ __( 'Add from Media Library', 'editorialorbit' ) }
				</Button>
			) }
		</div>
	);
}

export default FilesPanel;
