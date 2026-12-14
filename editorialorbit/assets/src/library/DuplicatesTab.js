/**
 * Library › Duplicates (SCR-LIB-04; EO-LIB-006, TC-LIB-006d, 006f, 006g, 006h): groups of
 * files with the same contents. Each group is a fieldset: choose the file to keep, then
 * "Merge 3 files into dashboard-hero.png" repoints posts to it and trashes the others after
 * a confirm. While older media is still being hashed the tab says how far it got.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	EmptyState,
	ProgressBar,
	RadioGroup,
	SkeletonText,
	useConfirm,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, intHeader } from '../common/api';
import { shortDate } from '../common/dates';
import {
	defaultKeep,
	fileName,
	hashProgress,
	isForbidden,
	mergeBlocked,
	mergeLabel,
	usedIn,
} from './model';
import { FileTypeTile } from './FileTypeTile';

const PER_PAGE = 20;
/** How often the list is read again while hashing runs. */
export const HASH_POLL_MS = 10000;

/**
 * One group.
 *
 * @param {Object}   props
 * @param {Object}   props.group   `{sha256, attachments}`.
 * @param {number}   props.number  Group number, from 1.
 * @param {Function} props.onMerge `( group, keepId ) => Promise`.
 */
function Group( { group, number, onMerge } ) {
	const dates = useDateAdapter();
	const [ keep, setKeep ] = useState( () => defaultKeep( group ) );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const files = group.attachments || [];
	const blocked = mergeBlocked( group, keep );
	const legend = sprintf(
		/* translators: 1: group number, 2: "3 files". */
		__( 'Group %1$d · %2$s', 'editorialorbit' ),
		number,
		sprintf(
			/* translators: %d: number of files. */
			_n( '%d file', '%d files', files.length, 'editorialorbit' ),
			files.length
		)
	);

	const merge = async () => {
		setBusy( true );
		setError( '' );
		try {
			await onMerge( group, keep );
		} catch ( failure ) {
			if ( failure ) {
				setError( errorMessage( failure ) );
			}
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card as="section" className="eo-library__group" padding="md">
			<fieldset className="eo-library__group-set">
				<legend className="eo-library__group-title">{ legend }</legend>
				{ error && <Banner kind="error">{ error }</Banner> }
				<RadioGroup
					variant="card"
					className="eo-library__dups"
					value={ String( keep ) }
					onChange={ ( next ) => setKeep( Number( next ) ) }
					options={ files.map( ( file ) => ( {
						value: String( file.id ),
						label: (
							<span className="eo-library__dup">
								{ file.thumb ? (
									<span
										className="eo-library__dup-thumb"
										aria-hidden="true"
									>
										<img
											src={ file.thumb }
											alt=""
											loading="lazy"
										/>
									</span>
								) : (
									<FileTypeTile
										mime={ file.mime }
										name={ fileName( file ) }
										size="lg"
									/>
								) }
								<span className="eo-library__dup-file">
									{ fileName( file ) }
								</span>
								{ keep === file.id && (
									<Badge tone="ok">
										{ __( 'Keep', 'editorialorbit' ) }
									</Badge>
								) }
							</span>
						),
						description: [
							usedIn( file.usage_count ),
							file.uploaded_at
								? sprintf(
										/* translators: %s: upload date. */
										__( 'uploaded %s', 'editorialorbit' ),
										shortDate( dates, file.uploaded_at )
								  )
								: '',
						]
							.filter( Boolean )
							.join( ' · ' ),
					} ) ) }
				/>
				<div className="eo-library__group-foot">
					<Button
						variant="secondary"
						loading={ busy }
						disabled={ Boolean( blocked ) }
						disabledReason={ blocked || undefined }
						onClick={ merge }
					>
						{ mergeLabel( group, keep ) }
					</Button>
				</div>
			</fieldset>
		</Card>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api         REST client.
 * @param {Function} props.onForbidden The person can't manage the library: hide the tab.
 */
export function DuplicatesTab( { api, onForbidden } ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ state, setState ] = useState( {
		groups: null,
		total: 0,
		hashed: 0,
		hashTotal: 0,
	} );
	const [ page, setPage ] = useState( 1 );
	const [ error, setError ] = useState( '' );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const found = await api.list( '/duplicates', {
				query: { page, per_page: PER_PAGE },
			} );
			setState( {
				groups: found.data,
				total: found.total,
				hashed: intHeader( found.headers, 'X-EO-Hashed', 0 ),
				hashTotal: intHeader( found.headers, 'X-EO-Hash-Total', 0 ),
			} );
		} catch ( failure ) {
			if ( isForbidden( failure ) ) {
				onForbidden();
				return;
			}
			setState( ( current ) => ( { ...current, groups: [] } ) );
			setError( errorMessage( failure ) );
		}
	}, [ api, page, onForbidden ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const hashing = hashProgress( state.hashed, state.hashTotal );
	useEffect( () => {
		if ( ! hashing.running ) {
			return undefined;
		}
		const timer = window.setTimeout( load, HASH_POLL_MS );
		return () => window.clearTimeout( timer );
	}, [ hashing.running, state.hashed, load ] );

	const merge = async ( group, keepId ) => {
		const ok = await confirm( {
			title: `${ mergeLabel( group, keepId ) }?`,
			description: __(
				'Posts that use the other files will use this one instead. The other files go to the Trash.',
				'editorialorbit'
			),
			confirmLabel: __( 'Merge files', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			// Nothing to show in the group.
			throw null; // eslint-disable-line no-throw-literal
		}
		await api( `/duplicates/${ group.sha256 }/merge`, {
			method: 'POST',
			data: { keep_id: keepId },
		} );
		toast.show( {
			variant: 'success',
			message: __( 'Files merged', 'editorialorbit' ),
		} );
		setState( ( current ) => ( {
			...current,
			groups: ( current.groups || [] ).filter(
				( item ) => item.sha256 !== group.sha256
			),
			total: Math.max( 0, current.total - 1 ),
		} ) );
	};

	const pages = Math.max( 1, Math.ceil( state.total / PER_PAGE ) );

	let body;
	if ( state.groups === null ) {
		body = (
			<div className="eo-library__groups">
				{ [ 0, 1 ].map( ( key ) => (
					<Card key={ key }>
						<SkeletonText
							lines={ 3 }
							label={
								key === 0
									? __(
											'Loading duplicates',
											'editorialorbit'
									  )
									: undefined
							}
						/>
					</Card>
				) ) }
			</div>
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
	} else if ( ! state.groups.length ) {
		body = (
			<EmptyState
				size="page"
				kind="done"
				illustration="all-caught-up"
				message={ __( 'No duplicates found.', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<div className="eo-library__groups">
				<p className="eo-library__muted">
					{ sprintf(
						/* translators: %s: number of groups. */
						_n(
							'%s group of identical files. Choose the one to keep in each.',
							'%s groups of identical files. Choose the one to keep in each.',
							state.total,
							'editorialorbit'
						),
						new Intl.NumberFormat().format( state.total )
					) }
				</p>
				{ state.groups.map( ( group, index ) => (
					<Group
						key={ group.sha256 }
						group={ group }
						number={ ( page - 1 ) * PER_PAGE + index + 1 }
						onMerge={ merge }
					/>
				) ) }
				{ pages > 1 && (
					<div className="eo-library__pager">
						<Button
							variant="secondary"
							size="sm"
							disabled={ page <= 1 }
							onClick={ () => setPage( page - 1 ) }
						>
							{ __( 'Previous', 'editorialorbit' ) }
						</Button>
						<span className="eo-library__muted">
							{ sprintf(
								/* translators: 1: page number, 2: number of pages. */
								__( 'Page %1$d of %2$d', 'editorialorbit' ),
								page,
								pages
							) }
						</span>
						<Button
							variant="secondary"
							size="sm"
							disabled={ page >= pages }
							onClick={ () => setPage( page + 1 ) }
						>
							{ __( 'Next', 'editorialorbit' ) }
						</Button>
					</div>
				) }
			</div>
		);
	}

	return (
		<div className="eo-library__duplicates">
			{ hashing.running && (
				<div className="eo-library__hashing">
					<span className="eo-library__muted">{ hashing.text }</span>
					<ProgressBar
						label={ __(
							'Hashing existing media',
							'editorialorbit'
						) }
						value={ hashing.value }
						max={ hashing.max }
						size="sm"
						className="eo-library__hash-bar"
					/>
				</div>
			) }
			{ body }
		</div>
	);
}
