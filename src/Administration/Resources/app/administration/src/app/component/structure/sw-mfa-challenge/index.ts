import type { MfaPrompt } from 'src/core/service/login.service';
import template from './sw-mfa-challenge.html.twig';

/**
 * @sw-package framework
 * @private
 */
Shopware.Component.register('sw-mfa-challenge', {
    template,
    compatConfig: Shopware.compatConfig,
    inject: ['loginService'],

    data() {
        return {
            prompt: null as MfaPrompt | null,
            finish: null as ((value: string) => void) | null,
            value: '',
        };
    },

    created() {
        this.loginService.setMfaHandler?.((prompt: MfaPrompt) => this.ask(prompt));
    },

    beforeUnmount() {
        this.loginService.setMfaHandler?.(null);
        this.close('');
    },

    methods: {
        ask(prompt: MfaPrompt): Promise<string> {
            this.close('');
            this.prompt = prompt;

            return new Promise((resolve) => {
                this.finish = resolve;
            });
        },

        close(value: string) {
            this.finish?.(value.trim());
            this.value = '';
            this.prompt = null;
            this.finish = null;
        },
    },
});
