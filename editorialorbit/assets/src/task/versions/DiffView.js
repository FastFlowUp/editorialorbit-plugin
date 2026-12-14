/**
 * The diff of two versions (M1-T84, SCR-WF-06 "Diff"): inline or side by side. Insertions
 * are `<ins>` (green), deletions `<del>` (red, struck through), so screen readers announce
 * them; text whose formatting changed is underlined with a dotted line and says so to
 * screen readers. Previous / Next change move focus from change to change.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, SegmentedControl } from '@editorialorbit/ui';

/**
 * Text with its marks as nested elements.
 *
 * @param {string}   text  Text.
 * @param {Object[]} marks Marks `{type, href?}`.
 * @return {any} Element.
 */
function withMarks( text, marks ) {
	let node = text;
	for ( const mark of [ ...( marks || [] ) ].reverse() ) {
		switch ( mark.type ) {
			case 'bold':
				node = <strong>{ node }</strong>;
				break;
			case 'italic':
				node = <em>{ node }</em>;
				break;
			case 'strike':
				node = <s>{ node }</s>;
				break;
			case 'underline':
				node = <u>{ node }</u>;
				break;
			case 'code':
				node = <code>{ node }</code>;
				break;
			case 'subscript':
				node = <sub>{ node }</sub>;
				break;
			case 'superscript':
				node = <sup>{ node }</sup>;
				break;
			case 'link':
				node = (
					<span className="eo-vdiff__link" title={ mark.href }>
						{ node }
					</span>
				);
				break;
			default:
				break;
		}
	}
	return node;
}

/**
 * Which segments a side shows: inline shows all; the older side leaves out insertions and
 * the newer side deletions.
 *
 * @param {Object[]} segments Segments.
 * @param {string}   side     `inline`, `older` or `newer`.
 * @return {Object[]} Segments.
 */
export function segmentsFor( segments, side ) {
	if ( side === 'older' ) {
		return segments.filter( ( segment ) => segment.op !== 'insert' );
	}
	if ( side === 'newer' ) {
		return segments.filter( ( segment ) => segment.op !== 'delete' );
	}
	return segments;
}

/**
 * Inline segments as elements.
 *
 * @param {Object}   props
 * @param {Object[]} props.segments Segments (no cell separators).
 * @param {string}   props.side     `inline`, `older` or `newer`.
 * @return {any[]} Elements.
 */
function Segments( { segments, side } ) {
	return segments.map( ( segment, index ) => {
		const key = `${ index }-${ segment.op }`;
		if ( segment.br ) {
			if ( segment.op === 'equal' ) {
				return <br key={ key } />;
			}
			const Tag = segment.op === 'insert' ? 'ins' : 'del';
			return (
				<Tag key={ key } className="eo-vdiff__break">
					<span className="eo-visually-hidden">
						{ __( 'line break', 'editorialorbit' ) }
					</span>
					<br />
				</Tag>
			);
		}
		if ( segment.op === 'insert' ) {
			return (
				<ins key={ key }>
					{ withMarks( segment.text, segment.marks ) }
				</ins>
			);
		}
		if ( segment.op === 'delete' ) {
			return (
				<del key={ key }>
					{ withMarks( segment.text, segment.marks ) }
				</del>
			);
		}
		if ( segment.op === 'format' ) {
			const marks = side === 'older' ? segment.before : segment.marks;
			return (
				<span key={ key } className="eo-vdiff__format">
					{ withMarks( segment.text, marks ) }
					<span className="eo-visually-hidden">
						{ __( '(formatting changed)', 'editorialorbit' ) }
					</span>
				</span>
			);
		}
		return (
			<span key={ key }>
				{ withMarks( segment.text, segment.marks ) }
			</span>
		);
	} );
}

/**
 * A table row's segments split into cells at the separators the side keeps.
 *
 * @param {Object[]} segments Segments.
 * @return {Object[][]} Cells.
 */
export function splitCells( segments ) {
	const cells = [ [] ];
	for ( const segment of segments ) {
		if ( segment.sep ) {
			cells.push( [] );
		} else {
			cells[ cells.length - 1 ].push( segment );
		}
	}
	return cells;
}

/**
 * How a block is named in "Paragraph → Heading 2".
 *
 * @param {Object} block Block.
 * @return {string} Name.
 */
export function blockName( block ) {
	let name;
	switch ( block.type ) {
		case 'heading':
			name = sprintf(
				/* translators: %d: heading level. */
				__( 'Heading %d', 'editorialorbit' ),
				Number( block.attrs?.level ) || 2
			);
			break;
		case 'codeBlock':
			name = __( 'Code', 'editorialorbit' );
			break;
		case 'title':
			name = __( 'Title', 'editorialorbit' );
			break;
		default:
			name = __( 'Paragraph', 'editorialorbit' );
	}
	const types = block.context.map( ( entry ) => entry.type );
	if ( types.includes( 'orderedList' ) || types.includes( 'bulletList' ) ) {
		const ordered =
			types.lastIndexOf( 'orderedList' ) >
			types.lastIndexOf( 'bulletList' );
		name = sprintf(
			/* translators: 1: "Numbered list" or "Bulleted list", 2: block name. */
			__( '%1$s · %2$s', 'editorialorbit' ),
			ordered
				? __( 'Numbered list', 'editorialorbit' )
				: __( 'Bulleted list', 'editorialorbit' ),
			name
		);
	}
	if ( types.includes( 'blockquote' ) ) {
		name = sprintf(
			/* translators: %s: block name. */
			__( 'Quote · %s', 'editorialorbit' ),
			name
		);
	}
	return name;
}

const ATTR_NAMES = {
	alt: () => __( 'Alt text', 'editorialorbit' ),
	caption: () => __( 'Caption', 'editorialorbit' ),
	title: () => __( 'Title', 'editorialorbit' ),
	width: () => __( 'Width', 'editorialorbit' ),
	height: () => __( 'Height', 'editorialorbit' ),
	provider: () => __( 'Provider', 'editorialorbit' ),
	type: () => __( 'Type', 'editorialorbit' ),
};

/**
 * "Alt text: “a” → “b”".
 *
 * @param {{name: string, before: any, after: any}} change Change.
 * @return {string} Text.
 */
export function attrChangeText( change ) {
	const label = ATTR_NAMES[ change.name ]?.() || change.name;
	const show = ( value ) => {
		if ( value === null || value === '' ) {
			return __( '(none)', 'editorialorbit' );
		}
		const text =
			typeof value === 'object'
				? JSON.stringify( value )
				: String( value );
		return `“${ text.length > 80 ? `${ text.slice( 0, 79 ) }…` : text }”`;
	};
	return sprintf(
		/* translators: 1: attribute, 2: old value, 3: new value. */
		__( '%1$s: %2$s → %3$s', 'editorialorbit' ),
		label,
		show( change.before ),
		show( change.after )
	);
}

/**
 * An image, embed, HTML block or separator.
 *
 * @param {Object} props
 * @param {Object} props.block Atom block.
 */
function Atom( { block } ) {
	const { attrs } = block;
	if ( block.type === 'horizontalRule' ) {
		return (
			<hr
				className="eo-vdiff__rule"
				aria-label={ __( 'Separator', 'editorialorbit' ) }
			/>
		);
	}
	if ( block.type === 'image' ) {
		return (
			<figure className="eo-vdiff__figure">
				{ attrs.src ? (
					<img
						src={ attrs.src }
						alt={ attrs.alt || '' }
						loading="lazy"
					/>
				) : (
					<span>{ __( 'Image', 'editorialorbit' ) }</span>
				) }
				{ attrs.caption && <figcaption>{ attrs.caption }</figcaption> }
			</figure>
		);
	}
	if ( block.type === 'embed' ) {
		return (
			<p className="eo-vdiff__embed">
				{ sprintf(
					/* translators: %s: embedded URL. */
					__( 'Embed: %s', 'editorialorbit' ),
					attrs.url || ''
				) }
			</p>
		);
	}
	if ( block.type === 'shortcode' || block.type === 'wpBlock' ) {
		return (
			<p className="eo-vdiff__embed">
				{ block.type === 'shortcode'
					? sprintf(
							/* translators: %s: shortcode text. */
							__( 'Shortcode: %s', 'editorialorbit' ),
							attrs.text || ''
					  )
					: sprintf(
							/* translators: %s: block name, e.g. acme/carousel. */
							__( 'Block: %s', 'editorialorbit' ),
							attrs.name || ''
					  ) }
			</p>
		);
	}
	if ( block.type === 'gallery' || block.type === 'video' ) {
		const count = Array.isArray( attrs.images ) ? attrs.images.length : 0;
		return (
			<p className="eo-vdiff__embed">
				{ block.type === 'gallery'
					? sprintf(
							/* translators: %d: number of images. */
							_n(
								'Gallery of %d image',
								'Gallery of %d images',
								count,
								'editorialorbit'
							),
							count
					  )
					: sprintf(
							/* translators: %s: video address. */
							__( 'Video: %s', 'editorialorbit' ),
							attrs.src || ''
					  ) }
			</p>
		);
	}
	if ( block.type === 'htmlBlock' ) {
		return (
			<pre className="eo-vdiff__html">
				<code>{ attrs.html || '' }</code>
			</pre>
		);
	}
	return <p className="eo-vdiff__embed">{ block.type }</p>;
}

/**
 * A block's own markup with the segments of one side.
 *
 * @param {Object}   props
 * @param {Object}   props.block    The block (its type, context and marker).
 * @param {Object[]} props.segments Segments to show (text blocks and rows).
 * @param {string}   props.side     `inline`, `older` or `newer`.
 */
function BlockBody( { block, segments, side } ) {
	if ( block.kind === 'atom' ) {
		return <Atom block={ block } />;
	}
	if ( block.kind === 'row' ) {
		const cells = splitCells( segmentsFor( segments, side ) );
		return (
			<div
				className="eo-vdiff__row"
				data-header={
					block.cells?.every( ( cell ) => cell.header ) || undefined
				}
			>
				{ cells.map( ( cell, index ) => (
					<div className="eo-vdiff__cell" key={ index }>
						<Segments segments={ cell } side={ side } />
					</div>
				) ) }
			</div>
		);
	}
	const shown = segmentsFor( segments, side );
	const body = <Segments segments={ shown } side={ side } />;
	switch ( block.type ) {
		case 'title':
			return <p className="eo-vdiff__title">{ body }</p>;
		case 'heading':
			return (
				<p
					className="eo-vdiff__heading"
					data-level={ Number( block.attrs?.level ) || 2 }
				>
					{ body }
				</p>
			);
		case 'codeBlock':
			return (
				<pre className="eo-vdiff__code">
					<code>{ body }</code>
				</pre>
			);
		default:
			return <p>{ body }</p>;
	}
}

/**
 * A block in its wrappers: indented for lists and quotes, with its bullet or number.
 *
 * @param {Object}   props
 * @param {Object}   props.block    Block.
 * @param {Object[]} props.segments Segments.
 * @param {string}   props.side     Side.
 * @param {string}   [props.wrap]   `ins` or `del` around atoms that were added or removed.
 */
function Block( { block, segments, side, wrap } ) {
	const types = block.context.map( ( entry ) => entry.type );
	const depth = types.filter(
		( type ) =>
			type === 'bulletList' ||
			type === 'orderedList' ||
			type === 'blockquote'
	).length;
	let body = (
		<BlockBody block={ block } segments={ segments } side={ side } />
	);
	if ( wrap && block.kind === 'atom' ) {
		const Tag = wrap;
		body = <Tag className="eo-vdiff__atom-change">{ body }</Tag>;
	}
	return (
		<div
			className="eo-vdiff__content"
			data-quote={ types.includes( 'blockquote' ) || undefined }
			style={ depth ? { '--eo-vdiff-depth': depth } : undefined }
		>
			{ block.marker && (
				<span className="eo-vdiff__marker" aria-hidden="true">
					{ block.marker }
				</span>
			) }
			{ body }
		</div>
	);
}

/**
 * What changed besides the text: "Paragraph → Heading 2", attribute changes, replaced.
 *
 * @param {Object} props
 * @param {Object} props.entry Diff block.
 */
function ChangeNote( { entry } ) {
	const notes = [];
	if ( entry.op === 'replaced' ) {
		notes.push(
			entry.before.type === 'image'
				? __( 'Image replaced', 'editorialorbit' )
				: __( 'Replaced', 'editorialorbit' )
		);
	}
	if ( entry.retyped ) {
		const before = blockName( entry.before );
		const after = blockName( entry.after );
		notes.push(
			before === after
				? __( 'Block settings changed', 'editorialorbit' )
				: sprintf(
						/* translators: 1: old block type, 2: new block type. */
						__( '%1$s → %2$s', 'editorialorbit' ),
						before,
						after
				  )
		);
	}
	for ( const change of entry.attrs || [] ) {
		notes.push( attrChangeText( change ) );
	}
	if ( ! notes.length ) {
		return null;
	}
	return <p className="eo-vdiff__note">{ notes.join( ' · ' ) }</p>;
}

/**
 * The two sides of an entry, for side by side.
 *
 * @param {Object} entry Diff block.
 * @return {{older: any, newer: any}} Elements (null for an empty side).
 */
function sideBySide( entry ) {
	const older =
		entry.op === 'added' ? null : (
			<Block
				block={ entry.before }
				segments={ entry.segments || [] }
				side="older"
				wrap={
					entry.op === 'removed' || entry.op === 'replaced'
						? 'del'
						: ''
				}
			/>
		);
	const newer =
		entry.op === 'removed' ? null : (
			<Block
				block={ entry.after }
				segments={ entry.segments || [] }
				side="newer"
				wrap={
					entry.op === 'added' || entry.op === 'replaced' ? 'ins' : ''
				}
			/>
		);
	return { older, newer };
}

/**
 * An entry inline: one block, or the old and new atom for a replaced one.
 *
 * @param {Object} props
 * @param {Object} props.entry Diff block.
 */
function InlineEntry( { entry } ) {
	if ( entry.op === 'replaced' ) {
		return (
			<>
				<Block
					block={ entry.before }
					segments={ [] }
					side="older"
					wrap="del"
				/>
				<Block
					block={ entry.after }
					segments={ [] }
					side="newer"
					wrap="ins"
				/>
			</>
		);
	}
	if ( entry.op === 'removed' ) {
		return (
			<Block
				block={ entry.before }
				segments={ entry.segments || [] }
				side="inline"
				wrap="del"
			/>
		);
	}
	return (
		<Block
			block={ entry.after }
			segments={ entry.segments || [] }
			side="inline"
			wrap={ entry.op === 'added' ? 'ins' : '' }
		/>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.diff         diffDocs() result.
 * @param {string}   props.mode         `inline` or `side`.
 * @param {Function} props.onModeChange Mode picked.
 * @param {string}   props.olderName    "v13".
 * @param {string}   props.newerName    "Current text".
 */
export function DiffView( { diff, mode, onModeChange, olderName, newerName } ) {
	const root = useRef( null );
	const [ active, setActive ] = useState( -1 );
	const { stats } = diff;

	// A new comparison starts before its first change.
	useEffect( () => setActive( -1 ), [ diff ] );

	const go = ( index ) => {
		const target = root.current?.querySelector(
			`[data-change="${ index }"]`
		);
		if ( ! target ) {
			return;
		}
		setActive( index );
		target.scrollIntoView?.( { block: 'center', behavior: 'smooth' } );
		target.focus( { preventScroll: true } );
	};

	let change = 0;
	const rows = diff.blocks.map( ( entry, index ) => {
		const changed = entry.op !== 'equal';
		const number = changed ? change++ : -1;
		const attrs = changed
			? {
					'data-change': number,
					'data-active': number === active || undefined,
					tabIndex: -1,
			  }
			: {};
		const className = `eo-vdiff__block eo-vdiff__block--${ entry.op }`;
		if ( mode === 'side' ) {
			const { older, newer } = sideBySide( entry );
			return (
				<div className={ className } key={ index } { ...attrs }>
					<div
						className="eo-vdiff__side"
						data-empty={ ! older || undefined }
					>
						{ older }
					</div>
					<div
						className="eo-vdiff__side"
						data-empty={ ! newer || undefined }
					>
						{ newer }
						<ChangeNote entry={ entry } />
					</div>
				</div>
			);
		}
		return (
			<div className={ className } key={ index } { ...attrs }>
				<InlineEntry entry={ entry } />
				<ChangeNote entry={ entry } />
			</div>
		);
	} );

	return (
		<div className="eo-vdiff" data-mode={ mode }>
			<div className="eo-vdiff__bar">
				<span className="eo-vdiff__stat eo-vdiff__stat--added">
					{ sprintf(
						/* translators: %d: words added. */
						_n(
							'+%d word',
							'+%d words',
							stats.wordsAdded,
							'editorialorbit'
						),
						stats.wordsAdded
					) }
				</span>
				<span className="eo-vdiff__stat eo-vdiff__stat--removed">
					{ sprintf(
						/* translators: %d: words removed. */
						_n(
							'−%d word',
							'−%d words',
							stats.wordsRemoved,
							'editorialorbit'
						),
						stats.wordsRemoved
					) }
				</span>
				<span className="eo-vdiff__stat">
					{ sprintf(
						/* translators: %d: number of changes. */
						_n(
							'%d change',
							'%d changes',
							stats.changes,
							'editorialorbit'
						),
						stats.changes
					) }
				</span>
				<span className="eo-vdiff__grow" />
				<SegmentedControl
					label={ __( 'Show changes', 'editorialorbit' ) }
					size="sm"
					value={ mode }
					onChange={ onModeChange }
					options={ [
						{
							value: 'inline',
							label: __( 'Inline', 'editorialorbit' ),
						},
						{
							value: 'side',
							label: __( 'Side by side', 'editorialorbit' ),
						},
					] }
				/>
				<Button
					size="sm"
					variant="secondary"
					disabled={ active <= 0 }
					onClick={ () => go( active - 1 ) }
				>
					{ __( 'Previous', 'editorialorbit' ) }
				</Button>
				<Button
					size="sm"
					variant="secondary"
					disabled={ active >= stats.changes - 1 }
					onClick={ () => go( active + 1 ) }
				>
					{ __( 'Next change', 'editorialorbit' ) }
				</Button>
			</div>
			<p className="eo-visually-hidden" aria-live="polite">
				{ active >= 0
					? sprintf(
							/* translators: 1: change number, 2: number of changes. */
							__( 'Change %1$d of %2$d', 'editorialorbit' ),
							active + 1,
							stats.changes
					  )
					: '' }
			</p>
			{ mode === 'side' && (
				<div className="eo-vdiff__heads" aria-hidden="true">
					<span>{ olderName }</span>
					<span>{ newerName }</span>
				</div>
			) }
			{ stats.changes === 0 ? (
				<p className="eo-vdiff__same">
					{ sprintf(
						/* translators: 1: version name, 2: version name. */
						__( '%1$s and %2$s are the same.', 'editorialorbit' ),
						olderName,
						newerName
					) }
				</p>
			) : null }
			<div className="eo-vdiff__doc" ref={ root }>
				{ rows }
			</div>
		</div>
	);
}
