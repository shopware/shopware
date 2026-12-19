/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import type { ComponentConfig } from 'src/core/factory/async-component.factory';
import { useDeletionHost } from 'src/app/composables/hosts/deletion-host';
import type { DeletionHost } from 'src/app/composables/hosts/deletion-host';
import { attachSetupOverrideShim } from '../options-api-setup-shim';
import { _overridesMap } from '../index';

type ListingVm = { listing: DeletionHost; deleteSelection: () => ReturnType<DeletionHost['run']> };

/* eslint-disable sw-test-rules/no-vm-access -- calls the base method a plugin hooks into, there is no UI here */

function createConfig(): ComponentConfig {
    return {
        template: '<p />',
        setup() {
            return {
                listing: useDeletionHost('test', {
                    repository: { delete: jest.fn(), syncDeleted: jest.fn() } as never,
                }),
            };
        },
        methods: {
            deleteSelection(this: ListingVm) {
                return this.listing.run({ ids: ['a', 'blocked'] });
            },
        },
    } as unknown as ComponentConfig;
}

describe('src/app/adapter/composition-extension-system/options-api-setup-shim/hosts', () => {
    beforeEach(() => {
        Object.keys(_overridesMap).forEach((key) => {
            delete _overridesMap[key];
        });
    });

    /**
     * @characterization
     */
    it('hands a host to overrides as it is, so hooks registered there reach the base component', async () => {
        _overridesMap['sw-shim-host'] = [
            (previousState: { listing: DeletionHost }) => {
                previousState.listing.modify((request) => ({
                    ...request,
                    ids: request.ids.filter((id) => id !== 'blocked'),
                }));

                return {};
            },
        ] as never;

        const config = createConfig();
        attachSetupOverrideShim('sw-shim-host', config);

        const wrapper = mount(config as never);
        await flushPromises();

        const report = await (wrapper.vm as unknown as ListingVm).deleteSelection();

        expect(report.request.ids).toEqual(['a']);
    });

    /**
     * @characterization
     */
    it('names the override that registered a hook when the hook throws', async () => {
        const errorSpy = jest.spyOn(console, 'error').mockImplementation(() => {});

        _overridesMap['sw-shim-host-owner'] = [
            () => ({}),
            (previousState: { listing: DeletionHost }) => {
                previousState.listing.onBefore(() => {
                    throw new Error('bug');
                });

                return {};
            },
        ] as never;

        const config = createConfig();
        attachSetupOverrideShim('sw-shim-host-owner', config);

        const wrapper = mount(config as never);
        await flushPromises();
        await (wrapper.vm as unknown as ListingVm).deleteSelection();

        expect(errorSpy).toHaveBeenCalledWith(
            '[host deletion:test] "onBefore" of sw-shim-host-owner override #2 failed and is skipped for this run.',
            expect.any(Error),
        );

        errorSpy.mockRestore();
    });
});
