/**
 * Settings › Workspace › Brand rules (SCR-SET-13, SCR-SET-18; EO-SET-015, EO-SET-018,
 * EO-AI-016; M3-T35, M3-T42): loaded only on the Settings screen, after
 * `editorialorbit-settings`. Registers the `brand-rules` section; its parts are sections of
 * their own (`&section=terms|disclosures`), added with `registerBrandRulesSection()`.
 */
import { registerBrandRules } from './tab';
import './terms';
import './disclosures';

registerBrandRules();
