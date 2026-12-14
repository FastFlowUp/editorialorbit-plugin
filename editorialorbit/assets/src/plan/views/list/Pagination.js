/**
 * The List footer (SCR-PLAN-03 "Pagination"): rows per page (25 / 50 / 100) and
 * "1–50 of 120" with previous and next.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	IconButton,
	IconChevronLeft,
	IconChevronRight,
	Select,
} from '@editorialorbit/ui';
import { PER_PAGE_OPTIONS, pageRange } from './listUrl';

/**
 * @param {Object}   props
 * @param {number}   props.paged     Page (from 1).
 * @param {number}   props.perPage   Rows per page.
 * @param {number}   props.total     Tasks in all.
 * @param {Function} props.onPage    Called with the new page.
 * @param {Function} props.onPerPage Called with the new rows per page.
 */
export function Pagination( { paged, perPage, total, onPage, onPerPage } ) {
	const { from, to, pages } = pageRange( paged, perPage, total );
	return (
		<nav
			className="eo-list-view__pages"
			aria-label={ __( 'Pages', 'editorialorbit' ) }
		>
			<Select
				variant="compact"
				size="sm"
				inlineLabel={ __( 'Rows per page', 'editorialorbit' ) }
				value={ String( perPage ) }
				options={ PER_PAGE_OPTIONS.map( ( count ) => ( {
					value: String( count ),
					label: String( count ),
				} ) ) }
				onChange={ ( value ) => onPerPage( parseInt( value, 10 ) ) }
			/>
			<span className="eo-list-view__range" aria-live="polite">
				{ sprintf(
					/* translators: 1: first row shown, 2: last row shown, 3: number of tasks. */
					__( '%1$d–%2$d of %3$d', 'editorialorbit' ),
					from,
					to,
					total
				) }
			</span>
			<span className="eo-list-view__page-buttons">
				<IconButton
					icon={ IconChevronLeft }
					size="sm"
					label={ __( 'Previous page', 'editorialorbit' ) }
					disabled={ paged <= 1 }
					onClick={ () => onPage( paged - 1 ) }
				/>
				<IconButton
					icon={ IconChevronRight }
					size="sm"
					label={ __( 'Next page', 'editorialorbit' ) }
					disabled={ paged >= pages }
					onClick={ () => onPage( paged + 1 ) }
				/>
			</span>
		</nav>
	);
}

export default Pagination;
