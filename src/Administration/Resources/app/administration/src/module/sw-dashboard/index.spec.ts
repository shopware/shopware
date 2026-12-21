/**
 * @sw-package after-sales
 */
import './index';

describe('src/module/sw-dashboard/index.ts', () => {
    it('registers the lazily loaded Agentic Commerce dashboard card', async () => {
        expect(Shopware.Component.getComponentRegistry().has('sw-dashboard-agentic-commerce-card')).toBe(true);

        const card = await Shopware.Component.build('sw-dashboard-agentic-commerce-card');

        expect(card).toEqual(expect.objectContaining({ name: 'sw-dashboard-agentic-commerce-card' }));
    });
});
