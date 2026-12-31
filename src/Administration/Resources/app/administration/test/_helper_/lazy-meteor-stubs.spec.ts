/**
 * @sw-package framework
 */

import { config, mount } from '@vue/test-utils';
import { MtButton, MtDropdownMenuRoot } from '@shopware-ag/meteor-component-library';
import createLazyMeteorStubs from './lazy-meteor-stubs';

describe('test/_helper_/lazy-meteor-stubs', () => {
    /** @characterization */
    it('loads a Meteor component only when its stub is accessed', () => {
        const fakeButton = { name: 'MtButton', template: '<button />' };
        const loader = jest.fn(() => fakeButton);
        const stubs = createLazyMeteorStubs(loader);

        expect(loader).not.toHaveBeenCalled();
        expect(Object.keys(stubs)).toContain('mt-button');
        expect(loader).not.toHaveBeenCalled();

        const copy = { ...stubs['mt-button'] };

        expect(loader).toHaveBeenCalledTimes(1);
        expect(loader).toHaveBeenCalledWith('MtButton');
        expect(copy).toEqual(fakeButton);
    });

    /** @characterization */
    it('resolves both standalone chunk exports and barrel-only exports', () => {
        const stubs = createLazyMeteorStubs();

        expect({ ...stubs['mt-button'] }).toEqual({ ...MtButton });
        expect({ ...stubs['mt-dropdown-menu-root'] }).toEqual({ ...MtDropdownMenuRoot });
    });

    /** @characterization */
    it('renders real Meteor components through config.global.stubs and supports findComponent/getComponent', () => {
        expect(config.global.stubs).toHaveProperty('mt-button');

        const wrapper = mount({
            template: '<div><mt-button>Click me</mt-button></div>',
        });

        expect(wrapper.find('button').exists()).toBe(true);
        expect(wrapper.text()).toContain('Click me');
        expect(wrapper.findComponent(MtButton).exists()).toBe(true);
        expect(wrapper.find('div').getComponent(MtButton).text()).toContain('Click me');
    });

    /** @characterization */
    it('renders Meteor components cleanly even after jest.resetModules()', () => {
        jest.resetModules();

        const wrapper = mount({
            template: '<mt-banner title="Info">Body</mt-banner>',
        });

        expect(wrapper.text()).toContain('Info');
        expect(wrapper.text()).toContain('Body');
    });

    /** @characterization */
    it('returns an uncached fallback when Jest rejects an out-of-scope import during teardown', () => {
        const fakeButton = { name: 'MtButton', template: '<button />' };
        let outOfScope = true;
        const loader = jest.fn<Record<string, unknown>, [string]>(() => {
            if (outOfScope) {
                throw new ReferenceError('You are trying to `import` a file outside of the scope of the test code.');
            }

            return fakeButton;
        });

        const stubs = createLazyMeteorStubs(loader);

        expect({ ...stubs['mt-button'] }).toEqual({
            name: 'MtButton',
            render: expect.any(Function) as unknown,
        });

        outOfScope = false;

        expect({ ...stubs['mt-button'] }).toEqual(fakeButton);
    });
});
