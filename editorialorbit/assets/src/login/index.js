/**
 * The sign-in page entry (wp-login.php, SCR-AUTH-01). No React: core's markup, restyled by
 * login.scss and enhanced by login.js. Built to build/login.js and build/login.css.
 *
 * Inter is bundled with the entry until the shared font handle lands (R65): the page makes
 * no outside requests.
 *
 * @see docs/03-architecture/auth.md §2
 */
/* eslint-disable import/no-extraneous-dependencies -- the fonts come from @editorialorbit/ui's dependencies until editorialorbit/package.json lists them (or a shared font handle replaces these imports). */
import '@fontsource/inter/latin-400.css';
import '@fontsource/inter/latin-500.css';
import '@fontsource/inter/latin-600.css';
import '@fontsource/jetbrains-mono/latin-500.css';
/* eslint-enable import/no-extraneous-dependencies */
import './login.scss';
import { enhanceLogin } from './login';

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', enhanceLogin );
} else {
	enhanceLogin();
}
