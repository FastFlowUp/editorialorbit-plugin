/**
 * A brief, read-only (SCR-BRF-02 body): the filled sections in template order (empty ones
 * hidden), the length meter against the target word count, the reference links (new tab)
 * where the template places them (at the end when it hides them, so nothing stored is lost)
 * and answers to sections no longer in the template. Text is rendered as text, never as
 * HTML (TC-BRF-001j).
 *
 * Kept free of loading and actions so the Gutenberg sidebar for detached posts (M1-T49)
 * can show the same brief.
 */
import { __ } from '@wordpress/i18n';
import {
	filledSections,
	linksIndex,
	otherSections,
	wordMeter,
	WORD_COUNT,
} from './model';
import { IconExternal } from '@editorialorbit/ui';

/**
 * The length meter (`role="meter"`, TC-BRF-002d).
 *
 * @param {Object} props
 * @param {Object} props.meter wordMeter().
 * @return {Element} Meter.
 */
function LengthMeter( { meter } ) {
	const share = Math.min( 100, ( meter.value / meter.max ) * 100 );
	return (
		<div className="eo-brief__meter">
			<div
				className="eo-brief__meter-track"
				role="meter"
				aria-label={ __( 'Length', 'editorialorbit' ) }
				aria-valuemin={ 0 }
				aria-valuemax={ meter.max }
				aria-valuenow={ meter.value }
				aria-valuetext={ meter.text }
				data-over={ meter.over || undefined }
			>
				<span
					className="eo-brief__meter-fill"
					style={ { inlineSize: `${ share }%` } }
				/>
			</div>
			<span className="eo-brief__meter-text">{ meter.text }</span>
		</div>
	);
}

/**
 * @param {Object}      props
 * @param {Object}      props.brief   Brief.
 * @param {number|null} [props.words] Words in the draft now; no meter without it.
 * @return {Element} The brief.
 */
export function BriefView( { brief, words = null } ) {
	const meter = words === null ? null : wordMeter( brief, words );
	const sections = filledSections( brief );
	const other = otherSections( brief );
	const links = brief.links || [];
	const at = linksIndex( brief.template );
	const before =
		at === -1
			? null
			: new Set(
					brief.template.sections
						.slice( 0, at )
						.map( ( section ) => section.key )
			  );
	const split = before
		? sections.filter( ( section ) => before.has( section.key ) ).length
		: sections.length;
	const renderSection = ( section ) => (
		<section key={ section.key } className="eo-brief__section">
			<h3 className="eo-brief__label">{ section.label }</h3>
			{ section.key === WORD_COUNT && meter ? (
				<LengthMeter meter={ meter } />
			) : (
				<p className="eo-brief__text">{ section.value }</p>
			) }
		</section>
	);

	return (
		<div className="eo-brief__sections">
			{ sections.slice( 0, split ).map( renderSection ) }
			{ links.length > 0 && (
				<section className="eo-brief__section">
					<h3 className="eo-brief__label">
						{ __( 'Reference links', 'editorialorbit' ) }
					</h3>
					<ul className="eo-brief__links">
						{ links.map( ( link, index ) => (
							<li
								// Links can repeat; their place in the list is their identity.
								// eslint-disable-next-line react/no-array-index-key
								key={ index }
							>
								<a
									href={ link.url }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ link.label || link.url }
									<span className="eo-visually-hidden">
										{ __(
											'(opens in a new tab)',
											'editorialorbit'
										) }
									</span>
									<IconExternal
										size={ 14 }
										className="eo-icon-inline"
										aria-hidden="true"
									/>
								</a>
							</li>
						) ) }
					</ul>
				</section>
			) }
			{ sections.slice( split ).map( renderSection ) }
			{ other.length > 0 && (
				<section className="eo-brief__section eo-brief__other">
					<h3 className="eo-brief__label">
						{ __(
							'Other (removed from template)',
							'editorialorbit'
						) }
					</h3>
					<dl className="eo-brief__other-list">
						{ other.map( ( section ) => (
							<div key={ section.key }>
								<dt>{ section.label }</dt>
								<dd className="eo-brief__text">
									{ section.value }
								</dd>
							</div>
						) ) }
					</dl>
				</section>
			) }
		</div>
	);
}

export default BriefView;
