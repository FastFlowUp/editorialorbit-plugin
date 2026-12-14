/**
 * Board (SCR-PLAN-02, M1-T28, EO-PLAN-004): one column per status in Settings order with a
 * count, TaskCards with the board peek, drag or keyboard moves between columns through the
 * workflow, quick create in the columns a task may start in, folded columns, swimlanes and
 * "Card fields". Keep the default export and the PlanViewProps contract (views/registry.js).
 *
 * The Orbit UI Board (lazy `board` chunk) lives in board/BoardCanvas.js, loaded on its own,
 * so this file's helpers load without it (unit tests).
 */
import { Suspense, lazy, useMemo } from '@wordpress/element';
import { PLAN_PER_PAGE, useTasks } from '../../common/stores/plan';
import { boardColumns, groupByStatus } from './board/columns';
import { BoardToolbar, availableLanes } from './board/BoardToolbar';
import { useBoardPrefs } from './board/useBoardPrefs';
import { ViewError, ViewLoading } from './ViewStates';
import './board/board.scss';

export { boardColumns, groupByStatus };

const BoardCanvas = lazy( () =>
	import( /* webpackChunkName: "plan-board-canvas" */ './board/BoardCanvas' )
);

/**
 * @param {Object} props PlanViewProps (views/registry.js).
 */
export default function BoardView( props ) {
	const {
		store,
		query,
		meta,
		boot,
		canCreate,
		onTaskCreated,
		hasFilters,
		clearFilters,
	} = props;
	const params = useMemo(
		() => ( { ...query, per_page: PLAN_PER_PAGE } ),
		[ query ]
	);
	const { tasks, status, reload } = useTasks( store, params );
	const prefs = useBoardPrefs( { userId: boot?.user?.id || 0 } );
	const columns = useMemo( () => boardColumns( meta ), [ meta ] );
	const modules = boot?.plan?.modules;
	const lanes = availableLanes( prefs.lanes, modules );

	if ( status === 'error' && ! tasks.length ) {
		return <ViewError onRetry={ reload } />;
	}

	return (
		<div className="eo-plan-kanban-view">
			<BoardToolbar
				lanes={ lanes }
				setLanes={ prefs.setLanes }
				modules={ modules }
				fields={ prefs.fields }
				setField={ prefs.setField }
			/>
			<Suspense fallback={ <ViewLoading /> }>
				<BoardCanvas
					store={ store }
					tasks={ tasks }
					columns={ columns }
					lanes={ lanes }
					folded={ prefs.folded }
					setFolded={ prefs.setFolded }
					fields={ prefs.fields }
					busy={ status !== 'ready' && ! tasks.length }
					canCreate={ canCreate }
					onTaskCreated={ onTaskCreated }
					hasFilters={ hasFilters }
					clearFilters={ clearFilters }
				/>
			</Suspense>
		</div>
	);
}
