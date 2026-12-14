/**
 * "Add a site" on the Publish tab (SCR-WF-10 "Add a site", EO-HUB-010, EO-HUB-017): the
 * connected sites not added yet, production ones ticked and staging ones not (a staging site
 * is never added by default). Saving creates one copy per site with that site's defaults.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Checkbox,
	Dialog,
	EmptyState,
	SkeletonRows,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';

/**
 * Sites that can be added, and which start ticked.
 *
 * @param {Array} sites `GET /sites` (picker or full shape).
 * @param {Array} added The task's targets.
 * @return {{choices: Array, ticked: number[]}} Choices.
 */
export function addChoices( sites, added ) {
	const have = new Set(
		( added || [] ).map( ( t ) => Number( t.site?.id ) )
	);
	const choices = ( sites || [] )
		.filter( ( site ) => ! site.is_local )
		.filter(
			( site ) =>
				! site.status ||
				[ 'paired', 'offline', 'outdated' ].includes( site.status )
		)
		.map( ( site ) => ( {
			...site,
			added: have.has( Number( site.id ) ),
		} ) );
	return {
		choices,
		ticked: choices
			.filter(
				( site ) => ! site.added && site.environment !== 'staging'
			)
			.map( ( site ) => Number( site.id ) ),
	};
}

/**
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {Object}   props.task    Task.
 * @param {boolean}  props.open    Open.
 * @param {Array}    props.added   The task's targets.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onAdded After saving.
 */
export function AddSitesDialog( { api, task, open, added, onClose, onAdded } ) {
	const toast = useToast();
	const [ choices, setChoices ] = useState( null );
	const [ ticked, setTicked ] = useState( [] );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setChoices( null );
		api( '/sites' )
			.then( ( sites ) => {
				const next = addChoices( sites, added );
				setChoices( next.choices );
				setTicked( next.ticked );
			} )
			.catch( () => setChoices( [] ) );
	}, [ api, open, added ] );

	const save = async () => {
		try {
			await api( `/tasks/${ task.id }/targets`, {
				method: 'PUT',
				data: { targets: ticked.map( ( id ) => ( { site_id: id } ) ) },
			} );
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %d: number of sites. */
					_n(
						'Added %d site',
						'Added %d sites',
						ticked.length,
						'editorialorbit'
					),
					ticked.length
				),
			} );
			onAdded();
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ __( 'Add a site', 'editorialorbit' ) }
			description={ __(
				'Each site gets its own copy, with its own options.',
				'editorialorbit'
			) }
			size="sm"
			primaryAction={ {
				label: __( 'Add', 'editorialorbit' ),
				onAction: save,
				disabledReason: ticked.length
					? undefined
					: __( 'Choose a site first', 'editorialorbit' ),
			} }
		>
			{ choices === null && (
				<SkeletonRows
					rows={ 2 }
					label={ __( 'Loading sites', 'editorialorbit' ) }
				/>
			) }
			{ choices && ! choices.length && (
				<EmptyState
					size="inline"
					message={ __(
						'No other sites are connected yet. Add one in Settings › Sites & feeds.',
						'editorialorbit'
					) }
				/>
			) }
			{ choices && choices.length > 0 && (
				<ul className="eo-add-sites">
					{ choices.map( ( site ) => (
						<li key={ site.id } className="eo-add-sites__row">
							<Checkbox
								label={ site.name }
								disabled={ site.added }
								checked={
									site.added ||
									ticked.includes( Number( site.id ) )
								}
								onChange={ ( checked ) =>
									setTicked(
										checked
											? [ ...ticked, Number( site.id ) ]
											: ticked.filter(
													( id ) =>
														id !== Number( site.id )
											  )
									)
								}
								description={
									site.added
										? __(
												'Already added',
												'editorialorbit'
										  )
										: __(
												'Not added yet',
												'editorialorbit'
										  )
								}
							/>
							{ site.environment === 'staging' && (
								<Badge variant="env" tone="warn" size="sm">
									{ __( 'Staging', 'editorialorbit' ) }
								</Badge>
							) }
						</li>
					) ) }
				</ul>
			) }
			<p className="eo-add-sites__manage">
				<a href="admin.php?page=eorb-settings&tab=sites">
					{ __( 'Manage sites & feeds', 'editorialorbit' ) }
				</a>
			</p>
		</Dialog>
	);
}
