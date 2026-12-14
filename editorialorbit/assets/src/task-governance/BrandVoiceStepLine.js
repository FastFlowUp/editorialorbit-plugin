/**
 * "Brand voice: 3 things to look at" under the approval step (EO-AI-014): for the writer and
 * the approvers, with the list (quote, rule, rewrite) and **Run again** when it didn't run.
 * It is a warning, never a block.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Fold, useToast } from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { brandVoiceLine } from './model';

const POLL_MS = 5000;

/**
 * @param {Object} props
 * @param {Object} props.task Task.
 * @param {Object} props.step Step (`isApproval`).
 */
export function BrandVoiceStepLine( { task, step } ) {
	const toast = useToast();
	const [ row, setRow ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const id = task?.id;

	const load = useCallback( async () => {
		if ( ! id ) {
			return;
		}
		try {
			const response = await apiFromBoot()(
				`/tasks/${ id }/checks?check=brand_voice`
			);
			setRow( response?.checks?.[ 0 ] || null );
		} catch {
			setRow( null );
		}
	}, [ id ] );

	useEffect( () => {
		if ( step?.isApproval ) {
			load();
		}
	}, [ load, step?.isApproval, task?.updated_at ] );

	useEffect( () => {
		if ( row?.status !== 'queued' ) {
			return undefined;
		}
		const timer = setInterval( load, POLL_MS );
		return () => clearInterval( timer );
	}, [ row?.status, load ] );

	if ( ! step?.isApproval ) {
		return null;
	}
	const line = brandVoiceLine( row );
	if ( ! line ) {
		return null;
	}
	const runAgain = async () => {
		setBusy( true );
		try {
			await apiFromBoot()( `/tasks/${ id }/checks/brand-voice`, {
				method: 'POST',
			} );
			await load();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( false );
		}
	};
	const issues = Array.isArray( row?.result?.issues )
		? row.result.issues
		: [];

	return (
		<div className={ `eo-voice-line eo-voice-line--${ line.tone }` }>
			{ issues.length > 0 ? (
				<Fold
					title={ line.text }
					headingLevel={ 4 }
					className="eo-voice-line__fold"
				>
					<ul className="eo-voice-line__issues">
						{ issues.map( ( issue, index ) => (
							<li key={ index } className="eo-voice-line__issue">
								<q className="eo-voice-line__quote">
									{ issue.quote }
								</q>
								<span className="eo-voice-line__rule">
									{ issue.rule }
								</span>
								{ issue.suggestion && (
									<span className="eo-voice-line__fix">
										{ __( 'Try:', 'editorialorbit' ) }{ ' ' }
										{ issue.suggestion }
									</span>
								) }
							</li>
						) ) }
					</ul>
				</Fold>
			) : (
				<p className="eo-voice-line__text" aria-live="polite">
					{ line.text }
				</p>
			) }
			{ row.status === 'failed' && (
				<Button
					variant="secondary"
					size="sm"
					onClick={ runAgain }
					loading={ busy }
				>
					{ __( 'Run again', 'editorialorbit' ) }
				</Button>
			) }
		</div>
	);
}
