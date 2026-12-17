import template from './sw-mfa-policy.html.twig';

type Rule = { scope: string; name: string; enabled: boolean };
type Row = Rule & { originalEnabled: boolean };

/**
 * @sw-package fundamentals@framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,
    inject: ['userService', 'userVerificationService', 'loginService'],

    data() {
        return {
            rows: [] as Row[],
            failed: false,
        };
    },

    async created() {
        try {
            const config = await this.loginService.getLoginTemplateConfig();
            if (config.useDefault) {
                this.load((await this.userService.getMfaPolicy()) as Rule[]);
            }
        } catch {
            this.failed = true;
        }
    },

    methods: {
        load(rules: Rule[]) {
            this.rows = rules.map((rule) => ({ ...rule, originalEnabled: rule.enabled }));
        },

        async save() {
            const changes = this.rows
                .filter((row) => row.enabled !== row.originalEnabled)
                .map(({ scope, enabled }) => ({ scope, enabled }));
            if (!changes.length) {
                return;
            }
            const context = await this.userVerificationService.verify();
            if (!context.authToken?.access) {
                throw new Error(this.$t('global.mfa.failed'));
            }
            try {
                this.load((await this.userService.saveMfaPolicy(changes, context.authToken.access)) as Rule[]);
            } catch {
                throw new Error(this.$t('global.mfaPolicy.invalid'));
            }
        },
    },
});
