/**
 * Reports › Goals (SCR-ANA-06, EO-ANA-014): one card per GA4 key event with its total,
 * change and trend; opening a card lists the posts that drove it.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Stat } from '@editorialorbit/ui';
import { Sparkline } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	InlineEmpty,
	LoadError,
	LoadingLayout,
	PostTitle,
	RangeBar,
	useReport,
} from '../parts';
import {
	comparisonLabel,
	deltaProps,
	formatNumber,
	formatPercent,
} from '../model';
import { kpiTile } from '../kpi-tiles';

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function GoalsTab( { api, boot, state, setState } ) {
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/conversions',
		state
	);
	const [ open, setOpen ] = useState( '' );

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	return (
		<div className="eo-reports__tab">
			<RangeBar api={ api } state={ state } onChange={ setState } />
			{ loading && <LoadingLayout /> }
			{ data && ! data.events.length && (
				<InlineEmpty
					title={ __( 'No goals in this period.', 'editorialorbit' ) }
					message={ __(
						'Goals are the key events you mark in Google Analytics, such as sign-ups and downloads.',
						'editorialorbit'
					) }
				/>
			) }
			<div className="eo-reports__cards">
				{ ( data?.events || [] ).map( ( event ) => {
					const change = deltaProps(
						'key_events',
						event.delta ? { delta: event.delta } : null,
						state.change
					);
					const expanded = open === event.event_name;
					return (
						<Card
							key={ event.event_name }
							className="eo-reports__goal"
							title={ event.label }
							headingLevel={ 2 }
						>
							<Stat
								{ ...kpiTile( 'goals' ) }
								label={ __(
									'Goals completed',
									'editorialorbit'
								) }
								value={ formatNumber( event.total ) }
								delta={ change.delta }
								deltaMode={ change.deltaMode }
								comparison={
									change.isNew
										? __(
												'New this period',
												'editorialorbit'
										  )
										: comparisonLabel( null ) ||
										  __(
												'vs previous period',
												'editorialorbit'
										  )
								}
							/>
							<Sparkline
								values={ event.sparkline }
								label={ sprintf(
									/* translators: %s: goal name. */ __(
										'Daily %s',
										'editorialorbit'
									),
									event.label
								) }
								width={ 220 }
								height={ 32 }
							/>
							<Button
								size="sm"
								variant="ghost"
								aria-expanded={ expanded }
								onClick={ () =>
									setOpen( expanded ? '' : event.event_name )
								}
							>
								{ expanded
									? __( 'Hide top posts', 'editorialorbit' )
									: __( 'Show top posts', 'editorialorbit' ) }
							</Button>
							{ expanded && (
								<DataTable
									caption={ sprintf(
										/* translators: %s: goal name. */ __(
											'Top posts for %s',
											'editorialorbit'
										),
										event.label
									) }
									columns={ [
										{
											id: 'title',
											header: __(
												'Post',
												'editorialorbit'
											),
											minWidth: 160,
											wrap: true,
											cell: ( { row } ) => (
												<PostTitle
													row={ row.original }
													adminUrl={ boot.adminUrl }
												/>
											),
										},
										{
											id: 'key_events',
											header: __(
												'Goals',
												'editorialorbit'
											),
											align: 'end',
											accessorFn: ( row ) =>
												row.key_events,
											cell: ( { getValue } ) =>
												formatNumber( getValue() ),
										},
										{
											id: 'rate',
											header: __(
												'Per page view',
												'editorialorbit'
											),
											align: 'end',
											accessorFn: ( row ) => row.rate,
											cell: ( { getValue } ) =>
												formatPercent( getValue() ),
										},
									] }
									data={ event.top_posts }
									getRowId={ ( row ) =>
										String( row.post_id )
									}
									empty={ __(
										'No posts drove this goal in this period.',
										'editorialorbit'
									) }
								/>
							) }
						</Card>
					);
				} ) }
			</div>
		</div>
	);
}
