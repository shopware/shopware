/**
 * @sw-package discovery
 * Replaces the URL of the C2PA WebAssembly binary, which Vite resolves at build time and Jest cannot.
 */

module.exports = { __esModule: true, default: '/bundles/administration/administration/assets/c2pa_bg-hash.wasm' };
