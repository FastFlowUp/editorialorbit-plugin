/**
 * The brief's history (EO-BRF-007 AC1): every save with who, when and which sections
 * changed, each with its previous and new value as a word diff, newest first, from
 * `GET /activity?object_type=brief&object_id={brief id}`.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	SkeletonText,
	useDateAdapter,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { changesSummary, historyEntry, textDiff } from './history-model';

/**
 * A word diff of one section.
 *
 * @param {Object} props
 * @param {string} props.before Old text.
 * @param {string} props.after  New text.
 * @return {Element} The diff.
 */
export function SectionDiff( { before, after } ) {
	const segments = textDiff( before, after );
	if ( ! segments.length ) {
		return (
			<p className="eo-brief-diff eo-brief-diff--empty">
				{ __( 'Cleared', 'editorialorbit' ) }
			</p>
		);
	}
	return (
		<p className="eo-brief-diff">
			{ segments.map( ( segment, index ) => {
				const key = `${ index }-${ segment.op }`;
				if ( segment.op === 'insert' ) {
					return (
						<ins key={ key }>
							<span className="eo-visually-hidden">
								{ __( 'Added:', 'editorialorbit' ) }
							</span>
							{ segment.text }
						</ins>
					);
				}
				if ( segment.op === 'delete' ) {
					return (
						<del key={ key }>
							<span className="eo-visually-hidden">
								{ __( 'Removed:', 'editorialorbit' ) }
							</span>
							{ segment.text }
						</del>
					);
				}
				return <span key={ key }>{ segment.text }</span>;
			} ) }
		</p>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.brief Brief (`id`, `template`).
 * @param {Object} props.calls briefCalls().
 * @return {Element} The history.
 */
export function BriefHistory( { brief, calls } ) {
	const dates = useDateAdapter();
	const [ state, setState ] = useState( {
		status: 'loading',
		entries: [],
		page: 1,
		totalPages: 1,
	} );

	const load = useCallback(
		async ( page ) => {
			setState( ( current ) => ( {
				...current,
				status: page === 1 ? 'loading' : 'more',
			} ) );
			try {
				const result = await calls.history( brief.id, page );
				setState( ( current ) => ( {
					status: 'ready',
					entries: ( page === 1 ? [] : current.entries ).concat(
						result.data
					),
					page,
					totalPages: result.totalPages || 1,
				} ) );
			} catch ( caught ) {
				setState( ( current ) => ( {
					...current,
					status: 'error',
					error: errorMessage(
						caught,
						__( 'Couldn’t load the history.', 'editorialorbit' )
					),
				} ) );
			}
		},
		[ calls, brief.id ]
	);

	// Reload when the brief changes (a new save adds an entry).
	useEffect( () => {
		load( 1 );
	}, [ load, brief.version ] );

	if ( state.status === 'loading' ) {
		return (
			<SkeletonText
				lines={ 3 }
				label={ __( 'Loading history', 'editorialorbit' ) }
			/>
		);
	}

	if ( state.status === 'error' && ! state.entries.length ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => load( 1 ) }
					>
						{ __( 'Retry', 'editorialorbit' ) }
					</Button>
				}
			>
				{ state.error }
			</Banner>
		);
	}

	const entries = state.entries.map( ( entry ) =>
		historyEntry( entry, brief.template )
	);

	if ( ! entries.length ) {
		return (
			<p className="eo-brief__muted">
				{ __( 'No changes yet.', 'editorialorbit' ) }
			</p>
		);
	}

	return (
		<div className="eo-brief-history">
			<ol className="eo-brief-history__list">
				{ entries.map( ( entry ) => (
					<li key={ entry.id } className="eo-brief-history__entry">
						<p className="eo-brief-history__head">
							<strong>
								{ entry.actor?.name ||
									entry.actor?.label ||
									__( 'Someone', 'editorialorbit' ) }
							</strong>{ ' ' }
							{ entry.label }
							{ entry.created_at && (
								<>
									{ ' · ' }
									<time dateTime={ entry.created_at }>
										{ dates.format(
											entry.created_at,
											'datetime'
										) }
									</time>
								</>
							) }
						</p>
						{ entry.action === 'brief.updated' &&
							entry.changes.length > 0 && (
								<p className="eo-brief__muted">
									{ changesSummary( entry.changes ) }
									{ entry.version
										? ` · ${ sprintf(
												/* translators: %d: brief version number. */
												__(
													'version %d',
													'editorialorbit'
												),
												entry.version
										  ) }`
										: '' }
								</p>
							) }
						{ entry.changes.length > 0 && (
							<dl className="eo-brief-history__changes">
								{ entry.changes.map( ( change ) => (
									<div key={ change.key }>
										<dt>{ change.label }</dt>
										<dd>
											<SectionDiff
												before={ change.before }
												after={ change.after }
											/>
										</dd>
									</div>
								) ) }
							</dl>
						) }
					</li>
				) ) }
			</ol>
			{ state.page < state.totalPages && (
				<Button
					variant="tertiary"
					size="sm"
					loading={ state.status === 'more' }
					onClick={ () => load( state.page + 1 ) }
				>
					{ __( 'Show older changes', 'editorialorbit' ) }
				</Button>
			) }
		</div>
	);
}

export default BriefHistory;
