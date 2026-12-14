/**
 * Which `yoastseo` language a locale uses (EO-WF-033: unsupported languages run only the
 * language-independent checks, and the panel says so).
 */

/** Languages with a `yoastseo` Researcher (yoastseo 3.7.0). */
export const LANGUAGES = [
	'ar',
	'ca',
	'cs',
	'de',
	'el',
	'en',
	'es',
	'fa',
	'fr',
	'he',
	'hu',
	'id',
	'it',
	'ja',
	'nb',
	'nl',
	'pl',
	'pt',
	'ru',
	'sk',
	'sv',
	'tr',
];

/** Locales whose two-letter code differs from yoastseo's. */
const ALIASES = { no: 'nb', nn: 'nb' };

/**
 * The language of a locale and whether yoastseo supports it.
 *
 * @param {string} locale `en_US`, `bn_BD`, `pt-BR`…
 * @return {{language: string, supported: boolean}} `_default` when unsupported.
 */
export function languageFor( locale ) {
	const code = String( locale || 'en' )
		.toLowerCase()
		.split( /[-_]/ )[ 0 ];
	const language = ALIASES[ code ] || code;
	return LANGUAGES.includes( language )
		? { language, supported: true }
		: { language: '_default', supported: false };
}
