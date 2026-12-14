/**
 * Keyboard shortcuts (ux-guidelines §11, R286): `?` on an EditorialOrbit screen opens a
 * dialog that lists the shortcuts that work there, grouped by where they work. Only
 * shortcuts the screens really handle are listed. Mounted with "+ New" on every admin
 * page; it listens only on EditorialOrbit screens and only while shortcuts are on in the
 * profile (WCAG 2.1.4).
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Dialog, Shortcut } from '@editorialorbit/ui';
import './shortcuts-dialog.scss';

/**
 * The groups and rows the dialog shows.
 *
 * @return {Array<{title: string, rows: Array<{keys: string[][], label: string}>}>} Groups.
 */
export function shortcutGroups() {
	return [
		{
			title: __( 'Everywhere', 'editorialorbit' ),
			rows: [
				{
					keys: [ [ 'N' ] ],
					label: __(
						'New task, campaign or template',
						'editorialorbit'
					),
				},
				{
					keys: [ [ 'Mod', 'K' ] ],
					label: __(
						'Search tasks, campaigns, people',
						'editorialorbit'
					),
				},
				{
					keys: [ [ 'Alt', 'Shift', 'N' ] ],
					label: __( 'Notifications', 'editorialorbit' ),
				},
				{
					keys: [ [ '?' ] ],
					label: __( 'Keyboard shortcuts', 'editorialorbit' ),
				},
				{
					keys: [ [ 'Esc' ] ],
					label: __(
						'Close a drawer, menu or dialog',
						'editorialorbit'
					),
				},
			],
		},
		{
			title: __( 'Plan', 'editorialorbit' ),
			rows: [
				{
					keys: [ [ '1' ], [ '2' ], [ '3' ], [ '4' ] ],
					label: __(
						'Calendar, Board, List, Timeline',
						'editorialorbit'
					),
				},
				{ keys: [ [ 'F' ] ], label: __( 'Filters', 'editorialorbit' ) },
				{
					keys: [ [ '/' ] ],
					label: __( 'Search tasks', 'editorialorbit' ),
				},
				{
					keys: [ [ 'T' ] ],
					label: __( 'Go to today', 'editorialorbit' ),
				},
			],
		},
		{
			title: __( 'Task page', 'editorialorbit' ),
			rows: [
				{
					keys: [ [ 'Mod', 'S' ] ],
					label: __( 'Save now', 'editorialorbit' ),
				},
			],
		},
	];
}

/**
 * Whether a key press should open the list: `?` with no Ctrl, Alt or ⌘, outside text
 * fields and outside open dialogs and menus.
 *
 * @param {KeyboardEvent} event Key event.
 * @return {boolean} True to open.
 */
export function isShortcutsKey( event ) {
	if ( event.defaultPrevented || event.repeat || event.key !== '?' ) {
		return false;
	}
	if ( event.ctrlKey || event.metaKey || event.altKey ) {
		return false;
	}
	const target = event.target;
	if ( ! target || typeof target.closest !== 'function' ) {
		return true;
	}
	return ! (
		target.isContentEditable ||
		target.closest(
			'input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="dialog"], [role="menu"], [role="listbox"], [role="combobox"]'
		)
	);
}

/**
 * @param {Object}  props
 * @param {boolean} [props.enabled] Listen for `?` (shortcuts on, on our screen).
 */
export function ShortcutsDialog( { enabled = true } ) {
	const [ open, setOpen ] = useState( false );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		const onKey = ( event ) => {
			if ( isShortcutsKey( event ) ) {
				event.preventDefault();
				setOpen( true );
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ enabled ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ setOpen }
			title={ __( 'Keyboard shortcuts', 'editorialorbit' ) }
			description={ __(
				'Single keys work when you’re not typing in a field. You can turn them off in your profile.',
				'editorialorbit'
			) }
			className="eo-shortcuts"
		>
			{ shortcutGroups().map( ( group ) => (
				<section key={ group.title } className="eo-shortcuts__group">
					<h3 className="eo-shortcuts__title">{ group.title }</h3>
					<dl className="eo-shortcuts__list">
						{ group.rows.map( ( row ) => (
							<div
								key={ row.label }
								className="eo-shortcuts__row"
							>
								<dt className="eo-shortcuts__label">
									{ row.label }
								</dt>
								<dd className="eo-shortcuts__keys">
									{ row.keys.map( ( keys ) => (
										<Shortcut
											key={ keys.join( '+' ) }
											keys={ keys }
											singleKey={ false }
										/>
									) ) }
								</dd>
							</div>
						) ) }
					</dl>
				</section>
			) ) }
		</Dialog>
	);
}
