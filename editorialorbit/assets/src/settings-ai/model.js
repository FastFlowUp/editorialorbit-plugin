/**
 * Pure helpers for Settings › AI (SCR-SET-06).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Features with a model choice, in table order. */
export const FEATURES = [
	'seo',
	'brief',
	'brand_check',
	'alt_text',
	'meta_description',
];

/**
 * Plain names for features (UI words, ux-guidelines §3).
 *
 * @return {Object<string, string>} Key => name.
 */
export function featureNames() {
	return {
		seo: __( 'Search suggestions', 'editorialorbit' ),
		brief: __( 'Brief drafts', 'editorialorbit' ),
		brand_check: __( 'Brand voice check', 'editorialorbit' ),
		alt_text: __( 'Image descriptions', 'editorialorbit' ),
		meta_description: __( 'Search descriptions', 'editorialorbit' ),
		featured_image: __( 'Featured image ideas', 'editorialorbit' ),
		brand_voice_learn: __( 'Learn the brand voice', 'editorialorbit' ),
		geo_tips: __( 'AI search tips', 'editorialorbit' ),
		test: __( 'Connection test', 'editorialorbit' ),
	};
}

/**
 * Who each provider is, for the privacy sentence.
 *
 * @param {string} provider Provider ID.
 * @return {string} Company or service.
 */
export function vendorName( provider ) {
	switch ( provider ) {
		case 'openai':
			return 'OpenAI';
		case 'wp_core':
			return __( 'the AI service set up in WordPress', 'editorialorbit' );
		case 'cloud':
			return __( 'EditorialOrbit Cloud', 'editorialorbit' );
		default:
			return 'Anthropic';
	}
}

/**
 * The radio options for the provider.
 *
 * @param {Object}  ai        `window.eorbAi`.
 * @param {boolean} ai.coreAi Core AI usable.
 * @param {boolean} ai.cloud  Cloud module present.
 * @return {Array<Object>} RadioGroup options.
 */
export function providerOptions( { coreAi = false, cloud = false } = {} ) {
	return [
		{
			value: 'anthropic',
			label: __( 'Claude, with your Anthropic key', 'editorialorbit' ),
			description: __(
				'Pay Anthropic directly for what you use.',
				'editorialorbit'
			),
		},
		{
			value: 'openai',
			label: __( 'OpenAI, with your key', 'editorialorbit' ),
			description: __(
				'Pay OpenAI directly for what you use.',
				'editorialorbit'
			),
		},
		{
			value: 'wp_core',
			label: __( 'WordPress AI', 'editorialorbit' ),
			description: coreAi
				? __(
						'Uses the AI service set up in WordPress. No key here.',
						'editorialorbit'
				  )
				: __( 'Requires WordPress 7.0+', 'editorialorbit' ),
			disabled: ! coreAi,
		},
		{
			value: 'cloud',
			label: __( 'EditorialOrbit Cloud', 'editorialorbit' ),
			description: cloud
				? __(
						'An optional paid service on our servers, used only once this site is connected to it. No key to manage.',
						'editorialorbit'
				  )
				: __(
						'Connect this site to EditorialOrbit Cloud first.',
						'editorialorbit'
				  ),
			disabled: ! cloud,
		},
	];
}

/**
 * The key field for a provider, or '' when it needs none.
 *
 * @param {string} provider Provider.
 * @return {string} `anthropic_key`, `openai_key` or ''.
 */
export function keyField( provider ) {
	if ( provider === 'anthropic' ) {
		return 'anthropic_key';
	}
	return provider === 'openai' ? 'openai_key' : '';
}

/**
 * `••••••••7b2Q` for a saved key.
 *
 * @param {Object} secret `{set, last4}`.
 * @return {string} Mask or ''.
 */
export function maskedKey( secret ) {
	return secret?.set ? `••••••••${ secret.last4 || '' }` : '';
}

/**
 * Money with two decimals.
 *
 * @param {number} value US dollars.
 * @return {string} `$31.20`.
 */
export function usd( value ) {
	const number = Number( value ) || 0;
	return `$${ number.toFixed( number > 0 && number < 0.01 ? 4 : 2 ) }`;
}

/**
 * The cap line under the meter.
 *
 * @param {Object} cap `{type, value, used, pct}`.
 * @return {string} Sentence.
 */
export function capText( cap ) {
	if ( ! cap || cap.type === 'none' || ! ( Number( cap.value ) > 0 ) ) {
		return __( 'No limit', 'editorialorbit' );
	}
	if ( cap.type === 'tokens' ) {
		return sprintf(
			/* translators: 1: tokens used, 2: monthly limit, 3: percent. */
			__(
				'%1$s of %2$s tokens used this month (%3$d%%)',
				'editorialorbit'
			),
			Number( cap.used ).toLocaleString(),
			Number( cap.value ).toLocaleString(),
			cap.pct
		);
	}
	return sprintf(
		/* translators: 1: money used, 2: monthly limit, 3: percent. */
		__( '%1$s of %2$s used this month (%3$d%%)', 'editorialorbit' ),
		usd( cap.used ),
		usd( cap.value ),
		cap.pct
	);
}

/**
 * Validate the cap value as typed.
 *
 * @param {*} value Typed value.
 * @return {string} Error or ''.
 */
export function capError( value ) {
	if ( value === '' || value === null || value === undefined ) {
		return '';
	}
	const number = Number( value );
	return Number.isFinite( number ) && number >= 0
		? ''
		: __( 'Enter 0 or more.', 'editorialorbit' );
}

/**
 * The last 12 months as Select options, newest first.
 *
 * @param {Date} [now] Today.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function monthOptions( now = new Date() ) {
	const out = [];
	for ( let i = 0; i < 12; i++ ) {
		const date = new Date( now.getFullYear(), now.getMonth() - i, 1 );
		const value = `${ date.getFullYear() }-${ String(
			date.getMonth() + 1
		).padStart( 2, '0' ) }`;
		out.push( {
			value,
			label: date.toLocaleDateString( undefined, {
				month: 'long',
				year: 'numeric',
			} ),
		} );
	}
	return out;
}

/**
 * The brand voice summary on the card.
 *
 * @param {Object} voice `GET /ai/brand-voice`.
 * @return {string} One line.
 */
export function voiceSummary( voice ) {
	if ( ! voice ) {
		return '';
	}
	const parts = [];
	if ( voice.tone?.length ) {
		parts.push( voice.tone.map( toneLabel ).join( ', ' ) );
	}
	const terms = voice.preferred_terms?.length || 0;
	if ( terms ) {
		parts.push(
			sprintf(
				/* translators: %d: number of preferred words. */
				_n(
					'%d preferred word',
					'%d preferred words',
					terms,
					'editorialorbit'
				),
				terms
			)
		);
	}
	return parts.length
		? parts.join( ' · ' )
		: __(
				'Not set yet. Describe how you write so checks and suggestions sound like you.',
				'editorialorbit'
		  );
}

/**
 * A tone word as shown.
 *
 * @param {string} tone Stored word.
 * @return {string} Label.
 */
export function toneLabel( tone ) {
	const labels = {
		clear: __( 'Clear', 'editorialorbit' ),
		confident: __( 'Confident', 'editorialorbit' ),
		warm: __( 'Warm', 'editorialorbit' ),
		friendly: __( 'Friendly', 'editorialorbit' ),
		formal: __( 'Formal', 'editorialorbit' ),
		playful: __( 'Playful', 'editorialorbit' ),
		expert: __( 'Expert', 'editorialorbit' ),
		direct: __( 'Direct', 'editorialorbit' ),
		calm: __( 'Calm', 'editorialorbit' ),
		bold: __( 'Bold', 'editorialorbit' ),
		inclusive: __( 'Inclusive', 'editorialorbit' ),
		optimistic: __( 'Optimistic', 'editorialorbit' ),
	};
	return labels[ tone ] || tone;
}

/**
 * Toggle a tone word, at most five.
 *
 * @param {string[]} tones Current words.
 * @param {string}   tone  Word clicked.
 * @return {string[]} Next words (unchanged when a sixth is refused).
 */
export function toggleTone( tones, tone ) {
	if ( tones.includes( tone ) ) {
		return tones.filter( ( item ) => item !== tone );
	}
	return tones.length >= 5 ? tones : [ ...tones, tone ];
}

/**
 * Merge accepted parts of learned suggestions into the draft profile.
 *
 * @param {Object}   draft       Profile being edited.
 * @param {Object}   suggestions `{tone, audience, do, dont, preferred_terms}`.
 * @param {string[]} accepted    Parts accepted: `tone`, `audience`, `guidelines`, `terms:<i>`.
 * @param {number[]} postIds     Posts learned from.
 * @return {Object} Next draft.
 */
export function applyLearned( draft, suggestions, accepted, postIds ) {
	const next = { ...draft, learned_from: postIds };
	if ( accepted.includes( 'tone' ) ) {
		next.tone = ( suggestions.tone || [] ).slice( 0, 5 );
	}
	if ( accepted.includes( 'audience' ) ) {
		next.audience = suggestions.audience || '';
	}
	if ( accepted.includes( 'guidelines' ) ) {
		const lines = [
			...( suggestions.do || [] ).map( ( line ) => `Do: ${ line }` ),
			...( suggestions.dont || [] ).map( ( line ) => `Don’t: ${ line }` ),
		];
		next.guidelines = lines.join( '\n' ).slice( 0, 5000 );
	}
	const terms = [ ...( draft.preferred_terms || [] ) ];
	( suggestions.preferred_terms || [] ).forEach( ( pair, index ) => {
		if (
			accepted.includes( `terms:${ index }` ) &&
			! terms.some(
				( item ) => item.term.toLowerCase() === pair.term.toLowerCase()
			)
		) {
			terms.push( { term: pair.term, replacement: pair.replacement } );
		}
	} );
	next.preferred_terms = terms;
	return next;
}
