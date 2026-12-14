/**
 * The global "+ New" button (M1-T64; SCR-CORE-04): mounts NewButton into the admin bar node
 * Core/Admin/NewButtonItem prints (`#eo-new-button`, data in `data-eo-new`). The link PHP
 * prints stays as the no-JavaScript fallback and is hidden once the menu is ready.
 */
import { __ } from '@wordpress/i18n';
import { IconChevronDown, IconPlus, iconDefaults } from '@editorialorbit/ui';
import { mount } from '@editorialorbit/ui/wp';
import { NewButton } from '../common/components/NewButton';
import { ShortcutsDialog } from '../common/components/ShortcutsDialog';
import { SearchPalette } from '../common/components/SearchPalette';
import './new-button.scss';

const node = document.getElementById( 'eo-new-button' );

if ( node ) {
	let data = {};
	try {
		data = JSON.parse( node.dataset.eoNew || '{}' );
	} catch {
		data = {};
	}

	const trigger = (
		<button type="button" className="eo-new-button__trigger">
			<IconPlus
				{ ...iconDefaults }
				aria-hidden="true"
				className="eo-new-button__plus"
			/>
			<span>{ __( 'New', 'editorialorbit' ) }</span>
			<IconChevronDown
				{ ...iconDefaults }
				aria-hidden="true"
				className="eo-new-button__chevron"
			/>
		</button>
	);

	mount(
		node,
		<>
			<NewButton
				can={ data.can || {} }
				urls={ data.urls || {} }
				trigger={ trigger }
			/>
			{ /* Ctrl/⌘ K searches, on EditorialOrbit screens only (R560). */ }
			<SearchPalette
				enabled={ document.body.classList.contains(
					'editorialorbit-screen'
				) }
				newTask={ data.can?.create_tasks ? data.urls?.task || '' : '' }
			/>
			{ /* `?` lists the shortcuts, on EditorialOrbit screens only (R286). */ }
			<ShortcutsDialog
				enabled={
					data.shortcuts !== false &&
					document.body.classList.contains( 'editorialorbit-screen' )
				}
			/>
		</>,
		// Single-key shortcuts off in the profile: `N` does nothing (WCAG 2.1.4).
		{ shortcutsEnabled: data.shortcuts !== false }
	);
	node.closest( 'li' )?.classList.add( 'eo-new--ready' );
}
