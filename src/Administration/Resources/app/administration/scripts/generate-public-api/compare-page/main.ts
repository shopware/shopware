/**
 * @sw-package framework
 *
 * The entry of the bundle that `build.ts` builds for `index.html`.
 */
import '@shopware-ag/meteor-component-library/styles.css';
import '@shopware-ag/meteor-component-library/font.css';
import './view/base.css';
import { DeviceHelperPlugin } from '@shopware-ag/meteor-component-library';
import { createApp } from 'vue';
import { createI18n } from 'vue-i18n';
import ComparePage from './view/compare-page.vue';

/** Set by `build.ts`. */
declare const PUBLIC_API_CHECKER: string;

createApp(ComparePage, {
    environment: {
        location: window.location,
        history: window.history,
        fetch: window.fetch.bind(window),
        caches: typeof caches === 'undefined' ? undefined : caches,
        later: (callback: () => void, delay: number) => {
            window.setTimeout(callback, delay);
        },
        now: () => new Date(),
        checker: PUBLIC_API_CHECKER,
    },
})
    .use(createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en' }))
    // The tabs of Meteor watch the width of the window through it.
    .use(DeviceHelperPlugin)
    .mount('#app');
