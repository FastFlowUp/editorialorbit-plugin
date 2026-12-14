/**
 * The reviewers of a step with several reviewers in the Steps panel (EO-WF-036, SCR-WF-02,
 * M1-T115): the step's rule and, per reviewer, its name, who reviews, the state (Waiting,
 * Approved with name and time, Asked for changes, Not needed) and Approve / Ask for changes
 * on the rows the viewer can answer for. Loaded in its own chunk (`task-reviewers`) only on
 * tasks whose steps have reviewers.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Button, useDateAdapter } from '@editorialorbit/ui';
import { reviewBadge, reviewDetail, reviewSummary, reviewerWho } from './model';
import './reviewers.scss';

/**
 * @param {Object}   props
 * @param {Object}   props.reviews   `reviews` of the step.
 * @param {boolean}  props.canAct    Whether actions are offered (the open step, not published).
 * @param {string}   props.busy      The action running (`approve:legal`), or ''.
 * @param {Function} props.onApprove `( reviewerKey ) => void`.
 * @param {Function} props.onAsk     `( reviewerKey, name ) => void`: Ask for changes.
 */
export default function ReviewerRows( {
	reviews,
	canAct,
	busy = '',
	onApprove,
	onAsk,
} ) {
	const dates = useDateAdapter();
	const format = ( iso ) =>
		dates?.format ? dates.format( iso, 'datetime' ) : iso;
	const rows = reviews?.reviewers || [];

	return (
		<div className="eo-task-reviewers">
			<p className="eo-task-reviewers__rule">
				{ reviewSummary( reviews ) }
			</p>
			<ul
				className="eo-task-reviewers__list"
				aria-label={ __( 'Reviewers', 'editorialorbit' ) }
			>
				{ rows.map( ( row ) => {
					const badge = reviewBadge( row.status );
					const detail = reviewDetail( row, format );
					const who = reviewerWho( row );
					const approving = busy === `approve:${ row.reviewer_key }`;
					return (
						<li
							key={ row.reviewer_key }
							className="eo-task-reviewers__row"
							data-status={ row.status }
						>
							<div className="eo-task-reviewers__head">
								<span className="eo-task-reviewers__name">
									{ who && who !== row.name
										? sprintf(
												/* translators: 1: reviewer name, e.g. "Legal", 2: who reviews. */
												__(
													'%1$s · %2$s',
													'editorialorbit'
												),
												row.name,
												who
										  )
										: row.name }
								</span>
								<Badge
									variant="result"
									tone={ badge.tone }
									size="sm"
								>
									{ badge.label }
								</Badge>
							</div>
							{ detail && (
								<p className="eo-task-reviewers__detail">
									{ detail }
								</p>
							) }
							{ canAct &&
								( row.can_approve ||
									row.can_request_changes ) && (
									<div className="eo-task-reviewers__actions">
										{ row.can_approve && (
											<Button
												variant="secondary"
												size="sm"
												loading={ approving }
												disabled={
													Boolean( busy ) &&
													! approving
												}
												onClick={ () =>
													onApprove(
														row.reviewer_key
													)
												}
											>
												{ sprintf(
													/* translators: %s: reviewer name, e.g. "Legal". */
													__(
														'Approve as %s',
														'editorialorbit'
													),
													row.name
												) }
											</Button>
										) }
										{ row.can_request_changes && (
											<Button
												variant="tertiary"
												size="sm"
												disabled={ Boolean( busy ) }
												onClick={ () =>
													onAsk(
														row.reviewer_key,
														row.name
													)
												}
											>
												{ __(
													'Ask for changes',
													'editorialorbit'
												) }
											</Button>
										) }
									</div>
								) }
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}
