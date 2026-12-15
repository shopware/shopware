/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper() {
    return mount(await wrapTestComponent('sw-app-shop-id-fingerprints', { sync: true }), {
        props: {
            fingerprints: {
                mismatchingFingerprints: {
                    app_url: {
                        identifier: 'app_url',
                        storedStamp: 'https://old.example',
                        expectedStamp: 'https://new.example',
                        score: 100,
                    },
                },
                matchingFingerprints: {
                    installation_path: { identifier: 'installation_path', storedStamp: '/var/www', score: 100 },
                },
                score: 100,
                threshold: 75,
            },
        },
        global: {
            stubs: { 'sw-help-text': true },
        },
    });
}

describe('src/app/component/app/sw-app-shop-id-fingerprints', () => {
    it('should list only the changed fingerprints with their old and new value', async () => {
        const wrapper = await createWrapper();

        const items = wrapper.findAll('.sw-app-shop-id-fingerprints__item');
        expect(items).toHaveLength(1);
        expect(items[0].find('.sw-app-shop-id-fingerprints__item-title').text()).toBe('app_url');
        expect(items[0].findAll('dd').map((dd) => dd.text())).toEqual(['https://old.example', 'https://new.example']);
    });
});
