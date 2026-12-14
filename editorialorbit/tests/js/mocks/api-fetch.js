/* eslint-env jest */
/**
 * Stand-in for `@wordpress/api-fetch` in Jest. The build takes it from WordPress
 * (`wp.apiFetch`, an external), so it isn't installed in node_modules; tests that call it
 * mock it with `jest.mock()`, and anything else gets an empty answer instead of
 * "Cannot find module".
 *
 * @author Rhythm Shahriar · me@rhy.io · rhy.io
 */
const apiFetch = jest.fn( () => Promise.resolve( [] ) );
apiFetch.use = jest.fn();
apiFetch.setFetchHandler = jest.fn();
apiFetch.createNonceMiddleware = jest.fn( () => jest.fn() );
apiFetch.createRootURLMiddleware = jest.fn( () => jest.fn() );

module.exports = apiFetch;
module.exports.default = apiFetch;
