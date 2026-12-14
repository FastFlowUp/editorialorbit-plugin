/**
 * "See why": the files that couldn't be moved to storage, with Retry (SCR-SET-05 errors list;
 * EO-STO-008, TC-STO-008e). `GET /storage/errors`, `POST /storage/errors/{id}/retry`.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { checkedAt } from './model';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Shown.
 * @param {Function} props.onOpenChange Open or close.
 * @param {Function} props.api          REST client.
 * @param {Function} props.onChanged    The status should reload.
 */
export default function ErrorsDialog( { open, onOpenChange, api, onChanged } ) {
	const toast = useToast();
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( 0 );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const found = await api( '/storage/errors', {
				query: { per_page: 100 },
			} );
			setRows( Array.isArray( found ) ? found : [] );
		} catch ( failure ) {
			setRows( [] );
			setError( errorMessage( failure ) );
		}
	}, [ api ] );

	useEffect( () => {
		if ( open ) {
			setRows( null );
			load();
		}
	}, [ open, load ] );

	const retry = async ( row ) => {
		setBusy( row.attachment_id );
		try {
			const result = await api(
				`/storage/errors/${ row.attachment_id }/retry`,
				{ method: 'POST' }
			);
			toast.show( {
				variant: 'success',
				message: __( 'Retrying', 'editorialorbit' ),
			} );
			if ( result?.state === 'offloaded' ) {
				setRows( ( current ) =>
					( current || [] ).filter(
						( item ) => item.attachment_id !== row.attachment_id
					)
				);
			} else {
				await load();
			}
			onChanged?.();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( 0 );
		}
	};

	let body;
	if ( rows === null ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading files', 'editorialorbit' ) }
			/>
		);
	} else if ( error ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ error }
			</Banner>
		);
	} else if ( ! rows.length ) {
		body = (
			<EmptyState
				size="inline"
				message={ __( 'No errors.', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<ul className="eo-storage__errors">
				{ rows.map( ( row ) => (
					<li
						key={ row.attachment_id }
						className="eo-storage__error-row"
					>
						<div className="eo-storage__error-text">
							<span className="eo-storage__error-title">
								{ row.title ||
									sprintf(
										/* translators: %d: attachment ID. */
										__( 'File #%d', 'editorialorbit' ),
										row.attachment_id
									) }
							</span>
							<span className="eo-storage__error-message">
								{ row.message ||
									__(
										'Storage didn’t accept the file.',
										'editorialorbit'
									) }
								{ row.code && (
									<code className="eo-storage__code">
										{ row.code }
									</code>
								) }
							</span>
							<span className="eo-storage__error-meta">
								{ [
									sprintf(
										/* translators: %d: number of tries. */
										_n(
											'%d try',
											'%d tries',
											row.attempts || 0,
											'editorialorbit'
										),
										row.attempts || 0
									),
									row.error_at
										? sprintf(
												/* translators: %s: time of the last try. */
												__(
													'last %s',
													'editorialorbit'
												),
												checkedAt( row.error_at )
										  )
										: '',
								]
									.filter( Boolean )
									.join( ' · ' ) }
							</span>
						</div>
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === row.attachment_id }
							disabled={ busy !== 0 }
							aria-label={ sprintf(
								/* translators: %s: file name. */
								__( 'Retry %s', 'editorialorbit' ),
								row.title || String( row.attachment_id )
							) }
							onClick={ () => retry( row ) }
						>
							{ __( 'Retry', 'editorialorbit' ) }
						</Button>
					</li>
				) ) }
			</ul>
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Files that couldn’t be moved', 'editorialorbit' ) }
			description={ __(
				'These files stay on this server. Retry one after you fix the cause.',
				'editorialorbit'
			) }
			size="md"
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			{ body }
		</Dialog>
	);
}
