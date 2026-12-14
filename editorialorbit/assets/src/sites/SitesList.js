/**
 * Sites & feeds › the list (SCR-HUB-01, M2-T35, EO-HUB-008): the main site first, then every
 * connected site with its environment, status in words and the reason, when it last answered
 * and how many posts it holds. Row menu: Settings, Check connection, Connect again, Remove. Above
 * the table: Pause all publishing (SCR-SET-14); below it: this site as a destination of
 * another main site (M2-T46).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Dialog,
	EmptyState,
	IconButton,
	IconMore,
	IconPlus,
	Menu,
	SkeletonRows,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import {
	ago,
	exactTime,
	healthLabel,
	healthReason,
	healthTone,
	initial,
	limitText,
	needsRepair,
	reconnected,
	pairingError,
	parseLimit,
} from './model';
import { ConnectionCheck } from './ConnectionCheck';
import { DefaultsCard } from './DefaultsCard';
import { DestinationCard } from './DestinationCard';
import { PairingCode } from './PairingCode';
import { PausePanel } from './PausePanel';
import { FeedsBlock } from './feeds/FeedsBlock';

/** How often the open "Connect again" dialog asks whether the site connected (ms). */
const REPAIR_POLL_MS = 3000;

/**
 * The site cell: icon, name, address, Main site and environment.
 *
 * @param {Object} props
 * @param {Object} props.site Site.
 */
export function SiteCell( { site } ) {
	return (
		<span className="eo-sites__site">
			{ site.icon_url ? (
				<img className="eo-sites__icon" src={ site.icon_url } alt="" />
			) : (
				<span className="eo-sites__icon" aria-hidden="true">
					{ initial( site ) }
				</span>
			) }
			<span className="eo-sites__names">
				<span className="eo-sites__name">
					{ site.name }
					{ site.is_local && (
						<Badge variant="tag" tone="accent" size="sm">
							{ __( 'Main site', 'editorialorbit' ) }
						</Badge>
					) }
					{ site.environment === 'staging' && (
						<Badge variant="env" tone="warn" size="sm">
							{ __( 'Staging', 'editorialorbit' ) }
						</Badge>
					) }
					{ site.not_sent_from_here && (
						<Badge variant="env" tone="neutral" size="sm">
							{ __(
								'Production · not sent from here',
								'editorialorbit'
							) }
						</Badge>
					) }
				</span>
				<span className="eo-sites__url">{ site.url }</span>
			</span>
		</span>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api         REST client.
 * @param {Function} props.go          `( view, site? ) => void`.
 * @param {Function} props.onOpenCount Open problems changed.
 * @param {Function} props.goFeed      `( feed, preview? ) => void` (M4-T31).
 */
export function SitesList( { api, go, onOpenCount, goFeed } ) {
	const toast = useToast();
	const [ sites, setSites ] = useState( null );
	const [ environment, setEnvironment ] = useState( 'production' );
	const [ usage, setUsage ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ checking, setChecking ] = useState( null );
	const [ repair, setRepair ] = useState( null );
	const [ removing, setRemoving ] = useState( null );

	const load = useCallback( async () => {
		try {
			const result = await api.list( '/sites' );
			setSites( result.data );
			setEnvironment(
				result.headers?.get?.( 'X-EO-Environment' ) || 'production'
			);
			setUsage(
				parseLimit( result.headers?.get?.( 'X-EO-Site-Limit' ) )
			);
			const open = result.data.reduce(
				( sum, site ) => sum + Number( site.open_errors || 0 ),
				0
			);
			onOpenCount?.( open );
			setError( '' );
		} catch ( failed ) {
			setError(
				errorMessage(
					failed,
					__( 'Couldn’t load the sites.', 'editorialorbit' )
				)
			);
			setSites( [] );
		}
	}, [ api, onOpenCount ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const startRepair = useCallback(
		async ( site ) => {
			try {
				const pairing = await api( `/sites/${ site.id }/pairing-code`, {
					method: 'POST',
				} );
				setRepair( { site, pairing } );
			} catch ( failed ) {
				toast.show( {
					variant: 'error',
					message: pairingError( failed ),
				} );
			}
		},
		[ api, toast ]
	);

	// While "Connect again" is open, notice the site connecting (R743).
	useEffect( () => {
		if ( ! repair ) {
			return undefined;
		}
		let stopped = false;
		const timer = window.setInterval( async () => {
			try {
				const fresh = await api( `/sites/${ repair.site.id }` );
				if ( stopped || ! reconnected( repair.site, fresh ) ) {
					return;
				}
				stopped = true;
				window.clearInterval( timer );
				setRepair( null );
				toast.show( {
					variant: 'success',
					message: sprintf(
						/* translators: %s: site name. */
						__( '%s is connected again.', 'editorialorbit' ),
						fresh.name || repair.site.name
					),
				} );
				load();
			} catch {
				// Keep waiting.
			}
		}, REPAIR_POLL_MS );
		return () => {
			stopped = true;
			window.clearInterval( timer );
		};
	}, [ repair, api, toast, load ] );

	const remove = useCallback( async () => {
		const site = removing;
		try {
			const result = await api( `/sites/${ site.id }`, {
				method: 'DELETE',
			} );
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %s: site name. */
					__(
						'%s removed. Its posts stay on the site.',
						'editorialorbit'
					),
					site.name
				),
			} );
			setRemoving( null );
			if ( result && result.site_notified === false ) {
				toast.show( {
					message: __(
						'The site couldn’t be told. It shows as connected until it next tries.',
						'editorialorbit'
					),
				} );
			}
			load();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	}, [ api, load, removing, toast ] );

	const columns = useMemo(
		() => [
			{
				id: 'site',
				header: __( 'Site', 'editorialorbit' ),
				minWidth: 220,
				cell: ( { row } ) => <SiteCell site={ row.original } />,
			},
			{
				id: 'status',
				header: __( 'Status', 'editorialorbit' ),
				minWidth: 150,
				wrap: true,
				cell: ( { row } ) => {
					const site = row.original;
					const reason = healthReason( site );
					return (
						<span className="eo-sites__status">
							<Badge
								variant="result"
								tone={ healthTone( site.health_state ) }
							>
								{ healthLabel( site.health_state ) }
							</Badge>
							{ reason && (
								<span className="eo-sites__reason">
									{ reason }
								</span>
							) }
							{ site.move_pending && (
								<span className="eo-sites__reason">
									{ sprintf(
										/* translators: %s: site name. */
										__(
											'Waiting for %s to approve the new address',
											'editorialorbit'
										),
										site.name
									) }
								</span>
							) }
						</span>
					);
				},
			},
			{
				id: 'updated',
				header: __( 'Last updated', 'editorialorbit' ),
				minWidth: 100,
				hideBelow: 640,
				cell: ( { row } ) => {
					if ( row.original.is_local ) {
						return '—';
					}
					const at =
						row.original.last_sync_at || row.original.last_seen_at;
					return (
						<span title={ exactTime( at ) || undefined }>
							{ ago( at ) }
						</span>
					);
				},
			},
			{
				id: 'posts',
				header: __( 'Posts', 'editorialorbit' ),
				align: 'end',
				minWidth: 64,
				hideBelow: 560,
				cell: ( { row } ) => String( row.original.posts || 0 ),
			},
			{
				id: 'actions',
				header: __( 'Actions', 'editorialorbit' ),
				align: 'end',
				minWidth: 56,
				cell: ( { row } ) => {
					const site = row.original;
					if ( site.is_local ) {
						return null;
					}
					const items = [
						{
							id: 'settings',
							label: __( 'Settings', 'editorialorbit' ),
							onSelect: () => go( 'site', site.id ),
						},
						{
							id: 'check',
							label: __( 'Check connection', 'editorialorbit' ),
							disabled: site.health_state === 'waiting',
							onSelect: () => setChecking( site ),
						},
						{
							id: 'repair',
							label: needsRepair( site )
								? __( 'Connect again', 'editorialorbit' )
								: __(
										'Connect again with a new code',
										'editorialorbit'
								  ),
							onSelect: () => startRepair( site ),
						},
						'separator',
						{
							id: 'remove',
							label: __( 'Remove', 'editorialorbit' ),
							tone: 'danger',
							onSelect: () => setRemoving( site ),
						},
					];
					return (
						<span className="eo-sites__row-actions">
							{ needsRepair( site ) && (
								<Button
									size="sm"
									variant="secondary"
									onClick={ () => startRepair( site ) }
								>
									{ __( 'Connect again', 'editorialorbit' ) }
								</Button>
							) }
							<Menu
								items={ items }
								trigger={
									<IconButton
										icon={ IconMore }
										size="sm"
										label={ sprintf(
											/* translators: %s: site name. */
											__(
												'Actions for %s',
												'editorialorbit'
											),
											site.name
										) }
									/>
								}
							/>
						</span>
					);
				},
			},
		],
		[ go, startRepair ]
	);

	const others = ( sites || [] ).filter( ( site ) => ! site.is_local );
	const limited = usage && usage.limit !== null && usage.used >= usage.limit;

	return (
		<div className="eo-sites__list">
			<PausePanel api={ api } />

			<section
				className="eo-sites__block"
				aria-labelledby="eo-sites-heading"
			>
				<div className="eo-sites__head">
					<div>
						<h2 id="eo-sites-heading" className="eo-sites__title">
							{ __( 'Sites', 'editorialorbit' ) }
						</h2>
						<p className="eo-sites__intro">
							{ __(
								'Each other site has EditorialOrbit and is connected to this one.',
								'editorialorbit'
							) }
							{ limitText( usage ) && (
								<span className="eo-sites__usage">
									{ ' ' }
									{ limitText( usage ) }
								</span>
							) }
						</p>
					</div>
					<Button
						variant="primary"
						icon={ IconPlus }
						disabled={ Boolean( limited ) }
						disabledReason={
							limited
								? pairingError( {
										code: 'eorb_site_limit_reached',
										data: { limit: usage.limit },
								  } )
								: undefined
						}
						onClick={ () => go( 'add' ) }
					>
						{ __( 'Add site', 'editorialorbit' ) }
					</Button>
				</div>

				{ error && <Banner kind="error">{ error }</Banner> }
				{ environment !== 'production' && (
					<Banner kind="info">
						{ __(
							'This is a staging site. It won’t publish to your production sites.',
							'editorialorbit'
						) }
					</Banner>
				) }

				{ sites === null && (
					<SkeletonRows
						rows={ 3 }
						label={ __( 'Loading sites', 'editorialorbit' ) }
					/>
				) }

				{ sites !== null && (
					<>
						<DataTable
							caption={ __( 'Sites', 'editorialorbit' ) }
							columns={ columns }
							data={ sites }
							getRowId={ ( site ) => String( site.id ) }
						/>
						{ others.length === 0 && ! error && (
							<EmptyState
								size="inline"
								className="eo-sites__empty"
								message={ __(
									'No other sites yet. Add one to publish there from here.',
									'editorialorbit'
								) }
								action={
									<Button
										variant="secondary"
										onClick={ () => go( 'add' ) }
									>
										{ __( 'Add site', 'editorialorbit' ) }
									</Button>
								}
							/>
						) }
					</>
				) }
			</section>

			{ goFeed && window.eorbSites?.feedsOn !== false && (
				<FeedsBlock api={ api } goFeed={ goFeed } />
			) }

			<DefaultsCard api={ api } />
			<DestinationCard api={ api } />

			<ConnectionCheck
				api={ api }
				site={ checking }
				onClose={ () => setChecking( null ) }
				onChanged={ load }
			/>

			<Dialog
				open={ Boolean( repair ) }
				onOpenChange={ ( open ) => ! open && setRepair( null ) }
				title={ __( 'Connect the site again', 'editorialorbit' ) }
				description={ __(
					'Paste this connection code in the site’s Main site screen. The old connection stops working once it connects.',
					'editorialorbit'
				) }
				cancelLabel={ __( 'Close', 'editorialorbit' ) }
				size="md"
			>
				{ repair && (
					<PairingCode
						site={ repair.site }
						pairing={ repair.pairing }
						onRenew={ () => startRepair( repair.site ) }
					/>
				) }
			</Dialog>

			<Dialog
				open={ Boolean( removing ) }
				onOpenChange={ ( open ) => ! open && setRemoving( null ) }
				title={
					removing
						? sprintf(
								/* translators: %s: site name. */
								__( 'Remove %s?', 'editorialorbit' ),
								removing.name
						  )
						: ''
				}
				description={ __(
					'EditorialOrbit stops publishing there and the connection ends on both sides. Posts already on the site stay there.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Remove site', 'editorialorbit' ),
					tone: 'danger',
					onAction: remove,
				} }
			/>
		</div>
	);
}
