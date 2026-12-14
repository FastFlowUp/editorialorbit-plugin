/**
 * The **Library** tab of Choose featured image (SCR-WF-22): search (title, caption and, on
 * WordPress 6.9+, file name; debounced 300 ms), the folder filter seam (EO-LIB-001), a
 * grid of 24 images per page as a single-select listbox (arrow keys move, Enter or Space
 * selects), the pager and the WordPress media library link. Only the allowed image types
 * are listed; `wp/v2/media` only returns images the person can read.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	EmptyState,
	IconCheck,
	IconChevronLeft,
	IconChevronRight,
	IconExternal,
	Input,
	Skeleton,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { folderFilter } from './slots';
import { fromMedia, moveIndex, pageItems, tileName } from './model';

/** Search waits this long after the last key. */
const DEBOUNCE = 300;

/**
 * Tiles per row, read from the grid's columns.
 *
 * @param {HTMLElement|null} grid Grid.
 * @return {number} Columns.
 */
function columnsOf( grid ) {
	const template =
		grid && typeof window.getComputedStyle === 'function'
			? window.getComputedStyle( grid ).gridTemplateColumns
			: '';
	const count = String( template || '' )
		.split( ' ' )
		.filter( Boolean ).length;
	return count || 6;
}

/**
 * @param {Object}   props
 * @param {Object}   props.media        mediaCalls().
 * @param {string[]} props.types        Allowed MIME types.
 * @param {number}   [props.selectedId] The selected image.
 * @param {Function} props.onPick       `( image ) => void`.
 * @param {Function} [props.onUpload]   Switch to Upload (empty Library).
 * @param {string}   [props.adminBase]  Admin URL with a trailing slash.
 */
export function LibraryTab( {
	media,
	types,
	selectedId,
	onPick,
	onUpload,
	adminBase = '',
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ folder, setFolder ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
		total: 0,
		pages: 1,
	} );
	const [ active, setActive ] = useState( 0 );
	const grid = useRef( null );
	const Folder = folderFilter();

	// Debounce the search; a new search starts on page 1.
	useEffect( () => {
		const timer = setTimeout( () => {
			setQuery( search );
			setPage( 1 );
		}, DEBOUNCE );
		return () => clearTimeout( timer );
	}, [ search ] );

	const load = useCallback(
		async ( signal ) => {
			setState( ( previous ) => ( { ...previous, status: 'loading' } ) );
			try {
				const result = await media.list( {
					search: query,
					page,
					folder,
					signal,
				} );
				const items = ( result?.data || [] )
					.map( fromMedia )
					.filter(
						( image ) => image.id && types.includes( image.mime )
					);
				setState( {
					status: 'ready',
					items,
					total: result?.total ?? items.length,
					pages: Math.max( 1, result?.totalPages ?? 1 ),
				} );
				setActive( 0 );
			} catch ( error ) {
				if ( error?.name !== 'AbortError' ) {
					setState( {
						status: 'error',
						error,
						items: [],
						total: 0,
						pages: 1,
					} );
				}
			}
		},
		[ media, query, page, folder, types ]
	);

	useEffect( () => {
		const controller =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		load( controller?.signal );
		return () => controller?.abort();
	}, [ load ] );

	const focusTile = ( index ) => {
		setActive( index );
		grid.current?.querySelector( `[data-index="${ index }"]` )?.focus?.();
	};

	const onGridKey = ( event, index ) => {
		if ( event.key === 'Enter' || event.key === ' ' ) {
			event.preventDefault();
			onPick( state.items[ index ] );
			return;
		}
		const next = moveIndex(
			event.key,
			index,
			state.items.length,
			columnsOf( grid.current )
		);
		if ( next !== index ) {
			event.preventDefault();
			focusTile( next );
		}
	};

	let body;
	if ( state.status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button
						size="sm"
						variant="secondary"
						onClick={ () => load() }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ errorMessage(
					state.error,
					__(
						'Couldn’t load the Library. Try again.',
						'editorialorbit'
					)
				) }
			</Banner>
		);
	} else if ( state.status === 'loading' && ! state.items.length ) {
		body = (
			<div
				className="eo-featured-library__grid"
				aria-busy="true"
				aria-label={ __( 'Loading images…', 'editorialorbit' ) }
			>
				{ Array.from( { length: 12 }, ( _, index ) => (
					<Skeleton
						key={ index }
						variant="block"
						className="eo-featured-library__skeleton"
					/>
				) ) }
			</div>
		);
	} else if ( ! state.items.length && query ) {
		body = (
			<EmptyState
				size="inline"
				kind="filtered"
				message={ sprintf(
					/* translators: %s: what was searched for. */
					__( 'No images match “%s”.', 'editorialorbit' ),
					query
				) }
				action={
					<Button
						size="sm"
						variant="secondary"
						onClick={ () => setSearch( '' ) }
					>
						{ __( 'Clear search', 'editorialorbit' ) }
					</Button>
				}
			/>
		);
	} else if ( ! state.items.length ) {
		body = (
			<EmptyState
				size="inline"
				message={ __(
					'No images in the Library yet.',
					'editorialorbit'
				) }
				action={
					onUpload ? (
						<Button
							size="sm"
							variant="secondary"
							onClick={ onUpload }
						>
							{ __( 'Upload an image', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
		);
	} else {
		body = (
			<div
				ref={ grid }
				className="eo-featured-library__grid"
				role="listbox"
				aria-multiselectable="false"
				aria-label={ __( 'Images', 'editorialorbit' ) }
				aria-busy={ state.status === 'loading' || undefined }
			>
				{ state.items.map( ( image, index ) => {
					const selected = image.id === selectedId;
					return (
						<div
							key={ image.id }
							role="option"
							aria-selected={ selected }
							aria-label={ tileName( image ) }
							tabIndex={ index === active ? 0 : -1 }
							data-index={ index }
							className="eo-featured-library__tile"
							onClick={ () => {
								setActive( index );
								onPick( image );
							} }
							onKeyDown={ ( event ) => onGridKey( event, index ) }
						>
							<span className="eo-featured-library__frame">
								<img
									src={ image.thumb }
									alt=""
									loading="lazy"
									decoding="async"
								/>
								{ selected && (
									<span
										className="eo-featured-library__check"
										aria-hidden="true"
									>
										<IconCheck
											size={ 14 }
											strokeWidth={ 2.5 }
										/>
									</span>
								) }
							</span>
							<span
								className="eo-featured-library__title"
								aria-hidden="true"
							>
								{ image.title }
							</span>
						</div>
					);
				} ) }
			</div>
		);
	}

	return (
		<div className="eo-featured-library">
			<div className="eo-featured-library__bar">
				<Input
					variant="search"
					clearable
					width="wide"
					value={ search }
					onChange={ setSearch }
					placeholder={ __( 'Search images…', 'editorialorbit' ) }
					aria-label={ __( 'Search images', 'editorialorbit' ) }
				/>
				{ Folder && (
					<Folder
						value={ folder }
						onChange={ ( next ) => {
							setFolder( next || '' );
							setPage( 1 );
						} }
					/>
				) }
				{ state.status === 'ready' && (
					<span className="eo-featured-library__count">
						{ sprintf(
							/* translators: %s: number of images. */
							_n(
								'%s image',
								'%s images',
								state.total,
								'editorialorbit'
							),
							state.total.toLocaleString()
						) }
					</span>
				) }
			</div>
			{ body }
			<div className="eo-featured-library__foot">
				{ state.pages > 1 && (
					<nav
						className="eo-featured-library__pager"
						aria-label={ __( 'Pages', 'editorialorbit' ) }
					>
						<Button
							size="sm"
							variant="tertiary"
							disabled={ page <= 1 }
							aria-label={ __(
								'Previous page',
								'editorialorbit'
							) }
							icon={ IconChevronLeft }
							onClick={ () => setPage( page - 1 ) }
						/>
						{ pageItems( page, state.pages ).map(
							( item, index ) =>
								item === '…' ? (
									<span
										key={ `gap-${ index }` }
										aria-hidden="true"
									>
										…
									</span>
								) : (
									<Button
										key={ item }
										size="sm"
										variant={
											item === page
												? 'secondary'
												: 'tertiary'
										}
										aria-current={
											item === page ? 'page' : undefined
										}
										onClick={ () => setPage( item ) }
									>
										{ String( item ) }
									</Button>
								)
						) }
						<Button
							size="sm"
							variant="tertiary"
							disabled={ page >= state.pages }
							aria-label={ __( 'Next page', 'editorialorbit' ) }
							icon={ IconChevronRight }
							onClick={ () => setPage( page + 1 ) }
						/>
					</nav>
				) }
				<a
					className="eo-featured-library__wp"
					href={ `${ adminBase }upload.php` }
					target="_blank"
					rel="noreferrer"
				>
					{ __(
						'Open the WordPress media library',
						'editorialorbit'
					) }
					<IconExternal
						size={ 14 }
						className="eo-icon-inline"
						aria-hidden="true"
					/>
					<span className="eo-visually-hidden">
						{ __( '(opens in a new tab)', 'editorialorbit' ) }
					</span>
				</a>
			</div>
		</div>
	);
}
