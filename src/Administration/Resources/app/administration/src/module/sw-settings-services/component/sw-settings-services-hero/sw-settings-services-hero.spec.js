import { mount } from '@vue/test-utils';
import SwSettingsServicesHero from './index';

describe('src/module/sw-settings-services/component/sw-settings-services-hero', () => {
    it('passes down docs and feedback link', async () => {
        const hero = await mount(SwSettingsServicesHero, {
            props: {
                documentationLink: 'https://docs.shopware.com/en/shopware-6-en/shopware-services',
                feedbackLink: 'https://feedback.shopware.com/forums/961085/suggestions/49977843',
            },
        });

        expect(hero.get('.mt-button--secondary').attributes('href')).toBe(
            'https://feedback.shopware.com/forums/961085/suggestions/49977843',
        );
        expect(hero.get('.mt-link--primary.mt-link--external').attributes('href')).toBe(
            'https://docs.shopware.com/en/shopware-6-en/shopware-services',
        );
    });

    it('leaves out the links it has no address for', async () => {
        const hero = await mount(SwSettingsServicesHero);

        expect(hero.find('.sw-settings-services-hero__actions').exists()).toBe(false);
    });
});
