/**
 * "No post yet" on the Write tab (EO-PLAN-008, TC-PLAN-008e): a task created without a
 * linked post offers "Create linked post" and "Link existing post". Loaded as the lazy
 * `task-no-post` chunk, only for tasks without a post.
 *
 * Linking uses `POST /tasks/{id}/post` `{post_id}`; the post's text then becomes the
 * editor's first version the next time the Write tab loads its content (R229, R237), so
 * the page reloads the task and the Write tab after a link. Posts are found with core's
 * `wp/v2/<rest_base>?search=&eorb_without_task=1` for the task's post type, so posts that
 * already belong to a task aren't offered (R951); one linked meanwhile answers
 * `409 eorb_post_already_linked`, shown on the dialog.
 */
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Button,
	Combobox,
	Dialog,
	FormField,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';

/** Statuses a post to link may have (never trash or auto-draft). */
export const LINKABLE_STATUSES = [
	'draft',
	'pending',
	'future',
	'private',
	'publish',
];

/**
 * The `wp/v2` root next to `editorialorbit/v1` (pretty or plain permalinks).
 *
 * @param {string} restRoot Boot `restRoot`.
 * @return {string} Root without a trailing slash.
 */
export function wpRoot( restRoot ) {
	return String( restRoot || '' )
		.replace( /\/+$/, '' )
		.replace( /editorialorbit\/v1$/, 'wp/v2' );
}

/**
 * A URL with query arguments, whether or not it has a query already (`?rest_route=`).
 *
 * @param {string}                 url  URL.
 * @param {Object<string, string>} args Arguments.
 * @return {string} URL.
 */
export function withQuery( url, args ) {
	const query = new URLSearchParams( args ).toString();
	return query ? url + ( url.includes( '?' ) ? '&' : '?' ) + query : url;
}

/**
 * Combobox options from `wp/v2` posts: "Title · Status".
 *
 * @param {Array}                  posts    `{id, title: {rendered}, status}`.
 * @param {Object<string, string>} statuses Status slug => label.
 * @return {Array<{value: string, label: string, hint?: string}>} Options.
 */
export function postOptions( posts, statuses = {} ) {
	const text = document.createElement( 'textarea' );
	return ( Array.isArray( posts ) ? posts : [] ).map( ( post ) => {
		text.innerHTML = post?.title?.rendered || '';
		return {
			value: String( post.id ),
			label:
				text.value.trim() ||
				sprintf(
					/* translators: %d: post ID. */
					__( '(no title) #%d', 'editorialorbit' ),
					post.id
				),
			hint: statuses[ post.status ] || post.status,
		};
	} );
}

/**
 * A finder of posts of one type, by title.
 *
 * @param {Object}   boot      Boot data (`restRoot`, `restNonce`).
 * @param {string}   postType  Post type slug.
 * @param {Function} [fetcher] apiFetch, replaceable in tests.
 * @return {Function} `( query, signal ) => Promise<options>`.
 */
export function postFinder( boot, postType, fetcher = apiFetch ) {
	const root = wpRoot( boot?.restRoot );
	const headers = boot?.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {};
	let base = null;
	const statusLabels = {
		draft: __( 'Draft', 'editorialorbit' ),
		pending: __( 'In review', 'editorialorbit' ),
		future: __( 'Scheduled', 'editorialorbit' ),
		private: __( 'Private', 'editorialorbit' ),
		publish: __( 'Published', 'editorialorbit' ),
	};
	return async ( query, signal ) => {
		if ( ! base ) {
			const type = await fetcher( {
				url: `${ root }/types/${ encodeURIComponent( postType ) }`,
				headers,
				signal,
			} );
			base = type?.rest_base || postType;
		}
		const posts = await fetcher( {
			url: withQuery( `${ root }/${ base }`, {
				search: String( query || '' ).trim(),
				status: LINKABLE_STATUSES.join( ',' ),
				// Posts that already belong to a task are left out (R951).
				eorb_without_task: '1',
				per_page: '20',
				_fields: 'id,title,status',
			} ),
			headers,
			signal,
		} );
		return postOptions( posts, statusLabels );
	};
}

/**
 * The card.
 *
 * @param {Object}   props
 * @param {Object}   props.task     Task without a post (`id`, `post_type`, `can.edit`).
 * @param {Object}   props.boot     Boot data.
 * @param {Function} props.api      Task page client.
 * @param {Function} props.onLinked Called with the task once it has a post.
 */
export default function NoPost( { task, boot, api, onLinked } ) {
	const [ open, setOpen ] = useState( false );
	const [ chosen, setChosen ] = useState( '' );
	const [ fieldError, setFieldError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const canEdit = !! task?.can?.edit;
	const find = useCallback(
		( query, signal ) =>
			postFinder( boot, task.post_type )( query, signal ),
		[ boot, task.post_type ]
	);

	const create = async () => {
		setBusy( true );
		setError( '' );
		try {
			onLinked(
				await api( `/tasks/${ task.id }/post`, {
					method: 'POST',
					data: { create: true },
				} )
			);
		} catch ( reason ) {
			setError(
				errorMessage(
					reason,
					__(
						'Couldn’t create the post. Try again.',
						'editorialorbit'
					)
				)
			);
		} finally {
			setBusy( false );
		}
	};

	const link = async () => {
		if ( ! chosen ) {
			setFieldError( __( 'Choose a post to link.', 'editorialorbit' ) );
			throw new Error( __( 'Choose a post to link.', 'editorialorbit' ) );
		}
		try {
			const linked = await api( `/tasks/${ task.id }/post`, {
				method: 'POST',
				data: { post_id: Number( chosen ) },
			} );
			onLinked( linked );
		} catch ( reason ) {
			throw new Error(
				reason?.code === 'eorb_post_already_linked'
					? __(
							'That post already belongs to another task. Choose another one.',
							'editorialorbit'
					  )
					: errorMessage(
							reason,
							__(
								'Couldn’t link the post. Try again.',
								'editorialorbit'
							)
					  )
			);
		}
	};

	return (
		<>
			<Banner
				kind="info"
				className="eo-write-no-post"
				title={ __( 'No post yet', 'editorialorbit' ) }
				actions={
					canEdit && (
						<>
							<Button
								variant="secondary"
								size="sm"
								loading={ busy }
								onClick={ create }
							>
								{ __( 'Create linked post', 'editorialorbit' ) }
							</Button>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => {
									setChosen( '' );
									setFieldError( '' );
									setOpen( true );
								} }
							>
								{ __( 'Link existing post', 'editorialorbit' ) }
							</Button>
						</>
					)
				}
			>
				{ error ||
					__(
						'This task isn’t linked to a post. Create one, or link a post that already exists; its text comes into the editor.',
						'editorialorbit'
					) }
			</Banner>
			{ canEdit && (
				<Dialog
					open={ open }
					onOpenChange={ setOpen }
					title={ __( 'Link existing post', 'editorialorbit' ) }
					description={ __(
						'The post’s title and text come into the editor. Published posts stay live.',
						'editorialorbit'
					) }
					size="md"
					primaryAction={ {
						label: __( 'Link post', 'editorialorbit' ),
						onAction: link,
					} }
				>
					<FormField
						label={ __( 'Post', 'editorialorbit' ) }
						required
						error={ fieldError }
					>
						<Combobox
							value={ chosen }
							onChange={ ( value ) => {
								setChosen(
									Array.isArray( value )
										? value[ 0 ] || ''
										: value || ''
								);
								setFieldError( '' );
							} }
							options={ find }
							placeholder={ __(
								'Search posts by title',
								'editorialorbit'
							) }
						/>
					</FormField>
				</Dialog>
			) }
		</>
	);
}
