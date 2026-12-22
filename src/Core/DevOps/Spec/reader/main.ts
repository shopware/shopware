import '@shopware-ag/meteor-component-library/styles.css';
import '@shopware-ag/meteor-component-library/font.css';
import './style.css';
import { createApp } from 'vue';
import { createI18n } from 'vue-i18n';
import App from './App.vue';
import { load, startLiveUpdates } from './state.ts';

// Meteor ships its English texts with the components; the i18n plugin only has to be present.
const i18n = createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en' });

createApp(App).use(i18n).mount('#app');

startLiveUpdates();
void load();
