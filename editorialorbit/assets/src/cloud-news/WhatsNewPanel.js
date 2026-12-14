/**
 * The What's new panel (SCR-CLD-07): a Drawer opened from the admin bar button, newest first,
 * each item with its level, date, title, body (escaped on the server) and Dismiss.
 */
import { RawHTML, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Button, Drawer, EmptyState } from '@editorialorbit/ui';
import { buttonLabel, levelLabel, shortDate, without } from './model';

const NODE = 'wp-admin-bar-eo-whats-new';

/**
 * Keep the admin bar button's count and name in step.
 *
 * @param {number}  count Items left.
 * @param {boolean} open  Panel open.
 */
function syncButton( count, open ) {
	const item = document.getElementById( NODE );
	const link = item?.querySelector( '.ab-item' );
	if ( ! link ) {
		return;
	}
	link.setAttribute( 'aria-label', buttonLabel( count ) );
	link.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	link.setAttribute( 'aria-haspopup', 'dialog' );
	const badge = item.querySelector( '.eo-whats-new__count' );
	if ( badge && ! count ) {
		badge.remove();
		item.classList.remove( 'eo-has-unread' );
	} else if ( badge ) {
		badge.textContent = count > 9 ? '9+' : String( count );
	}
}

/**
 * @param {Object}   props
 * @param {Array}    props.initialItems Items from the page.
 * @param {boolean}  props.connected    Connected to the cloud.
 * @param {boolean}  props.canManage    Administrator.
 * @param {Function} props.onDismiss    `( id ) => Promise`.
 */
export function WhatsNewPanel( {
	initialItems,
	connected,
	canManage,
	onDismiss,
} ) {
	const [ items, setItems ] = useState( initialItems );
	const [ open, setOpen ] = useState( false );

	useEffect( () => {
		const link = document
			.getElementById( NODE )
			?.querySelector( '.ab-item' );
		if ( ! link ) {
			return undefined;
		}
		const onClick = ( event ) => {
			event.preventDefault();
			setOpen( true );
		};
		link.addEventListener( 'click', onClick );
		return () => link.removeEventListener( 'click', onClick );
	}, [] );

	useEffect( () => syncButton( items.length, open ), [ items.length, open ] );

	const dismiss = ( id ) => {
		setItems( ( current ) => without( current, id ) );
		onDismiss( id ).catch( () => {} );
	};

	return (
		<Drawer
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'What’s new', 'editorialorbit' ) }
			size="sm"
			className="eo-whats-new-panel"
		>
			{ items.length === 0 ? (
				<EmptyState
					size="inline"
					kind="done"
					message={ __( 'Nothing new.', 'editorialorbit' ) }
				/>
			) : (
				<ul className="eo-whats-new-panel__list">
					{ items.map( ( item ) => (
						<li
							key={ item.id }
							className="eo-whats-new-panel__item"
							data-level={ item.level }
						>
							<p className="eo-whats-new-panel__meta">
								<Badge
									variant="result"
									tone={
										item.level === 'important'
											? 'warn'
											: 'accent'
									}
									size="sm"
								>
									{ levelLabel( item.level ) }
								</Badge>
								{ shortDate( item.date ) && (
									<span>{ shortDate( item.date ) }</span>
								) }
							</p>
							<h3 className="eo-whats-new-panel__title">
								{ item.title }
							</h3>
							<RawHTML className="eo-whats-new-panel__body">
								{ item.body_html }
							</RawHTML>
							<div className="eo-whats-new-panel__actions">
								{ item.url && (
									<a
										href={ item.url }
										target="_blank"
										rel="noopener noreferrer"
									>
										{ __( 'Read more', 'editorialorbit' ) }
										<span className="screen-reader-text">
											{ __(
												'(opens in a new tab)',
												'editorialorbit'
											) }
										</span>
									</a>
								) }
								<Button
									variant="tertiary"
									size="sm"
									onClick={ () => dismiss( item.id ) }
									aria-label={ sprintf(
										/* translators: %s: announcement title. */
										__( 'Dismiss %s', 'editorialorbit' ),
										item.title
									) }
								>
									{ __( 'Dismiss', 'editorialorbit' ) }
								</Button>
							</div>
						</li>
					) ) }
				</ul>
			) }
			{ ! connected && canManage && (
				<p className="eo-whats-new-panel__foot">
					{ __(
						'Connect EditorialOrbit Cloud in Settings to get news and update notes here.',
						'editorialorbit'
					) }
				</p>
			) }
		</Drawer>
	);
}
