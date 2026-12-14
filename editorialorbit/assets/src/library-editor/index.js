/**
 * Expired Library files in the block editor (EO-LIB-005 AC3, EO-LIB-010, TC-LIB-005e).
 * Enqueued by `LibraryServiceProvider::enqueue_block_editor()` for people who can upload files.
 *
 * Image, Cover and Media & Text blocks read their file's `eorb_expiry` from `/wp/v2/media`
 * (core-data's `getMedia`). An expired file gets a red "Expired" badge above the block, and
 * picking one shows the warning "This asset's license expired on 30 Nov 2026". The file
 * still goes in and the front end serves it unchanged (LIB rule 6); the "No expired assets"
 * checklist rule is what can block approval.
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { attachmentExpiry, expiredWarning } from '../common/expiry';
import { MEDIA_BLOCKS, blockMediaId, shouldWarn } from './model';

// Inline: the block canvas is an iframe that doesn't get admin stylesheets.
const BADGE_STYLE = {
	display: 'inline-block',
	marginBottom: '4px',
	padding: '0 8px',
	borderRadius: '999px',
	background: '#fcf0f1',
	color: '#8a2424',
	fontSize: '12px',
	fontWeight: 600,
	lineHeight: '20px',
};

function ExpiredMediaEdit( { BlockEdit, id, ...props } ) {
	const media = useSelect(
		( select ) =>
			id ? select( 'core' ).getMedia( id, { context: 'view' } ) : null,
		[ id ]
	);
	const expiry = attachmentExpiry( media );
	const firstId = useRef( id );
	const warnedId = useRef( null );
	const { createWarningNotice } = useDispatch( 'core/notices' );

	useEffect( () => {
		if (
			! shouldWarn( {
				id,
				firstId: firstId.current,
				warnedId: warnedId.current,
				expiry,
			} )
		) {
			return;
		}
		warnedId.current = id;
		createWarningNotice( expiredWarning( expiry.expiresOn ), {
			id: `eorb-expired-${ id }`,
			isDismissible: true,
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `expiry` is a new object each render.
	}, [ id, expiry?.expired, expiry?.expiresOn, createWarningNotice ] );

	return (
		<>
			{ expiry?.expired && (
				<span
					className="eo-block-expired"
					style={ BADGE_STYLE }
					title={ expiredWarning( expiry.expiresOn ) }
				>
					{ __( 'Expired', 'editorialorbit' ) }
				</span>
			) }
			<BlockEdit { ...props } />
		</>
	);
}

addFilter(
	'editor.BlockEdit',
	'editorialorbit/expired-media',
	createHigherOrderComponent(
		// Every Image, Cover and Media & Text block gets the wrapper, with or without a file
		// yet, so picking one later doesn't remount the block and is seen as a change.
		( BlockEdit ) => ( props ) =>
			MEDIA_BLOCKS.includes( props.name ) ? (
				<ExpiredMediaEdit
					{ ...props }
					BlockEdit={ BlockEdit }
					id={ blockMediaId( props.name, props.attributes ) }
				/>
			) : (
				<BlockEdit { ...props } />
			),
		'withExpiredMedia'
	)
);
