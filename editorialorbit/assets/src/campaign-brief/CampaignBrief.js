/**
 * The campaign page's Brief tab (M1-T107, EO-BRF-008; SCR-PLAN-08 `&tab=brief`).
 *
 * - No brief: "No brief yet" with one sentence on what a brief is for, then **Write a brief**,
 *   Use a template and Upload a brief for `eorb_manage_campaigns` (R285); everyone else
 *   reads that the brief shows once it's added.
 * - From a template: the template picker (templates with target "campaign", then Standard
 *   brief), then the shared brief form (BriefEditor) with the template's sections; shown with
 *   the shared BriefView.
 * - Written: WrittenBriefDialog; shown as read-only HTML.
 * - Uploaded: a FileDrop dialog (PDF or DOCX within the site's upload size) uploads to the
 *   Media Library, then `PUT /campaigns/{id}/brief`. A PDF shows in the inline viewer
 *   (PdfViewer: page navigation, zoom, download, full screen); a DOCX as its converted
 *   read-only HTML with the original to download. A file bar names the file, its pages and
 *   size, who uploaded it and offers Replace.
 * - Edit and Replace for managers; History opens the campaign's History, where every change
 *   is recorded with the previous version (`campaign.brief_updated`).
 */
import { RawHTML, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	FileDrop,
	IconUpload,
	Menu,
	RadioGroup,
	Skeleton,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { shortDate } from '../common/dates';
import { BriefEditor } from '../task/brief/BriefEditor';
import { BriefView } from '../task/brief/BriefView';
import { campaignBriefCalls } from './api';
import {
	ACCEPT,
	campaignTemplates,
	emptyFromCampaign,
	fileMessage,
	fileProblem,
	formatSize,
	isDocx,
	isPdf,
	noBrief,
	sectionNames,
	sourceText,
} from './model';
import { PdfViewer } from './PdfViewer';
import { WrittenBriefDialog } from './WrittenBriefDialog';
import '../task/brief/brief.scss';
import './campaign-brief.scss';

/**
 * "Written brief · by Maya Chen, 12 Oct · Version 3".
 *
 * @param {Object} brief Brief.
 * @param {Object} dates Date adapter.
 * @return {string} Byline.
 */
function byline( brief, dates ) {
	const who = brief.updated_by?.name || brief.author?.name;
	const when = shortDate( dates, brief.updated_at );
	return [
		sourceText( brief ),
		who && when
			? sprintf(
					/* translators: 1: person, 2: date. */
					__( 'by %1$s, %2$s', 'editorialorbit' ),
					who,
					when
			  )
			: '',
		sprintf(
			/* translators: %d: version number. */
			__( 'Version %d', 'editorialorbit' ),
			brief.version || 1
		),
	]
		.filter( Boolean )
		.join( ' · ' );
}

/**
 * Pick a brief template (only shown when there is more than one).
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Array}    props.templates    Templates.
 * @param {Function} props.onChoose     `( template ) => void`.
 */
function TemplateDialog( { open, onOpenChange, templates, onChoose } ) {
	const [ key, setKey ] = useState( templates[ 0 ]?.key || '' );
	useEffect( () => {
		if ( open ) {
			setKey( templates[ 0 ]?.key || '' );
		}
	}, [ open, templates ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Choose a brief template', 'editorialorbit' ) }
			primaryAction={ {
				label: __( 'Continue', 'editorialorbit' ),
				onAction: () =>
					onChoose(
						templates.find( ( item ) => item.key === key ) ||
							templates[ 0 ]
					),
			} }
		>
			<RadioGroup
				label={ __( 'Template', 'editorialorbit' ) }
				variant="card"
				value={ key }
				onChange={ setKey }
				options={ templates.map( ( template ) => ( {
					value: template.key,
					label: template.name,
					description: sectionNames( template ),
				} ) ) }
			/>
		</Dialog>
	);
}

/**
 * Upload a PDF or DOCX as the brief.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {number}   props.maxSize      The site's upload size.
 * @param {Function} props.onFile       `( file, onProgress ) => Promise`.
 */
function UploadDialog( { open, onOpenChange, maxSize, onFile } ) {
	const [ item, setItem ] = useState( null );
	useEffect( () => {
		if ( open ) {
			setItem( null );
		}
	}, [ open ] );

	const send = async ( file ) => {
		const problem = fileProblem( file, maxSize );
		const row = { id: 'brief', name: file.name, size: file.size };
		if ( problem ) {
			setItem( { ...row, error: problem } );
			return;
		}
		setItem( { ...row, progress: 0 } );
		try {
			await onFile( file, ( progress ) =>
				setItem( ( current ) => ( { ...current, progress } ) )
			);
			onOpenChange( false );
		} catch ( caught ) {
			setItem( {
				...row,
				error: errorMessage( caught, fileMessage( maxSize ) ),
			} );
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Upload a brief', 'editorialorbit' ) }
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			<FileDrop
				accept={ ACCEPT }
				maxSize={ maxSize || undefined }
				onFiles={ ( files ) => files[ 0 ] && send( files[ 0 ] ) }
				items={ item ? [ item ] : [] }
				onRetry={ () => setItem( null ) }
				rules={ sprintf(
					/* translators: %s: the site's upload size. */
					__( 'PDF or DOCX, up to %s', 'editorialorbit' ),
					formatSize( maxSize )
				) }
			/>
		</Dialog>
	);
}

/**
 * The uploaded file: name, pages, size, who uploaded it, Replace.
 *
 * @param {Object}  props
 * @param {Object}  props.brief     Brief.
 * @param {number}  [props.pages]   Pages, once the viewer knows.
 * @param {Object}  props.dates     Date adapter.
 * @param {Element} [props.replace] The Replace menu.
 */
function FileBar( { brief, pages, dates, replace } ) {
	const doc = brief.document;
	const who = brief.updated_by?.name || brief.author?.name;
	const facts = [
		pages
			? sprintf(
					/* translators: %d: number of pages. */
					__( '%d pages', 'editorialorbit' ),
					pages
			  )
			: '',
		doc?.size ? formatSize( doc.size ) : '',
		who && brief.updated_at
			? sprintf(
					/* translators: 1: person, 2: date. */
					__( 'uploaded by %1$s on %2$s', 'editorialorbit' ),
					who,
					shortDate( dates, brief.updated_at )
			  )
			: '',
	].filter( Boolean );
	return (
		<div className="eo-campaign-brief__file">
			<span className="eo-campaign-brief__file-type" aria-hidden="true">
				{ isPdf( brief ) ? 'PDF' : 'DOCX' }
			</span>
			<span className="eo-campaign-brief__file-main">
				<a href={ doc?.url } download={ doc?.filename || true }>
					{ doc?.filename || doc?.title }
				</a>
				<span className="eo-campaign-brief__file-facts">
					{ facts.join( ' · ' ) }
				</span>
			</span>
			{ replace }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.campaignId      Campaign.
 * @param {Function} props.api             REST client.
 * @param {Object}   props.boot            Boot data.
 * @param {Object}   [props.uploads]       `{max_size, can_upload}`.
 * @param {Function} [props.onOpenHistory] Opens the campaign's History.
 * @param {Function} [props.onChanged]     Called after a save.
 * @param {Object}   [props.calls]         Calls (replaceable in tests).
 * @param {Object}   [props.start]         From the campaign payload (R565): `{hasBrief,
 *                                         templates, canEdit}`. `hasBrief: false` shows "No
 *                                         brief yet" without asking for the brief (no 404).
 * @return {Element} The tab.
 */
export function CampaignBrief( {
	campaignId,
	api,
	boot,
	uploads = {},
	onOpenHistory,
	onChanged,
	calls: callsProp,
	start,
} ) {
	const calls = useMemo(
		() => callsProp || campaignBriefCalls( api, boot ),
		[ callsProp, api, boot ]
	);
	const toast = useToast();
	const dates = useDateAdapter();
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ templates, setTemplates ] = useState( null );
	const [ dialog, setDialog ] = useState( null );
	const [ template, setTemplate ] = useState( null );
	const [ pages, setPages ] = useState( 0 );
	const maxSize = Number( uploads?.max_size ) || 0;

	useEffect( () => {
		const controller =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		const known = emptyFromCampaign( start );
		if ( known ) {
			setTemplates( known.templates );
			setState( { status: 'empty', canEdit: known.canEdit } );
			return undefined;
		}
		setState( { status: 'loading' } );
		calls.get( campaignId, controller?.signal ).then(
			( brief ) => setState( { status: 'ready', brief } ),
			( error ) => {
				if ( error?.name === 'AbortError' ) {
					return;
				}
				const empty = noBrief( error );
				if ( empty ) {
					// Already the campaign choices, in order (CampaignBriefService::templates()).
					setTemplates( empty.templates );
					setState( { status: 'empty', canEdit: empty.canEdit } );
					return;
				}
				setState( {
					status: 'error',
					message: errorMessage(
						error,
						__(
							'Couldn’t load the brief. Check your connection and try again.',
							'editorialorbit'
						)
					),
				} );
			}
		);
		return () => controller?.abort();
		// `start` is read once per campaign: after a save the tab keeps its own state.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ calls, campaignId ] );

	const brief = state.status === 'ready' ? state.brief : null;
	const canEdit = brief
		? Boolean( brief.can_edit )
		: Boolean( state.canEdit );
	const canUpload = canEdit && Boolean( uploads?.can_upload );

	const saved = ( next, message ) => {
		setState( { status: 'ready', brief: next } );
		setPages( 0 );
		toast.show( { variant: 'success', message } );
		onChanged?.( next );
	};

	// The template list comes with "no brief yet"; once there is a brief it is read on demand.
	const loadTemplates = async () => {
		if ( templates ) {
			return templates;
		}
		const list = campaignTemplates( await api( '/brief-templates' ) );
		setTemplates( list );
		return list;
	};

	const chooseTemplate = async () => {
		try {
			const list = await loadTemplates();
			if ( list.length === 1 ) {
				setTemplate( list[ 0 ] );
				setDialog( 'form' );
				return;
			}
			setDialog( 'template' );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t load the brief templates.', 'editorialorbit' )
				),
			} );
		}
	};

	const editBrief = () => {
		if ( brief?.source === 'template' ) {
			setTemplate( brief.template );
			setDialog( 'form' );
		} else if ( brief?.source === 'written' ) {
			setDialog( 'write' );
		}
	};

	const upload = async ( file, onProgress ) => {
		const media = await calls.upload( file, onProgress );
		const next = await calls.save( campaignId, {
			kind: 'document',
			document_attachment_id: media.id,
		} );
		saved( next, __( 'Brief uploaded', 'editorialorbit' ) );
	};

	const choices = [
		canUpload && {
			id: 'upload',
			label: __( 'Upload a document', 'editorialorbit' ),
			description: __( 'PDF or DOCX', 'editorialorbit' ),
			onSelect: () => setDialog( 'upload' ),
		},
		{
			id: 'template',
			label: __( 'From a template', 'editorialorbit' ),
			onSelect: chooseTemplate,
		},
		{
			id: 'write',
			label: __( 'Write a brief', 'editorialorbit' ),
			onSelect: () => setDialog( 'write' ),
		},
	].filter( Boolean );

	const replaceMenu = canEdit ? (
		<Menu
			placement="bottom-end"
			trigger={
				<Button variant="secondary" size="sm">
					{ __( 'Replace', 'editorialorbit' ) }
				</Button>
			}
			items={ choices }
		/>
	) : null;

	const dialogs = (
		<>
			{ templates && templates.length > 1 && (
				<TemplateDialog
					open={ dialog === 'template' }
					onOpenChange={ ( open ) => ! open && setDialog( null ) }
					templates={ templates }
					onChoose={ ( chosen ) => {
						setTemplate( chosen );
						// Open the form once the picker has closed.
						window.setTimeout( () => setDialog( 'form' ), 0 );
					} }
				/>
			) }
			{ template && (
				<BriefEditor
					key={ `${ template.key }-${ brief?.version || 0 }` }
					open={ dialog === 'form' }
					onOpenChange={ ( open ) => ! open && setDialog( null ) }
					taskId={ campaignId }
					template={ template }
					brief={
						brief?.source === 'template' &&
						brief.template?.key === template.key
							? brief
							: undefined
					}
					calls={ {
						save: ( id, payload ) =>
							calls.save( id, {
								kind: 'structured',
								template_key: template.key,
								...payload,
							} ),
					} }
					onSaved={ ( next ) => {
						setState( { status: 'ready', brief: next } );
						onChanged?.( next );
					} }
				/>
			) }
			<WrittenBriefDialog
				open={ dialog === 'write' }
				onOpenChange={ ( open ) => ! open && setDialog( null ) }
				html={
					brief?.source === 'written' ? brief.document_html || '' : ''
				}
				onSave={ async ( html ) => {
					const next = await calls.save( campaignId, {
						kind: 'document',
						document_html: html,
					} );
					saved( next, __( 'Brief saved', 'editorialorbit' ) );
				} }
			/>
			{ canUpload && (
				<UploadDialog
					open={ dialog === 'upload' }
					onOpenChange={ ( open ) => ! open && setDialog( null ) }
					maxSize={ maxSize }
					onFile={ upload }
				/>
			) }
		</>
	);

	if ( state.status === 'loading' ) {
		return (
			<Skeleton
				lines={ 6 }
				label={ __( 'Loading the brief', 'editorialorbit' ) }
			/>
		);
	}

	if ( state.status === 'error' ) {
		return <Banner kind="error">{ state.message }</Banner>;
	}

	if ( state.status === 'empty' ) {
		// A guided start (R285): what a brief is for, one main way to begin and the others
		// as quieter choices beside it.
		const actions = canEdit ? (
			<div className="eo-campaign-brief__start">
				<Button
					variant="primary"
					onClick={ () => setDialog( 'write' ) }
				>
					{ __( 'Write a brief', 'editorialorbit' ) }
				</Button>
				<Button variant="secondary" onClick={ chooseTemplate }>
					{ __( 'Use a template', 'editorialorbit' ) }
				</Button>
				{ canUpload && (
					<Button
						variant="tertiary"
						icon={ IconUpload }
						onClick={ () => setDialog( 'upload' ) }
					>
						{ __( 'Upload a brief', 'editorialorbit' ) }
					</Button>
				) }
			</div>
		) : undefined;
		return (
			<div className="eo-campaign-brief eo-campaign-brief--empty">
				<EmptyState
					size="page"
					title={ __( 'No brief yet', 'editorialorbit' ) }
					message={
						canEdit
							? __(
									'A brief says what this campaign is for, who it’s for and what a good result looks like, so everyone writes to the same plan.',
									'editorialorbit'
							  )
							: __(
									'The brief shows here once someone who leads the campaign adds it.',
									'editorialorbit'
							  )
					}
					action={ actions }
				/>
				{ dialogs }
			</div>
		);
	}

	let body;
	if ( brief.source === 'template' ) {
		body = <BriefView brief={ brief } />;
	} else if ( brief.source === 'written' ) {
		body = (
			<RawHTML className="eo-campaign-brief__prose">
				{ brief.document_html || '' }
			</RawHTML>
		);
	} else if ( ! brief.document ) {
		body = (
			<p className="eo-campaign-brief__note">
				{ __(
					'The uploaded file was deleted from the Media Library.',
					'editorialorbit'
				) }
			</p>
		);
	} else if ( isPdf( brief ) ) {
		body = (
			<PdfViewer
				url={ brief.document.url }
				filename={ brief.document.filename }
				onPages={ setPages }
			/>
		);
	} else if ( isDocx( brief ) && brief.document_html ) {
		body = (
			<RawHTML className="eo-campaign-brief__prose eo-campaign-brief__docx">
				{ brief.document_html }
			</RawHTML>
		);
	} else {
		body = (
			<p className="eo-campaign-brief__note">
				{ brief.document_note ||
					__(
						'This document can’t be shown here. Download it to read it.',
						'editorialorbit'
					) }
			</p>
		);
	}

	return (
		<div className="eo-campaign-brief">
			{ brief.source === 'upload' && brief.document ? (
				<FileBar
					brief={ brief }
					pages={ pages }
					dates={ dates }
					replace={ replaceMenu }
				/>
			) : (
				<div className="eo-campaign-brief__head">
					<p className="eo-campaign-brief__byline">
						{ byline( brief, dates ) }
					</p>
					<div className="eo-campaign-brief__actions">
						{ canEdit && brief.source !== 'upload' && (
							<Button
								variant="secondary"
								size="sm"
								onClick={ editBrief }
							>
								{ __( 'Edit brief', 'editorialorbit' ) }
							</Button>
						) }
						{ replaceMenu }
					</div>
				</div>
			) }
			<div className="eo-campaign-brief__body">{ body }</div>
			{ onOpenHistory && (
				<p className="eo-campaign-brief__history">
					<Button variant="link" onClick={ onOpenHistory }>
						{ __( 'Brief history', 'editorialorbit' ) }
					</Button>
				</p>
			) }
			{ dialogs }
		</div>
	);
}

export default CampaignBrief;
