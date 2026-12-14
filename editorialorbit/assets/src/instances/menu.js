/**
 * Keeps the server-rendered Instances group of the account menu (`Core/Instance/InstancesMenu`)
 * in step after a save: "Your list", its heading, the empty help line and **Edit list…**. The
 * markup matches what PHP prints, so the admin bar's own styles and keyboard handling apply.
 */
import { __ } from '@wordpress/i18n';
import { environmentLabel, ENVIRONMENTS } from './model';

export const GROUP_ID = 'wp-admin-bar-eorb-instances';
export const ADD_ID = 'wp-admin-bar-eorb-instances-add';
export const EDIT_ID = 'wp-admin-bar-eorb-instances-edit';
const HEADING_ID = 'wp-admin-bar-eorb-instances-saved';
const HELP_ID = 'wp-admin-bar-eorb-instances-help';

/**
 * A span with a class and text.
 *
 * @param {Document} doc       Document.
 * @param {string}   className Class.
 * @param {string}   text      Text.
 * @return {HTMLSpanElement} Span.
 */
function span( doc, className, text ) {
	const node = doc.createElement( 'span' );
	node.className = className;
	node.textContent = text;
	return node;
}

/**
 * One row of the menu, as PHP prints it.
 *
 * @param {Document} doc   Document.
 * @param {Object}   row   `{name, url, host, environment, href, starting?}`.
 * @param {number}   index 1-based position.
 * @return {HTMLLIElement} Row.
 */
export function rowNode( doc, row, index ) {
	const environment = ENVIRONMENTS.includes( row.environment )
		? row.environment
		: 'production';
	const item = doc.createElement( 'li' );
	item.id = `wp-admin-bar-eorb-instance-${ index }`;
	item.className = `eo-instances__row ${
		row.starting
			? 'eo-instances__row--starting'
			: 'eo-instances__row--saved'
	}`;

	item.setAttribute( 'role', 'group' );

	const link = doc.createElement( 'a' );
	link.className = 'ab-item';
	link.setAttribute( 'role', 'menuitem' );
	link.href = row.href;
	link.title = row.url;
	link.append(
		span( doc, 'eo-instances__name', row.name ),
		span( doc, 'eo-instances__host', row.host ),
		span(
			doc,
			`eo-instances__pill eo-instances__pill--${ environment }`,
			environmentLabel( environment )
		)
	);
	if ( row.starting ) {
		link.append(
			span(
				doc,
				'screen-reader-text',
				` ${ __( '(added by your admin)', 'editorialorbit' ) }`
			)
		);
	}
	item.append( link );
	return item;
}

/**
 * A heading or help line (no link).
 *
 * @param {Document} doc       Document.
 * @param {string}   id        Element ID.
 * @param {string}   className Class.
 * @param {Node}     content   Content.
 * @return {HTMLLIElement} Item.
 */
function plainNode( doc, id, className, content ) {
	const item = doc.createElement( 'li' );
	item.id = id;
	item.className = className;
	item.setAttribute( 'role', 'group' );
	const box = doc.createElement( 'div' );
	box.className = 'ab-item ab-empty-item';
	box.append( content );
	item.append( box );
	return item;
}

/**
 * Redraw "Your list" from `{saved, starting, network}`.
 *
 * @param {Object}   data Menu data.
 * @param {Document} doc  Document.
 * @return {boolean} Whether the group was found.
 */
export function redrawMenu( data, doc = document ) {
	const group = doc.getElementById( GROUP_ID );
	const add = doc.getElementById( ADD_ID );
	if ( ! group || ! add ) {
		return false;
	}

	group
		.querySelectorAll(
			`.eo-instances__row--saved, .eo-instances__row--starting, #${ HEADING_ID }, #${ HELP_ID }, #${ EDIT_ID }`
		)
		.forEach( ( node ) => node.remove() );

	const rows = [
		...( data.starting || [] ).map( ( row ) => ( {
			...row,
			starting: true,
		} ) ),
		...( data.saved || [] ),
	];

	if ( rows.length ) {
		group.insertBefore(
			plainNode(
				doc,
				HEADING_ID,
				'eo-instances__heading',
				span(
					doc,
					'eo-instances__heading-text',
					__( 'Your list', 'editorialorbit' )
				)
			),
			add
		);
		rows.forEach( ( row, index ) =>
			group.insertBefore( rowNode( doc, row, index + 1 ), add )
		);

		const edit = doc.createElement( 'li' );
		edit.id = EDIT_ID;
		edit.className = 'eo-instances__action eo-instances__action--edit';
		edit.setAttribute( 'role', 'group' );
		const link = doc.createElement( 'a' );
		link.className = 'ab-item';
		link.setAttribute( 'role', 'menuitem' );
		link.href = '#eorb-instances-edit';
		link.rel = 'nofollow';
		link.textContent = __( 'Edit list…', 'editorialorbit' );
		edit.append( link );
		add.after( edit );
	} else if ( ! ( data.network || [] ).length ) {
		group.insertBefore(
			plainNode(
				doc,
				HELP_ID,
				'eo-instances__help',
				doc.createTextNode(
					__(
						'Add other EditorialOrbit sites you work on.',
						'editorialorbit'
					)
				)
			),
			add
		);
	}
	return true;
}

/**
 * Name the group's menu after its heading (screen readers hear "Instances").
 *
 * @param {Document} doc Document.
 */
export function labelGroup( doc = document ) {
	const group = doc.getElementById( GROUP_ID );
	const heading = doc.querySelector(
		'#wp-admin-bar-eorb-instances-heading .eo-instances__heading-text'
	);
	if ( ! group || ! heading ) {
		return;
	}
	heading.id = 'eo-instances-heading';
	group.setAttribute( 'aria-labelledby', heading.id );
}
