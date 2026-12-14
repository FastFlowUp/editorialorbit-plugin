/**
 * Settings › Redirects (SCR-SET-19, M9-T04): loaded only on the Settings screen, after
 * `editorialorbit-settings`, for people with `eorb_manage_redirects`.
 */
import { registerRedirects } from './tab';
import './redirects.scss';

registerRedirects();
