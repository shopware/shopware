/**
 * @sw-package framework
 */

import { ComponentFactory, setupComponentFactoryHooks } from './native-block-condition.fixtures';

describe('core/factory/async-component.factory.ts - setup() of a nested base', () => {
    setupComponentFactoryHooks();

    function baseSetup() {
        return { fromBase: true };
    }

    beforeEach(() => {
        ComponentFactory.register('test-component', {
            setup: baseSetup,
            template: '<div>Base</div>',
        });
    });

    /**
     * Vue reads setup() only from the outermost config, so an override dropped the base's hosts.
     * @characterization
     */
    it('keeps the base setup() when a legacy override nests the base into extends', async () => {
        ComponentFactory.override('test-component', {
            methods: {
                load() {
                    return 'override';
                },
            },
        });

        const config = await ComponentFactory.build('test-component');

        expect(config.setup).toBe(baseSetup);
    });

    /**
     * @characterization
     */
    it('lets an override with its own setup() replace the base one', async () => {
        function overrideSetup() {
            return { fromOverride: true };
        }

        ComponentFactory.override('test-component', { setup: overrideSetup });

        const config = await ComponentFactory.build('test-component');

        expect(config.setup).toBe(overrideSetup);
    });
});
