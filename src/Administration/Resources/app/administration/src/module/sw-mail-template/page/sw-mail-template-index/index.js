/**
 * @sw-package after-sales
 */

import template from './sw-mail-template-index.html.twig';

const { Mixin, Feature } = Shopware;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['acl', 'feature'],

    mixins: [
        // Keeps the search term in the route, where the list of the open 6.8 tab reads it.
        Mixin.getByName('listing'),
    ],

    data() {
        return {
            term: '',
        };
    },

    computed: {
        /**
         * Returns the search type based on active tab/route.
         */
        searchType() {
            if (this.$route.name === 'sw.mail.template.index.header_footer') {
                return 'mail_header_footer';
            }

            return 'mail_template';
        },

        mailTemplateTabs() {
            const createRouteTab = (label, routeName) => {
                return {
                    label: this.$t(label),
                    name: routeName,
                    onClick: () => {
                        void this.$router.push({ name: routeName });
                    },
                };
            };

            return [
                createRouteTab('sw-mail-template.list.tabMailTemplates', 'sw.mail.template.index.templates'),
                createRouteTab('sw-mail-template.list.tabHeaderFooter', 'sw.mail.template.index.header_footer'),
            ];
        },
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    methods: {
        onChangeLanguage(languageId) {
            Shopware.Store.get('context').setApiLanguageId(languageId);

            if (Feature.isActive('V6_8_0_0')) {
                this.$refs.tabContent?.getList();
            } else {
                this.$refs.mailHeaderFooterList?.getList();
                this.$refs.mailTemplateList?.getList();
            }
        },

        getList() {
            // Required by the listing mixin, the lists load their own data
        },

        onCreateMailTemplate() {
            this.$router.push({ name: 'sw.mail.template.create' });
        },
    },
};
