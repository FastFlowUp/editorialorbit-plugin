/**
 * Brand rules in the Write tab (EO-SET-015, M3-T35): words on the Brand rules list are
 * underlined in the draft with the reason (no AI call, works with AI off), and a quiet line
 * above the strip says how many there are, with **Show** to jump to the first one.
 *
 * After Submit for review, Complete or Approve, the answer's `warnings.blocked_terms[]` opens
 * a short warning listing the matches (WarningHost.js).
 *
 * Loaded on the task page after `editorialorbit-task`; registers through
 * `window.editorialOrbit.write.registerLine` (or its queue).
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@editorialorbit/ui';
import { mount } from '@editorialorbit/ui/wp';
import { apiFromBoot } from '../common/api';
import { docText, findTerms, runAction } from './matches';
import { WarningHost, showBlockedTerms } from './WarningHost';
import './brand-rules-editor.scss';

let cache = null;

/**
 * The list, read once per page.
 *
 * @return {Promise<Array>} Terms.
 */
function loadTerms() {
	if ( ! cache ) {
		cache = apiFromBoot()( '/brand-rules/blocked-terms?all=1' ).catch(
			() => []
		);
	}
	return cache;
}

/**
 * The line and the underlines.
 *
 * @param {Object} props
 * @param {Object} props.doc    Live doc.
 * @param {Object} props.editor Editor API.
 */
function BlockedTermsLine( { doc, editor } ) {
	const [ terms, setTerms ] = useState( [] );
	useEffect( () => {
		let alive = true;
		loadTerms().then(
			( rows ) => alive && setTerms( Array.isArray( rows ) ? rows : [] )
		);
		return () => {
			alive = false;
		};
	}, [] );

	useEffect( () => {
		if ( ! editor?.setHighlights ) {
			return undefined;
		}
		editor.setHighlights(
			'blocked',
			terms.map( ( row ) => ( {
				text: row.term,
				wholeWord: true,
				title: [
					row.reason ||
						__( 'On the Brand rules list', 'editorialorbit' ),
					row.replacement
						? sprintf(
								/* translators: %s: the better word. */
								__( 'Write: %s', 'editorialorbit' ),
								row.replacement
						  )
						: '',
				]
					.filter( Boolean )
					.join( ' · ' ),
			} ) )
		);
		return () => editor.setHighlights?.( 'blocked', [] );
	}, [ editor, terms ] );

	const found = useMemo(
		() => ( terms.length ? findTerms( docText( doc ), terms ) : [] ),
		[ doc, terms ]
	);
	if ( ! found.length ) {
		return null;
	}
	return (
		<p className="eo-brand-line">
			<span className="eo-brand-line__mark" aria-hidden="true" />
			<span>
				{ sprintf(
					/* translators: 1: number of words, 2: the words. */
					_n(
						'%1$d word to avoid: %2$s',
						'%1$d words to avoid: %2$s',
						found.length,
						'editorialorbit'
					),
					found.length,
					found.map( ( row ) => `“${ row.quote }”` ).join( ', ' )
				) }
			</span>
			{ editor?.revealText && (
				<Button
					variant="tertiary"
					size="sm"
					onClick={ () =>
						editor.revealText( found[ 0 ].quote, {
							wholeWord: true,
						} )
					}
				>
					{ __( 'Show', 'editorialorbit' ) }
				</Button>
			) }
		</p>
	);
}

const line = {
	key: 'brand-rules',
	order: 20,
	render: ( props ) => <BlockedTermsLine { ...props } />,
};
const write = ( window.editorialOrbit = window.editorialOrbit || {} ).write;
if ( typeof write?.registerLine === 'function' ) {
	write.registerLine( line );
} else {
	window.editorialOrbit.write = {
		...( write || {} ),
		lineQueue: [ ...( write?.lineQueue || [] ), line ],
	};
}

apiFetch.use( ( options, next ) => {
	const action = runAction( options );
	const result = next( options );
	if ( ! action || options.parse === false ) {
		return result;
	}
	return result.then( ( answer ) => {
		const lines = answer?.warnings?.blocked_terms;
		if ( Array.isArray( lines ) && lines.length ) {
			window.setTimeout( () => showBlockedTerms( lines, action ), 0 );
		}
		return answer;
	} );
} );

const hostNode = document.createElement( 'div' );
hostNode.className = 'eo-brand-warning-host';
document.body.appendChild( hostNode );
mount( hostNode, <WarningHost /> );
