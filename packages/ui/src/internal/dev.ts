/**
 * Development-only checks (README §10, architecture §7 `strict`).
 */
export const isDevelopment = (): boolean =>
	typeof process === 'undefined' || process.env.NODE_ENV !== 'production';
