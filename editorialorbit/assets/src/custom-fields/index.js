/**
 * Custom fields on Settings › Fields & labels (SCR-SET-03, SCR-SET-11; EO-SET-007,
 * EO-SET-019; M1-T21, M9-T01). Loaded on the Settings screen after the free settings script; it adds the custom
 * fields to the free Fields list through `registerCustomFields()`.
 */
import FieldEditor, { proBoot } from './FieldEditor';
import RemoveField from './RemoveField';
import AdoptField from './AdoptField';
import MoveNotice from './MoveNotice';
import {
	choicesText,
	filtersText,
	placesText,
	typeLabel,
	withQuery,
} from './utils';
import './custom-fields.scss';

window.editorialOrbit?.settings?.registerCustomFields?.( {
	load: async ( api, boot ) => {
		const list = await api(
			withQuery( boot?.restRoot, '/fields', { context: 'edit' } )
		);
		return Array.isArray( list ) ? list : [];
	},
	describe: ( field ) => ( {
		name: field.label,
		helper: field.helper_text,
		type: typeLabel( field.type ),
		choices: choicesText( field.choices ),
		places: placesText( field.targets, proBoot().postTypes ),
		filters: filtersText( field.show_in_filters ),
		group: field.group_label,
		active: field.is_active !== false,
	} ),
	Editor: FieldEditor,
	Remove: RemoveField,
	Adopt: AdoptField,
	Notice: MoveNotice,
} );
