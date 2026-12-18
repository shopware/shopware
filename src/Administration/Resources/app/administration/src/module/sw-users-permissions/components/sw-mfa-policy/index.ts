import template from './sw-mfa-policy.html.twig';
import './sw-mfa-policy.scss';

type Rule = { scope: string; name: string; enabled: boolean };
type Audience = 'optional' | 'all' | 'selected';

/**
 * @sw-package fundamentals@framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,
    inject: ['userService', 'userVerificationService', 'loginService'],

    data() {
        return {
            rules: [] as Rule[],
            audience: 'optional' as Audience,
            includeAdmins: false,
            selectedRoleIds: [] as string[],
            failed: false,
        };
    },

    computed: {
        roles(): Rule[] {
            return this.rules.filter(({ scope }) => scope !== 'all' && scope !== 'admin');
        },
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
            this.rules = rules;
            this.includeAdmins = rules.some(({ scope, enabled }) => scope === 'admin' && enabled);
            this.selectedRoleIds = this.roles.filter((role) => role.enabled).map((role) => role.scope);
            this.audience = this.includeAdmins || this.selectedRoleIds.length ? 'selected' : 'optional';
            if (rules.some(({ scope, enabled }) => scope === 'all' && enabled)) {
                this.audience = 'all';
            }
        },

        async save() {
            const scopes = new Set(this.audience === 'selected' ? this.selectedRoleIds : []);
            if (this.audience === 'all') {
                // Older policies can contain redundant scopes. Leave them alone on an unrelated save.
                if (this.rules.some((rule) => rule.scope === 'all' && rule.enabled)) {
                    return;
                }
                scopes.add('all');
            } else if (this.audience === 'selected') {
                if (this.includeAdmins) {
                    scopes.add('admin');
                }
                if (!scopes.size) {
                    throw new Error(this.$t('global.mfaPolicy.emptySelection'));
                }
            }

            const changes = this.rules
                .filter(({ scope, enabled }) => scopes.has(scope) !== enabled)
                .map(({ scope }) => ({ scope, enabled: scopes.has(scope) }));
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
