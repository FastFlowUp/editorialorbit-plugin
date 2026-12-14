/**
 * "How it looks on a task" (SCR-WF-20 Preview, M1-T117): how the Steps panel shows an approval
 * step's reviewers, with Approved, Waiting and "Not needed" plus the reason a reviewer with a
 * rule gets when the task doesn't match. An example only; nothing is sent.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge } from '@editorialorbit/ui';
import { previewRows } from './rules';

/**
 * @param {Object} props
 * @param {Object} props.step    Draft approval step.
 * @param {number} props.number  1-based position.
 * @param {Array}  props.choices fieldChoices().
 */
export default function TaskPreview( { step, number, choices } ) {
	const { rows, stepReason } = previewRows( step, choices || [] );
	const mode =
		( step.reviewers || [] ).length && step.review_mode === 'any'
			? __( 'any one of them', 'editorialorbit' )
			: __( 'everyone listed', 'editorialorbit' );
	const reasons = rows.filter( ( row ) => row.reason );

	return (
		<section
			className="eo-wfb__preview"
			aria-label={ __( 'How it looks on a task', 'editorialorbit' ) }
		>
			<p className="eo-wfb__cap" aria-hidden="true">
				{ __( 'How it looks on a task', 'editorialorbit' ) }
			</p>
			<div className="eo-wfb__preview-card">
				<p className="eo-wfb__preview-head">
					<span className="eo-wfb__number" aria-hidden="true">
						{ number }
					</span>
					{ sprintf(
						/* translators: 1: step name, 2: who must approve. */
						__( '%1$s · %2$s', 'editorialorbit' ),
						step.name || __( 'Untitled step', 'editorialorbit' ),
						mode
					) }
				</p>
				<ul className="eo-wfb__preview-rows">
					{ rows.map( ( row, index ) => (
						<li key={ index }>
							<span>{ row.name }</span>
							{ row.state === 'approved' && (
								<Badge variant="result" tone="ok" size="sm">
									{ __( 'Approved', 'editorialorbit' ) }
								</Badge>
							) }
							{ row.state === 'waiting' && (
								<Badge variant="result" tone="warn" size="sm">
									{ __( 'Waiting', 'editorialorbit' ) }
								</Badge>
							) }
							{ row.state === 'not_needed' && (
								<Badge variant="tag" size="sm">
									{ __( 'Not needed', 'editorialorbit' ) }
								</Badge>
							) }
						</li>
					) ) }
				</ul>
				{ reasons.map( ( row, index ) => (
					<p key={ index } className="eo-wfb__muted">
						{ row.reason }
					</p>
				) ) }
				{ stepReason && (
					<p className="eo-wfb__muted">{ stepReason }</p>
				) }
			</div>
		</section>
	);
}
