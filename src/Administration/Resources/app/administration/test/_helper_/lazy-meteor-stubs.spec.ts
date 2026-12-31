/**
 * @sw-package framework
 */

import type { Component } from 'vue';
import { config, mount } from '@vue/test-utils';
import { MtButton, MtDropdownMenuRoot, MtLoader } from '@shopware-ag/meteor-component-library';
import createLazyMeteorStubs, { getLazyMeteorStubProxy } from './lazy-meteor-stubs';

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
    it('renders __name-only Meteor components and matches them across VueWrapper and DOMWrapper finders', () => {
        expect((MtLoader as { name?: string }).name).toBeUndefined();
        expect(config.global.stubs).toHaveProperty('mt-loader');

        const wrapper = mount({
            components: { DirectLoader: MtLoader as Component },
            template: '<div class="host"><DirectLoader /><mt-loader /></div>',
        });

        expect(getLazyMeteorStubProxy(MtLoader)).toBe(config.global.stubs['mt-loader']);
        expect(wrapper.findComponent(MtLoader).exists()).toBe(true);
        expect(wrapper.findAllComponents(MtLoader)).toHaveLength(2);
        expect(wrapper.find('.host').getComponent(MtLoader).classes()).toContain('mt-loader');
        expect(wrapper.find('.host').findAllComponents(MtLoader)).toHaveLength(2);

        const stubOnly = mount({
            template: '<div class="host"><mt-loader /></div>',
        });

        expect(stubOnly.findComponent(MtLoader).exists()).toBe(true);
        expect(stubOnly.findAllComponents(MtLoader)).toHaveLength(1);
        expect(stubOnly.find('.host').getComponent(MtLoader).classes()).toContain('mt-loader');
        expect(stubOnly.find('.host').findAllComponents(MtLoader)).toHaveLength(1);
    });

    /** @characterization */
    it('does not overwrite the global stub lookup when creating a local stub map', () => {
        mount({ template: '<mt-loader />' });
        const globalProxy = getLazyMeteorStubProxy(MtLoader);

        const localStubs = createLazyMeteorStubs();
        expect({ ...localStubs['mt-loader'] }).toEqual({ ...MtLoader });
        expect(getLazyMeteorStubProxy(MtLoader)).toBe(globalProxy);
    });

    /** @characterization */
    it('forwards property writes, defines, and deletes through the stub proxy', () => {
        const fakeButton: Record<string, unknown> = { name: 'MtButton' };
        const stubs = createLazyMeteorStubs(() => fakeButton);

        stubs['mt-button'].customFlag = true;
        expect(fakeButton.customFlag).toBe(true);
        expect({ ...stubs['mt-button'] }).toMatchObject({ customFlag: true });

        delete stubs['mt-button'].customFlag;
        expect('customFlag' in fakeButton).toBe(false);
        expect('customFlag' in stubs['mt-button']).toBe(false);
    });

    /** @characterization */
    it('throws a clear error without poisoning resolution when the loader returns a non-object', () => {
        let shouldReturnUndefined = true;
        const fakeButton = { name: 'MtButton', template: '<button />' };
        const stubs = createLazyMeteorStubs(() => {
            if (shouldReturnUndefined) {
                return undefined as unknown as Record<string, unknown>;
            }

            return fakeButton;
        });

        expect(() => ({ ...stubs['mt-button'] })).toThrow(
            'Lazy Meteor stub "MtButton" resolved to an invalid component (undefined).',
        );

        shouldReturnUndefined = false;
        expect({ ...stubs['mt-button'] }).toEqual(fakeButton);
    });

    /** @characterization */
    it('shares Meteor provide/inject context after jest.resetModules(), inside isolateModules(), and preserves spec mocks', () => {
        const customI18n = { mockedBySpec: true };
        jest.doMock('vue-i18n', () => customI18n);
        jest.resetModules();

        try {
            const resetWrapper = mount({
                template: `
                    <mt-radio-group-root model-value="a">
                        <mt-radio-group-list>
                            <mt-radio-group-item value="a" label="Option A" />
                            <mt-radio-group-custom-item value="b">
                                <mt-radio-group-indicator />
                                Option B
                            </mt-radio-group-custom-item>
                        </mt-radio-group-list>
                    </mt-radio-group-root>
                `,
            });

            expect(resetWrapper.text()).toContain('Option A');
            expect(resetWrapper.text()).toContain('Option B');

            let isolatedText = '';
            jest.isolateModules(() => {
                const isolatedWrapper = mount({
                    template: '<mt-banner title="Isolated">Body</mt-banner>',
                });
                isolatedText = isolatedWrapper.text();
            });

            expect(isolatedText).toContain('Isolated');
            expect(isolatedText).toContain('Body');
            expect(jest.requireMock('vue-i18n')).toBe(customI18n);
        } finally {
            jest.dontMock('vue-i18n');
        }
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
