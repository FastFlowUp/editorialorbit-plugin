/**
 * Manage views (SCR-PLAN-09): Name (★ when pinned) · Shows · Who sees it · row menu. Your own
 * views: Pin, Rename, Share, Duplicate, Delete. Views shared with you are read-only: Pin and
 * Duplicate. One primary: Done.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Dialog,
	EmptyState,
	IconButton,
	IconMore,
	IconStar,
	Menu,
} from '@editorialorbit/ui';
import { audienceLabel, layoutLabels } from './saved-views';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Array}    props.views        Views, in menu order.
 * @param {Array}    props.roles        Roles for "Who sees it".
 * @param {Object}   props.actions      `{pin(view, on), edit(view), duplicate(view), remove(view)}`.
 */
export function ManageViewsDialog( {
	open,
	onOpenChange,
	views = [],
	roles = [],
	actions,
} ) {
	const layouts = layoutLabels();

	const rowItems = ( view ) => {
		const items = [
			{
				id: 'pin',
				label: view.pinned
					? __( 'Unpin', 'editorialorbit' )
					: __( 'Pin to the top', 'editorialorbit' ),
				onSelect: () => actions.pin( view, ! view.pinned ),
			},
		];
		if ( view.is_owner ) {
			items.push(
				{
					id: 'rename',
					label: __( 'Rename', 'editorialorbit' ),
					onSelect: () => actions.edit( view ),
				},
				{
					id: 'share',
					label: __( 'Share', 'editorialorbit' ),
					onSelect: () => actions.edit( view ),
				}
			);
		}
		items.push( {
			id: 'duplicate',
			label: __( 'Duplicate', 'editorialorbit' ),
			onSelect: () => actions.duplicate( view ),
		} );
		if ( view.is_owner ) {
			items.push( 'separator', {
				id: 'delete',
				label: __( 'Delete', 'editorialorbit' ),
				tone: 'danger',
				onSelect: () => actions.remove( view ),
			} );
		}
		return items;
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Manage views', 'editorialorbit' ) }
			description={ __(
				'A view remembers the layout, filters and columns. Pinned views come first.',
				'editorialorbit'
			) }
			size="lg"
			className="eo-manage-views"
			cancelLabel={ __( 'Done', 'editorialorbit' ) }
		>
			{ views.length === 0 ? (
				<EmptyState
					size="inline"
					message={ __( 'No saved views yet.', 'editorialorbit' ) }
				/>
			) : (
				<div className="eo-manage-views__scroll">
					<table className="eo-manage-views__table">
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Name', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Shows', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Who sees it', 'editorialorbit' ) }
								</th>
								<th scope="col">
									<span className="screen-reader-text">
										{ __( 'Actions', 'editorialorbit' ) }
									</span>
								</th>
							</tr>
						</thead>
						<tbody>
							{ views.map( ( view ) => (
								<tr key={ view.id }>
									<th
										scope="row"
										className="eo-manage-views__name"
									>
										<button
											type="button"
											className="eo-manage-views__pin"
											aria-pressed={ !! view.pinned }
											aria-label={ sprintf(
												/* translators: %s: saved view name. */
												__(
													'Pin %s',
													'editorialorbit'
												),
												view.name
											) }
											onClick={ () =>
												actions.pin(
													view,
													! view.pinned
												)
											}
										>
											<IconStar
												size={ 16 }
												fill={
													view.pinned
														? 'currentColor'
														: 'none'
												}
												aria-hidden="true"
											/>
										</button>
										<span>{ view.name }</span>
									</th>
									<td>
										{ layouts[ view.view_type ] ||
											view.view_type }
									</td>
									<td className="eo-manage-views__audience">
										{ audienceLabel( view, roles ) }
									</td>
									<td className="eo-manage-views__actions">
										<Menu
											placement="bottom-end"
											trigger={
												<IconButton
													size="sm"
													icon={ IconMore }
													label={ sprintf(
														/* translators: %s: saved view name. */
														__(
															'Actions for %s',
															'editorialorbit'
														),
														view.name
													) }
												/>
											}
											items={ rowItems( view ) }
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
		</Dialog>
	);
}
