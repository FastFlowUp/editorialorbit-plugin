/**
 * Small pieces shared by the Campaigns list and the campaign page.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Avatar, ProgressBar } from '@editorialorbit/ui';
import { progressOf } from './campaigns';

/**
 * A campaign's colour square.
 *
 * @param {Object}    props
 * @param {string}    props.color  Hex colour.
 * @param {'sm'|'lg'} [props.size] Size.
 */
export function ColorSquare( { color, size = 'sm' } ) {
	return (
		<span
			className={ `eo-campaign-swatch eo-campaign-swatch--${ size }` }
			style={ { background: color || 'var(--eo-color-border-strong)' } }
			aria-hidden="true"
		/>
	);
}

/**
 * Done vs late bar with "3/8" (SCR-PLAN-07 "Progress").
 *
 * @param {Object} props
 * @param {Object} props.campaign Campaign.
 */
export function ProgressCell( { campaign } ) {
	const progress = progressOf( campaign );
	return (
		<span className="eo-campaign-progress">
			<ProgressBar
				variant="split"
				size="sm"
				value={ progress.done }
				late={ progress.late }
				max={ Math.max( 1, progress.total ) }
				label={ __( 'Campaign progress', 'editorialorbit' ) }
				valueText={ progress.label }
				className="eo-campaign-progress__bar"
			/>
			<span className="eo-campaign-progress__count" aria-hidden="true">
				{ progress.text }
			</span>
		</span>
	);
}

/**
 * The Done / Late legend, once under a table or bar.
 *
 * @param {Object} props
 * @param {Object} [props.counts] `{done, late, open}` to show numbers ("3 done").
 */
export function ProgressLegend( { counts } ) {
	const items = counts
		? [
				{
					key: 'done',
					label: sprintf(
						/* translators: %d: tasks done. */
						__( '%d done', 'editorialorbit' ),
						counts.done
					),
				},
				{
					key: 'late',
					label: sprintf(
						/* translators: %d: late tasks. */
						__( '%d late', 'editorialorbit' ),
						counts.late
					),
				},
				{
					key: 'open',
					label: sprintf(
						/* translators: %d: open tasks. */
						__( '%d open', 'editorialorbit' ),
						counts.open
					),
				},
		  ]
		: [
				{ key: 'done', label: __( 'Done', 'editorialorbit' ) },
				{ key: 'late', label: __( 'Late', 'editorialorbit' ) },
		  ];
	return (
		<ul className="eo-campaign-legend">
			{ items.map( ( item ) => (
				<li
					key={ item.key }
					className={ `eo-campaign-legend__item eo-campaign-legend__item--${ item.key }` }
				>
					{ item.label }
				</li>
			) ) }
		</ul>
	);
}

/**
 * A person with an avatar, or a dash.
 *
 * @param {Object}      props
 * @param {Object|null} props.person  `{id, name}`.
 * @param {string}      [props.empty] Text without a person.
 */
export function PersonCell( { person, empty = '—' } ) {
	if ( ! person ) {
		return <span className="eo-campaign-muted">{ empty }</span>;
	}
	return (
		<span className="eo-campaign-person">
			<Avatar
				name={ person.name }
				id={ person.id }
				size="xs"
				decorative
			/>
			<span>{ person.name }</span>
		</span>
	);
}

/**
 * People who can own a campaign, from `GET /tasks/filters` (`users`).
 *
 * @param {Function} api REST client.
 * @return {Array<{id: number, name: string}>} People ([] until loaded).
 */
export function usePeople( api ) {
	const [ people, setPeople ] = useState( [] );
	useEffect( () => {
		let live = true;
		api( '/tasks/filters' )
			.then( ( data ) => {
				if ( live && Array.isArray( data?.users ) ) {
					setPeople( data.users );
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ api ] );
	return people;
}

/**
 * Every live campaign, flat (`status=all`), for "Inside" choices.
 *
 * @param {Function} api     REST client.
 * @param {number}   version Bumped after a save to reload.
 * @return {Array} Campaigns.
 */
export function useAllCampaigns( api, version = 0 ) {
	const [ list, setList ] = useState( [] );
	useEffect( () => {
		let live = true;
		api( '/campaigns', { query: { status: 'all', per_page: 500 } } )
			.then( ( data ) => {
				if ( live && Array.isArray( data ) ) {
					setList( data );
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ api, version ] );
	return list;
}
