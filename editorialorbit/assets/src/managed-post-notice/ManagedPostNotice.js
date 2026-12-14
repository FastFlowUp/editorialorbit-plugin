/**
 * The "Managed in EditorialOrbit" notice (SCR-WF-08, EO-WF-030): shown on `post.php` for a
 * post the EditorialOrbit editor writes, instead of the block editor or the Classic Editor.
 * The post's text sits behind it, dimmed and `inert`; the notice is a `dialog` with focus on
 * **Open in EditorialOrbit**.
 *
 * Data (`ManagedPostNotice::data()` in PHP): `{postTitle, postExcerpt, postsUrl, taskMissing,
 * taskUrl, summary, canDetach, detachUrl, taskId}`. `summary` is null when the person can't
 * view the task. When `onDetach` is given (index.js, M1-T90), **Edit in WordPress instead…**
 * calls it to open SCR-WF-07 in place; otherwise the link opens `detachUrl`.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef } from '@wordpress/element';
import {
	Avatar,
	Button,
	DescriptionList,
	StatusPill,
	statusSlugs,
} from '@editorialorbit/ui';

/**
 * The rows of the task summary.
 *
 * @param {Object|null} summary Task summary.
 * @return {Array<{term: string, value: *}>} DescriptionList items (empty without a summary).
 */
export function summaryRows( summary ) {
	if ( ! summary ) {
		return [];
	}

	const rows = [
		{
			term: __( 'Task', 'editorialorbit' ),
			value: [ summary.ref, summary.title ]
				.filter( Boolean )
				.join( ' · ' ),
		},
	];

	if ( summary.campaign ) {
		rows.push( {
			term: __( 'Campaign', 'editorialorbit' ),
			value: summary.campaign,
		} );
	}

	const custom = ! ( statusSlugs || [] ).includes( summary.status );
	rows.push( {
		term: __( 'Step', 'editorialorbit' ),
		value: (
			<span className="eo-managed-post__step">
				<StatusPill
					status={ summary.status || 'draft' }
					label={ custom ? summary.statusLabel : undefined }
					size="sm"
				/>
				{ summary.step && <span>{ summary.step }</span> }
				{ ( summary.people || [] ).map( ( person ) => (
					<span className="eo-managed-post__person" key={ person.id }>
						<Avatar
							name={ person.name }
							id={ person.id }
							src={ person.avatar || undefined }
							size="sm"
							decorative
						/>
						{ person.name }
					</span>
				) ) }
			</span>
		),
	} );

	if ( summary.sites > 0 ) {
		rows.push( {
			term: __( 'Sites', 'editorialorbit' ),
			value: sprintf(
				/* translators: %d: number of sites. */
				_n(
					'Publishes to %d site',
					'Publishes to %d sites',
					summary.sites,
					'editorialorbit'
				),
				summary.sites
			),
		} );
	}

	return rows;
}

/**
 * The notice's explanation.
 *
 * @param {Object} data Notice data.
 * @return {string} Text.
 */
export function noticeText( data ) {
	if ( data.taskMissing ) {
		return __(
			"This post is edited in EditorialOrbit, but this post's task was deleted.",
			'editorialorbit'
		);
	}
	return __(
		"This post is edited in EditorialOrbit. It's written and approved there, then sent here. Changes made in WordPress's editor would be overwritten, so it's locked.",
		'editorialorbit'
	);
}

/**
 * The notice.
 *
 * @param {Object}    props
 * @param {Object}    props.data     Notice data from the server.
 * @param {Function=} props.onDetach Opens "Edit in WordPress instead" (M1-T90).
 * @return {Element} Notice.
 */
export function ManagedPostNotice( { data, onDetach } ) {
	const first = useRef( null );
	const rows = summaryRows( data.summary );
	const canOpen = Boolean( data.taskUrl );
	const showDetach =
		data.canDetach && ( Boolean( onDetach ) || Boolean( data.detachUrl ) );

	useEffect( () => {
		first.current?.querySelector?.( 'a, button' )?.focus();
	}, [] );

	return (
		<>
			<div className="eo-managed-post__paper" inert="" aria-hidden="true">
				<p className="eo-managed-post__paper-title">
					{ data.postTitle }
				</p>
				<p className="eo-managed-post__paper-text">
					{ data.postExcerpt }
				</p>
			</div>
			<div
				className="eo-managed-post__dialog"
				role="dialog"
				aria-labelledby="eo-managed-post-title"
				aria-describedby="eo-managed-post-text"
			>
				<span className="eo-managed-post__mark" aria-hidden="true" />
				<h1
					id="eo-managed-post-title"
					className="eo-managed-post__title"
				>
					{ __( 'Managed in EditorialOrbit', 'editorialorbit' ) }
				</h1>
				<p id="eo-managed-post-text" className="eo-managed-post__text">
					{ noticeText( data ) }
				</p>
				{ rows.length > 0 && (
					<DescriptionList
						termWidth={ 96 }
						items={ rows }
						className="eo-managed-post__summary"
					/>
				) }
				<div className="eo-managed-post__actions">
					<span className="eo-managed-post__buttons" ref={ first }>
						{ canOpen && (
							<Button
								variant="primary"
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								render={ <a href={ data.taskUrl } /> }
							>
								{ __(
									'Open in EditorialOrbit',
									'editorialorbit'
								) }
							</Button>
						) }
						<Button
							variant={ canOpen ? 'tertiary' : 'secondary' }
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
							render={ <a href={ data.postsUrl } /> }
						>
							{ __( 'Back to posts', 'editorialorbit' ) }
						</Button>
					</span>
					{ showDetach && (
						<a
							className="eo-managed-post__detach"
							href={ data.detachUrl || '#' }
							onClick={ ( event ) => {
								if ( onDetach ) {
									event.preventDefault();
									onDetach( data );
								}
							} }
						>
							{ __(
								'Edit in WordPress instead…',
								'editorialorbit'
							) }
						</a>
					) }
				</div>
			</div>
		</>
	);
}

export default ManagedPostNotice;
