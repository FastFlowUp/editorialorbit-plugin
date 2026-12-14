/**
 * The SEO panel beside the draft (EO-WF-029, M1-T88; SCR-WF-05 editor strip, words from
 * ux-guidelines §3 and SCR-WF-09): Search title and Search description with length counters,
 * Focus keyphrase; "Shared on social media" (Open Graph title and description); "More
 * options" with Web address (slug), Original page (canonical) and Excerpt (R104).
 *
 * Loaded as the `task-seo` chunk the first time the panel opens. Values go to the Write tab
 * (`onFieldsChange`), which saves them with the text: `PUT /tasks/{id}/content` `seo` (the
 * whole object, the server replaces it) and `excerpt`. A canonical that isn't a full
 * http(s) address stays here with an error and isn't sent, so it can't block the text's
 * save. When the server removes query parameters (`removed_canonical_params`) the Write tab
 * says which and the field shows the address it kept.
 *
 * On top: the SEO and readability scores and checks (SCR-WF-13, EO-WF-033, M3-T38) from the
 * Write tab's `yoastseo` worker (seo-analysis/).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Fold, FormField, Input, Textarea } from '@editorialorbit/ui';
import { removedParamsText } from './seo-model';
import { SeoChecks } from './seo-analysis/SeoChecks';
import { GeoChecks } from './seo-analysis/GeoChecks';

/** Counters: past these, search engines usually cut the text (TC-WF-029). */
export const TITLE_LIMIT = 60;
export const DESCRIPTION_LIMIT = 155;

/** The server's hard limits (ContentService::SEO_TEXT, EXCERPT_MAX). */
const MAX = { title: 200, description: 500, focus_keyword: 100 };
const EXCERPT_MAX = 2000;
const NONE = [];

/**
 * Whether a canonical can be sent: empty, or a full http(s) address.
 *
 * @param {string} value Canonical.
 * @return {boolean} Valid.
 */
export function validCanonical( value ) {
	const trimmed = String( value || '' ).trim();
	if ( ! trimmed ) {
		return true;
	}
	try {
		return [ 'http:', 'https:' ].includes( new URL( trimmed ).protocol );
	} catch {
		return false;
	}
}

/**
 * The panel's values from the content's `seo`.
 *
 * @param {Object} seo `seo` of `GET /tasks/{id}/content`.
 * @return {Object} Values.
 */
function fromSeo( seo = {} ) {
	return {
		title: seo.title || '',
		description: seo.description || '',
		focus_keyword: seo.focus_keyword || '',
		slug: seo.slug || '',
		canonical: seo.canonical || '',
		og: {
			...( seo.og || {} ),
			title: seo.og?.title || '',
			description: seo.og?.description || '',
		},
	};
}

/**
 * Help under a counted field once it's past the limit.
 *
 * @param {string} value Text.
 * @param {number} limit Limit.
 * @return {string|undefined} Help.
 */
function overHelp( value, limit ) {
	return value.length > limit
		? sprintf(
				/* translators: %d: number of characters. */
				__(
					'Search engines usually cut this after %d characters.',
					'editorialorbit'
				),
				limit
		  )
		: undefined;
}

/**
 * @param {Object}   props
 * @param {Object}   props.fields         `{seo, excerpt, removed}` from the Write tab.
 * @param {Function} props.onFieldsChange `( {seo} | {excerpt} ) => void`.
 * @param {boolean}  props.editable       Whether the text can be edited.
 * @param {Object}   [props.seoAnalysis]  `useSeoAnalysis()` state from the Write tab.
 * @param {Object}   [props.editor]       The editor API (highlights, reveal).
 * @param {Object}   [props.task]         Task (AI search readiness, M4-T37).
 * @param {Function} [props.api]          REST client.
 * @param {*}        [props.doc]          Live doc (reloads the readiness score).
 * @return {Element} Panel.
 */
export default function SeoPanel( {
	fields,
	onFieldsChange,
	editable,
	seoAnalysis,
	editor,
	task,
	api,
	doc,
} ) {
	const [ values, setValues ] = useState( () => fromSeo( fields?.seo ) );
	const [ excerpt, setExcerpt ] = useState( fields?.excerpt || '' );
	const sent = useRef( fields?.seo?.canonical || '' );
	const removed = fields?.removed || NONE;
	const readOnly = ! editable;

	// The server kept the canonical without some parameters: show what it kept.
	const kept = fields?.seo?.canonical || '';
	useEffect( () => {
		if ( removed.length ) {
			sent.current = kept;
			setValues( ( previous ) => ( { ...previous, canonical: kept } ) );
		}
	}, [ removed, kept ] );

	const canonicalOk = validCanonical( values.canonical );

	const update = ( patch ) => {
		const next = { ...values, ...patch };
		setValues( next );
		if ( validCanonical( next.canonical ) ) {
			sent.current = next.canonical.trim();
		}
		onFieldsChange?.( { seo: { ...next, canonical: sent.current } } );
	};
	const updateOg = ( patch ) => update( { og: { ...values.og, ...patch } } );

	const text = ( key, label, { limit, help, multiline } = {} ) => {
		const Control = multiline ? Textarea : Input;
		return (
			<FormField
				label={ label }
				help={ ( limit && overHelp( values[ key ], limit ) ) || help }
				counter={
					limit
						? { value: values[ key ].length, max: limit }
						: undefined
				}
			>
				<Control
					{ ...( multiline ? { rows: 3 } : { width: 'full' } ) }
					value={ values[ key ] }
					maxLength={ MAX[ key ] }
					readOnly={ readOnly }
					onChange={ ( value ) => update( { [ key ]: value } ) }
				/>
			</FormField>
		);
	};

	return (
		<div className="eo-seo-panel">
			{ seoAnalysis && (
				<SeoChecks state={ seoAnalysis } editor={ editor } />
			) }
			{ task?.id && api && (
				<GeoChecks
					task={ task }
					api={ api }
					doc={ doc }
					editor={ editor }
				/>
			) }
			{ text( 'title', __( 'Search title', 'editorialorbit' ), {
				limit: TITLE_LIMIT,
				help: __(
					'The title people see in search results. Leave empty to use the post title.',
					'editorialorbit'
				),
			} ) }
			{ text(
				'description',
				__( 'Search description', 'editorialorbit' ),
				{
					limit: DESCRIPTION_LIMIT,
					multiline: true,
					help: __(
						'One or two sentences under the title in search results.',
						'editorialorbit'
					),
				}
			) }
			{ text(
				'focus_keyword',
				__( 'Focus keyphrase', 'editorialorbit' ),
				{
					help: __(
						'The words you want this post found for.',
						'editorialorbit'
					),
				}
			) }
			<Fold
				title={ __( 'Shared on social media', 'editorialorbit' ) }
				persistKey="task-seo-social"
				className="eo-seo-panel__fold"
			>
				<FormField
					label={ __( 'Title when shared', 'editorialorbit' ) }
					help={ __(
						'Leave empty to use the search title.',
						'editorialorbit'
					) }
				>
					<Input
						width="full"
						value={ values.og.title }
						maxLength={ 500 }
						readOnly={ readOnly }
						onChange={ ( value ) => updateOg( { title: value } ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Description when shared', 'editorialorbit' ) }
				>
					<Textarea
						rows={ 2 }
						value={ values.og.description }
						maxLength={ 500 }
						readOnly={ readOnly }
						onChange={ ( value ) =>
							updateOg( { description: value } )
						}
					/>
				</FormField>
			</Fold>
			<Fold
				title={ __( 'More options', 'editorialorbit' ) }
				persistKey="task-seo-more"
				className="eo-seo-panel__fold"
			>
				<FormField
					label={ __( 'Web address', 'editorialorbit' ) }
					help={ __(
						'The end of the post’s address, like how-we-cut-onboarding.',
						'editorialorbit'
					) }
				>
					<Input
						width="full"
						value={ values.slug }
						maxLength={ 200 }
						readOnly={ readOnly }
						onChange={ ( value ) => update( { slug: value } ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Original page', 'editorialorbit' ) }
					help={
						removed.length
							? removedParamsText( removed )
							: __(
									'Only when this was first published somewhere else.',
									'editorialorbit'
							  )
					}
					error={
						canonicalOk
							? undefined
							: __(
									'Use a full web address (https://…).',
									'editorialorbit'
							  )
					}
				>
					<Input
						type="url"
						width="full"
						value={ values.canonical }
						readOnly={ readOnly }
						onChange={ ( value ) => update( { canonical: value } ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Excerpt', 'editorialorbit' ) }
					help={ __(
						'Shown in post lists and feeds.',
						'editorialorbit'
					) }
				>
					<Textarea
						rows={ 3 }
						value={ excerpt }
						maxLength={ EXCERPT_MAX }
						readOnly={ readOnly }
						onChange={ ( value ) => {
							setExcerpt( value );
							onFieldsChange?.( { excerpt: value } );
						} }
					/>
				</FormField>
			</Fold>
		</div>
	);
}
