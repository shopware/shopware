import template from './sw-mfa-policy.html.twig';

type Rule = { scope: string; name: string; minutes: number | null };
type Row = Rule & { enabled: boolean; amount: number; unit: number };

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

    computed: {
        units() {
            return [
                { value: 1, label: this.$t('global.mfaPolicy.minutes') },
                { value: 60, label: this.$t('global.mfaPolicy.hours') },
                { value: 1440, label: this.$t('global.mfaPolicy.days') },
            ];
        },
    },

    methods: {
        load(rules: Rule[]) {
            this.rows = rules.map((rule) => {
                const minutes = rule.minutes ?? 0;
                const unit = minutes > 0 && minutes % 1440 === 0 ? 1440 : minutes > 0 && minutes % 60 === 0 ? 60 : 1;
                return { ...rule, enabled: rule.minutes !== null, amount: minutes / unit, unit };
            });
        },

        async save() {
            const changes = this.rows.flatMap(({ scope, minutes, enabled, amount, unit }) => {
                const value = enabled ? amount * unit : null;
                if (enabled && (!Number.isInteger(amount) || amount < 0 || amount * unit > 525600)) {
                    throw new Error(this.$t('global.mfaPolicy.invalid'));
                }
                return value === minutes ? [] : [{ scope, minutes: value }];
            });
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
