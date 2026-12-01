/**
 * Reuses StoreEngine's admin Tailwind config (se.* tokens, `.se-admin-tw`
 * scope, no preflight) and only scans this plugin's admin sources.
 * Requires the StoreEngine plugin checkout next to this one at build time.
 */
const base = require( '../storeengine/tailwind.admin.config.js' );

module.exports = {
	...base,
	content: [ './admin/**/*.{js,jsx,ts,tsx}' ],
};
