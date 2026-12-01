/**
 * @sw-package framework
 *
 * The entry of the bundle that `build.ts` builds for `index.html`.
 */
import { startPage } from './page';

startPage({
    document,
    location: window.location,
    history: window.history,
    fetch: window.fetch.bind(window),
    caches: typeof caches === 'undefined' ? undefined : caches,
    later: (callback, delay) => {
        window.setTimeout(callback, delay);
    },
    repository: 'shopware/shopware',
    administration: 'src/Administration/Resources/app/administration',
});
