/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import useTheme from 'src/app/composables/use-theme';

const vulnerableInput = '<script>alert("Bämmmmm");</script>';
const sanitizedInput = 'User input cleared';

let serviceShouldWork = true;

const baseFieldWithInput = {
    'sw-base-field': { template: '<div><slot name="sw-field-input"></slot></div>' },
};

const userInputSanitizeService = {
    sanitizeInput: jest.fn(
        () =>
            new Promise((resolve, reject) => {
                if (serviceShouldWork) {
                    resolve({
                        preview: sanitizedInput,
                    });
                } else {
                    reject(new Error(`this serviceShouldWork is ${serviceShouldWork ? 'true' : 'false'}`));
                }
            }),
    ),
};

async function createWrapper(options = {}, stubs = {}) {
    return mount(await wrapTestComponent('sw-code-editor', { sync: true }), {
        global: {
            provide: { userInputSanitizeService },
            stubs: {
                'sw-circle-icon': { template: '<i/>' },
                'sw-base-field': true,
                ...stubs,
            },
        },
        ...options,
    });
}

describe('asyncComponents/form/sw-code-editor', () => {
    beforeAll(() => {
        Shopware.Service().register('userInputSanitizeService', () => userInputSanitizeService);

        Shopware.Context.app.config.settings = {
            enableHtmlSanitizer: true,
        };
    });

    it('should not be read only when enabled', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.aceConfig.readOnly).toBe(false);
    });

    it('should be read only when disabled', async () => {
        const wrapper = await createWrapper({
            props: {
                disabled: true,
            },
        });

        expect(wrapper.vm.aceConfig.readOnly).toBe(true);
    });

    it('should sanitize content when `sanitize-input` attibute is true', async () => {
        const wrapper = await createWrapper({
            props: {
                sanitizeInput: true,
            },
        });

        await wrapper.vm.editor.setValue(vulnerableInput, 1);
        await wrapper.vm.sanitizeEditorInput(vulnerableInput);
        expect(wrapper.vm.editor.getValue()).toBe(sanitizedInput);

        // tell `userInputSanitizeService` to reject
        serviceShouldWork = false;
        await wrapper.vm.editor.setValue(vulnerableInput, 1);
        await wrapper.vm.sanitizeEditorInput(vulnerableInput);
        expect(wrapper.vm.editor.getValue()).toBe(vulnerableInput);

        // now switch `sanitize-input` off
        await wrapper.setProps({
            sanitizeInput: false,
        });

        await wrapper.vm.editor.setValue(vulnerableInput, 1);
        await wrapper.vm.sanitizeEditorInput(vulnerableInput);
        expect(wrapper.vm.editor.getValue()).toBe(vulnerableInput);
    });

    it('should not call api to sanitize content when enableHtmlSanitizer is false', async () => {
        serviceShouldWork = true;

        let wrapper = await createWrapper({
            props: {
                sanitizeInput: true,
            },
        });

        await wrapper.vm.editor.setValue(vulnerableInput, 1);
        await wrapper.vm.onBlur();

        expect(wrapper.vm.contentWasSanitized).toBe(true);
        expect(wrapper.vm.editor.getValue()).toBe(sanitizedInput);

        Shopware.Context.app.config.settings = {
            enableHtmlSanitizer: false,
        };
        wrapper = await createWrapper({
            props: {
                sanitizeInput: true,
            },
        });

        wrapper.vm.contentWasSanitized = false;

        await wrapper.vm.editor.setValue(vulnerableInput, 1);
        await wrapper.vm.onBlur();

        expect(wrapper.vm.contentWasSanitized).toBe(false);
        expect(wrapper.vm.editor.getValue()).toBe(vulnerableInput);
    });

    /**
     * @characterization
     */
    it('uses a dark editor theme when the Administration is in dark mode', async () => {
        useTheme().setTheme('dark');

        try {
            const wrapper = await createWrapper({}, baseFieldWithInput);

            expect(wrapper.find('.sw-code-editor__editor').classes()).toContain('ace-tomorrow-night');
        } finally {
            useTheme().setTheme('system');
            localStorage.removeItem('mt-theme');
        }
    });

    /**
     * @characterization
     */
    it('switches the editor theme when the Administration theme changes', async () => {
        useTheme().setTheme('light');

        try {
            const wrapper = await createWrapper({}, baseFieldWithInput);

            expect(wrapper.find('.sw-code-editor__editor').classes()).not.toContain('ace-tomorrow-night');

            useTheme().setTheme('dark');
            await flushPromises();

            expect(wrapper.find('.sw-code-editor__editor').classes()).toContain('ace-tomorrow-night');
        } finally {
            useTheme().setTheme('system');
            localStorage.removeItem('mt-theme');
        }
    });
});
