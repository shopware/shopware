/**
 * @sw-package framework
 *
 * Real-world components of the Administration before and after the `no-vue-options-api` fix.
 * Kept as data, so the spec stays readable.
 */

module.exports = [
    {
        name: 'Invalid: Real world example 1',
        code: `
/**
 * @sw-package fundamentals@framework
 */
import template from './sw-users-permissions-role-view-general.html.twig';

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'acl',
    ],

    props: {
        role: {
            type: Object,
            required: true,
        },
    },

    computed: {
        ...mapPropertyErrors('role', [
            'name',
            'description',
        ]),
    },
};
            `,
        output: `
/**
 * @sw-package fundamentals@framework
 */
import { inject } from 'vue';
import template from './sw-users-permissions-role-view-general.html.twig';

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

export default {
    setup() {
    
    /** TODO: Spread computed property is not fully supported yet. Original code:
        mapPropertyErrors('role', [
            'name',
            'description',
        ])
    */
      const acl = inject('acl');

          return {
            acl,
          };
        },
template,

    compatConfig: Shopware.compatConfig,

    

    props: {
        role: {
            type: Object,
            required: true,
        },
    },

    
};
            `,
    },
    {
        name: 'Invalid: Real world example 2',
        code: `
import template from './sw-users-permissions-user-detail.html.twig';
import './sw-users-permissions-user-detail.scss';

const { Component, Mixin } = Shopware;
const { mapPropertyErrors } = Component.getComponentHelper();

export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'userService',
        'loginService',
        'mediaDefaultFolderService',
        'userValidationService',
        'integrationService',
        'repositoryFactory',
        'acl',
    ],

    mixins: [
        Mixin.getByName('notification'),
        Mixin.getByName('salutation'),
    ],

    shortcuts: {
        'SYSTEMKEY+S': 'onSave',
        ESCAPE: 'onCancel',
    },

    data() {
        return {
            isLoading: false,
            userId: '',
            user: null,
            currentUser: null,
            languages: [],
            integrations: [],
            currentIntegration: null,
            mediaItem: null,
            newPassword: '',
            newPasswordConfirm: '',
            /**
             * @deprecated tag:v6.7.0 - Will be removed. Use \`isEmailAlreadyInUse\` instead
             */
            isEmailUsed: false,
            isEmailAlreadyInUse: false,
            isUsernameUsed: false,
            isIntegrationsLoading: false,
            isSaveSuccessful: false,
            isModalLoading: false,
            showSecretAccessKey: false,
            showDeleteModal: null,
            skeletonItemAmount: 3,
            confirmPasswordModal: false,
            timezoneOptions: [],
            mediaDefaultFolderId: null,
            showMediaModal: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        ...mapPropertyErrors('user', [
            'firstName',
            'lastName',
            'email',
            'username',
            'localeId',
            'password',
        ]),

        identifier() {
            return this.fullName;
        },
    },

    watch: {
        languageId() {
            this.createdComponent();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        checkUsername() {
            return this.userValidationService.checkUserUsername({
                username: this.user.username,
                id: this.user.id,
            }).then(({ usernameIsUnique }) => {
                this.isUsernameUsed = !usernameIsUnique;
            });
        },

        loadMediaItem(targetId) {
            this.mediaRepository.get(targetId).then((media) => {
                this.mediaItem = media;
                this.user.avatarMedia = media;
            });
        },
    },
};
`,
        output: `
import { ref, inject, computed, onBeforeMount, watch } from 'vue';
import template from './sw-users-permissions-user-detail.html.twig';
import './sw-users-permissions-user-detail.scss';

const { Component, Mixin } = Shopware;
const { mapPropertyErrors } = Component.getComponentHelper();

export default {
    setup() {
          const isLoading = ref(false);
      const userId = ref('');
      const user = ref(null);
      const currentUser = ref(null);
      const languages = ref(undefined);
      const integrations = ref(undefined);
      const currentIntegration = ref(null);
      const mediaItem = ref(null);
      const newPassword = ref('');
      const newPasswordConfirm = ref('');
      const isEmailUsed = ref(false);
      const isEmailAlreadyInUse = ref(false);
      const isUsernameUsed = ref(false);
      const isIntegrationsLoading = ref(false);
      const isSaveSuccessful = ref(false);
      const isModalLoading = ref(false);
      const showSecretAccessKey = ref(false);
      const showDeleteModal = ref(null);
      const skeletonItemAmount = ref(3);
      const confirmPasswordModal = ref(false);
      const timezoneOptions = ref(undefined);
      const mediaDefaultFolderId = ref(null);
      const showMediaModal = ref(false);

    /** TODO: Spread computed property is not fully supported yet. Original code:
        mapPropertyErrors('user', [
            'firstName',
            'lastName',
            'email',
            'username',
            'localeId',
            'password',
        ])
    */
      const userService = inject('userService');
      const loginService = inject('loginService');
      const mediaDefaultFolderService = inject('mediaDefaultFolderService');
      const userValidationService = inject('userValidationService');
      const integrationService = inject('integrationService');
      const repositoryFactory = inject('repositoryFactory');
      const acl = inject('acl');
          const identifier = computed(() => {
            return this.fullName;
        });
      const checkUsername = () => {
            return userValidationService.checkUserUsername({
                username: user.value.username,
                id: user.value.id,
            }).then(({ usernameIsUnique }) => {
                isUsernameUsed.value = !usernameIsUnique;
            });
        };
      const loadMediaItem = (targetId) => {
            this.mediaRepository.get(targetId).then((media) => {
                mediaItem.value = media;
                user.value.avatarMedia = media;
            });
        };
      onBeforeMount(() => {
        this.createdComponent();
    });
      watch(languageId, () => {
            this.createdComponent();
        });

          return {
            isLoading,
            userId,
            user,
            currentUser,
            languages,
            integrations,
            currentIntegration,
            mediaItem,
            newPassword,
            newPasswordConfirm,
            isEmailUsed,
            isEmailAlreadyInUse,
            isUsernameUsed,
            isIntegrationsLoading,
            isSaveSuccessful,
            isModalLoading,
            showSecretAccessKey,
            showDeleteModal,
            skeletonItemAmount,
            confirmPasswordModal,
            timezoneOptions,
            mediaDefaultFolderId,
            showMediaModal,
            userService,
            loginService,
            mediaDefaultFolderService,
            userValidationService,
            integrationService,
            repositoryFactory,
            acl,
            identifier,
            checkUsername,
            loadMediaItem,
          };
        },
template,

    compatConfig: Shopware.compatConfig,

    

    mixins: [
        Mixin.getByName('notification'),
        Mixin.getByName('salutation'),
    ],

    shortcuts: {
        'SYSTEMKEY+S': 'onSave',
        ESCAPE: 'onCancel',
    },

    

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    

    

    

    
};
`,
    },
    {
        name: 'Invalid: Real world example 3',
        code: `
import template from './sw-settings-tax-detail.html.twig';
import './sw-settings-tax-detail.scss';

/**
 * @package checkout
 */

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'repositoryFactory',
        'acl',
        'customFieldDataProviderService',
        'systemConfigApiService',
        'feature',
    ],

    mixins: [
        Mixin.getByName('notification'),
    ],

    shortcuts: {
        'SYSTEMKEY+S': {
            active() {
                return this.allowSave;
            },
            method: 'onSave',
        },
        ESCAPE: 'onCancel',
    },

    props: {
        taxId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            tax: {},
            isLoading: false,
            isSaveSuccessful: false,
            customFieldSets: null,
            defaultTaxRateId: null,
            changeDefaultTaxRate: false,
            formerDefaultTaxName: '',
            config: {},
            isDefault: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        identifier() {
            return this.tax.name || '';
        },

        taxRepository() {
            return this.repositoryFactory.create('tax');
        },

        ...mapPropertyErrors('tax', ['name', 'taxRate']),

        isNewTax() {
            return this.tax.isNew === 'function'
                ? this.tax.isNew()
                : false;
        },

        allowSave() {
            return this.isNewTax
                ? this.acl.can('tax.creator')
                : this.acl.can('tax.editor');
        },

        tooltipSave() {
            if (!this.allowSave) {
                return {
                    message: this.$t('sw-privileges.tooltip.warning'),
                    disabled: this.allowSave,
                    showOnDisabledElements: true,
                };
            }

            const systemKey = this.$device.getSystemKey();

            return {
                message: \`\${systemKey} + S\`,
                appearance: 'light',
            };
        },

        isShopwareDefaultTax() {
            return this.$te(\`global.tax-rates.\${this.tax.name}\`, 'en-GB');
        },

        label() {
            return this.isShopwareDefaultTax ? this.$t(\`global.tax-rates.\${this.tax.name}\`) : this.tax.name;
        },

        showCustomFields() {
            return this.customFieldSets && this.customFieldSets.length > 0;
        },

        isDefaultTaxRate() {
            if (!this.defaultTaxRateId) {
                return false;
            }
            return this.taxId === this.defaultTaxRateId;
        },
    },

    watch: {
        taxId() {
            if (!this.taxId) {
                this.createdComponent();
            }
        },
        isDefaultTaxRate() {
            this.isDefault = this.isDefaultTaxRate;
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.isLoading = true;
            if (this.taxId) {
                this.taxRepository.get(this.taxId).then((tax) => {
                    this.tax = tax;
                    this.isLoading = false;
                });
                this.loadCustomFieldSets();
                this.reloadDefaultTaxRate();

                return;
            }

            this.tax = this.taxRepository.create();
            this.isLoading = false;
        },

        loadCustomFieldSets() {
            this.customFieldDataProviderService.getCustomFieldSets('tax').then((sets) => {
                this.customFieldSets = sets;
            });
        },

        onSave() {
            this.isSaveSuccessful = false;
            this.isLoading = true;

            return this.taxRepository.save(this.tax).then(() => {
                this.isSaveSuccessful = true;
                if (!this.taxId) {
                    this.$router.push({ name: 'sw.settings.tax.detail', params: { id: this.tax.id } });
                }

                this.taxRepository.get(this.tax.id).then((updatedTax) => {
                    this.tax = updatedTax;
                }).then(() => {
                    return this.systemConfigApiService.saveValues(this.config).then(() => {
                        this.defaultTaxRateId = this.tax.id;
                        this.reloadDefaultTaxRate();
                        this.isLoading = false;
                    });
                });
            }).catch(() => {
                this.createNotificationError({
                    message: this.$t('sw-settings-tax.detail.messageSaveError'),
                });
                this.isLoading = false;
            });
        },

        onCancel() {
            this.$router.push({ name: 'sw.settings.tax.index' });
        },

        abortOnLanguageChange() {
            return this.taxRepository.hasChanges(this.tax);
        },

        saveOnLanguageChange() {
            return this.onSave();
        },

        onChangeLanguage(languageId) {
            Shopware.State.commit('context/setApiLanguageId', languageId);
            this.createdComponent();
        },

        changeName(name) {
            this.tax.name = name;
        },

        reloadDefaultTaxRate() {
            this.systemConfigApiService
                .getValues('core.tax')
                .then(response => {
                    this.defaultTaxRateId = response['core.tax.defaultTaxRate'] ?? null;
                })
                .then(() => {
                    if (this.defaultTaxRateId) {
                        this.taxRepository.get(this.defaultTaxRateId).then((tax) => {
                            this.formerDefaultTaxName = tax.name;
                        });
                    }
                })
                .catch(() => {
                    this.defaultTaxRateId = null;
                });
        },

        onChangeDefaultTaxRate() {
            const newDefaultTax = !this.isDefaultTaxRate ? this.taxId : '';

            this.$set(this.config, 'core.tax.defaultTaxRate', newDefaultTax);
            this.changeDefaultTaxRate = false;
        },
    },
};
`,
        output: `
import { reactive, ref, inject, computed, onBeforeMount, watch } from 'vue';
import template from './sw-settings-tax-detail.html.twig';
import './sw-settings-tax-detail.scss';

/**
 * @package checkout
 */

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

export default {
    setup(props) {
          const tax = reactive({});
      const isLoading = ref(false);
      const isSaveSuccessful = ref(false);
      const customFieldSets = ref(null);
      const defaultTaxRateId = ref(null);
      const changeDefaultTaxRate = ref(false);
      const formerDefaultTaxName = ref('');
      const config = reactive({});
      const isDefault = ref(false);

    /** TODO: Spread computed property is not fully supported yet. Original code:
        mapPropertyErrors('tax', ['name', 'taxRate'])
    */
      const repositoryFactory = inject('repositoryFactory');
      const acl = inject('acl');
      const customFieldDataProviderService = inject('customFieldDataProviderService');
      const systemConfigApiService = inject('systemConfigApiService');
      const feature = inject('feature');
          const identifier = computed(() => {
            return tax.name || '';
        });
          const taxRepository = computed(() => {
            return repositoryFactory.create('tax');
        });
          const isNewTax = computed(() => {
            return tax.isNew === 'function'
                ? tax.isNew()
                : false;
        });
          const allowSave = computed(() => {
            return isNewTax.value
                ? acl.can('tax.creator')
                : acl.can('tax.editor');
        });
          const tooltipSave = computed(() => {
            if (!allowSave.value) {
                return {
                    message: this.$t('sw-privileges.tooltip.warning'),
                    disabled: allowSave.value,
                    showOnDisabledElements: true,
                };
            }

            const systemKey = this.$device.getSystemKey();

            return {
                message: \`\${systemKey} + S\`,
                appearance: 'light',
            };
        });
          const isShopwareDefaultTax = computed(() => {
            return this.$te(\`global.tax-rates.\${tax.name}\`, 'en-GB');
        });
          const label = computed(() => {
            return isShopwareDefaultTax.value ? this.$t(\`global.tax-rates.\${tax.name}\`) : tax.name;
        });
          const showCustomFields = computed(() => {
            return customFieldSets.value && customFieldSets.value.length > 0;
        });
          const isDefaultTaxRate = computed(() => {
            if (!defaultTaxRateId.value) {
                return false;
            }
            return props.taxId === defaultTaxRateId.value;
        });
      const createdComponent = () => {
            isLoading.value = true;
            if (props.taxId) {
                taxRepository.value.get(props.taxId).then((tax) => {
                    Object.assign(tax, tax);
                    isLoading.value = false;
                });
                loadCustomFieldSets();
                reloadDefaultTaxRate();

                return;
            }

            Object.assign(tax, taxRepository.value.create());
            isLoading.value = false;
        };
      const loadCustomFieldSets = () => {
            customFieldDataProviderService.getCustomFieldSets('tax').then((sets) => {
                customFieldSets.value = sets;
            });
        };
      const onSave = () => {
            isSaveSuccessful.value = false;
            isLoading.value = true;

            return taxRepository.value.save(tax).then(() => {
                isSaveSuccessful.value = true;
                if (!props.taxId) {
                    this.$router.push({ name: 'sw.settings.tax.detail', params: { id: tax.id } });
                }

                taxRepository.value.get(tax.id).then((updatedTax) => {
                    Object.assign(tax, updatedTax);
                }).then(() => {
                    return systemConfigApiService.saveValues(config).then(() => {
                        defaultTaxRateId.value = tax.id;
                        reloadDefaultTaxRate();
                        isLoading.value = false;
                    });
                });
            }).catch(() => {
                this.createNotificationError({
                    message: this.$t('sw-settings-tax.detail.messageSaveError'),
                });
                isLoading.value = false;
            });
        };
      const onCancel = () => {
            this.$router.push({ name: 'sw.settings.tax.index' });
        };
      const abortOnLanguageChange = () => {
            return taxRepository.value.hasChanges(tax);
        };
      const saveOnLanguageChange = () => {
            return onSave();
        };
      const onChangeLanguage = (languageId) => {
            Shopware.State.commit('context/setApiLanguageId', languageId);
            createdComponent();
        };
      const changeName = (name) => {
            tax.name = name;
        };
      const reloadDefaultTaxRate = () => {
            systemConfigApiService
                .getValues('core.tax')
                .then(response => {
                    defaultTaxRateId.value = response['core.tax.defaultTaxRate'] ?? null;
                })
                .then(() => {
                    if (defaultTaxRateId.value) {
                        taxRepository.value.get(defaultTaxRateId.value).then((tax) => {
                            formerDefaultTaxName.value = tax.name;
                        });
                    }
                })
                .catch(() => {
                    defaultTaxRateId.value = null;
                });
        };
      const onChangeDefaultTaxRate = () => {
            const newDefaultTax = !isDefaultTaxRate.value ? props.taxId : '';

            this.$set(config, 'core.tax.defaultTaxRate', newDefaultTax);
            changeDefaultTaxRate.value = false;
        };
      onBeforeMount(() => {
        createdComponent();
    });
      watch(props.taxId, () => {
            if (!props.taxId) {
                createdComponent();
            }
        });
      watch(isDefaultTaxRate, () => {
            isDefault.value = isDefaultTaxRate.value;
        });

          return {
            tax,
            isLoading,
            isSaveSuccessful,
            customFieldSets,
            defaultTaxRateId,
            changeDefaultTaxRate,
            formerDefaultTaxName,
            config,
            isDefault,
            repositoryFactory,
            acl,
            customFieldDataProviderService,
            systemConfigApiService,
            feature,
            identifier,
            taxRepository,
            isNewTax,
            allowSave,
            tooltipSave,
            isShopwareDefaultTax,
            label,
            showCustomFields,
            isDefaultTaxRate,
            createdComponent,
            loadCustomFieldSets,
            onSave,
            onCancel,
            abortOnLanguageChange,
            saveOnLanguageChange,
            onChangeLanguage,
            changeName,
            reloadDefaultTaxRate,
            onChangeDefaultTaxRate,
          };
        },
template,

    compatConfig: Shopware.compatConfig,

    

    mixins: [
        Mixin.getByName('notification'),
    ],

    shortcuts: {
        'SYSTEMKEY+S': {
            active() {
                return this.allowSave;
            },
            method: 'onSave',
        },
        ESCAPE: 'onCancel',
    },

    props: {
        taxId: {
            type: String,
            required: false,
            default: null,
        },
    },

    

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    

    

    

    
};
`,
    },
    {
        name: 'Invalid: Real world example 4',
        code: `
import Sanitizer from 'src/core/helper/sanitizer.helper';
import template from './sw-settings-snippet-list.html.twig';
import './sw-settings-snippet-list.scss';

const { Mixin, Data: { Criteria } } = Shopware;

export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'snippetSetService',
        'snippetService',
        'userService',
        'repositoryFactory',
        'acl',
        'userConfigService',
    ],

    mixins: [
        Mixin.getByName('sw-settings-list'),
    ],

    data() {
        return {
            entityName: 'snippet',
            sortBy: 'id',
            sortDirection: 'ASC',
            metaId: '',
            currentAuthor: '',
            snippetSets: null,
            hasResetableItems: true,
            showOnlyEdited: false,
            showOnlyAdded: false,
            emptySnippets: false,
            grid: [],
            resetItems: [],
            filterItems: [],
            authorFilters: [],
            appliedFilter: [],
            appliedAuthors: [],
            emptyIcon: this.$route.meta.$module.icon,
            skeletonItemAmount: 25,
            filterSettings: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        filter() {
            const filter = {};
            if (this.showOnlyEdited) {
                filter.edited = true;
            }
            if (this.showOnlyAdded) {
                filter.added = true;
            }
            if (this.emptySnippets) {
                filter.empty = true;
            }
            if (this.term) {
                filter.term = this.term;
            }
            if (this.appliedFilter.length > 0) {
                filter.namespace = this.appliedFilter;
            }
            if (this.appliedAuthors.length > 0) {
                filter.author = this.appliedAuthors;
            }

            return filter;
        },

        contextMenuEditSnippet() {
            return this.acl.can('snippet.editor') ?
                this.$t('global.default.edit') :
                this.$t('global.default.view');
        },

        hasActiveFilters() {
            if (!this.filterSettings) {
                return false;
            }

            return Object.values(this.filterSettings).some((value) => value === true);
        },

        activeFilters() {
            let filter = {};

            if (!this.hasActiveFilters) {
                return filter;
            }

            if (this.filterSettings.editedSnippets) {
                filter = { ...filter, edited: true };
            }
            if (this.filterSettings.addedSnippets) {
                filter = { ...filter, added: true };
            }
            if (this.filterSettings.emptySnippets) {
                filter = { ...filter, empty: true };
            }

            filter = { ...filter, author: [] };
            this.authorFilters.forEach((item) => {
                if (this.filterSettings[item] === true) {
                    filter.author.push(item);
                }
            });

            filter = { ...filter, namespace: [] };
            this.filterItems.forEach((item) => {
                if (this.filterSettings[item] === true) {
                    filter.namespace.push(item);
                }
            });

            return filter;
        },
    },

    created() {
        this.createdComponent();
    },

    beforeUnmount() {
        this.beforeDestroyComponent();
    },

    methods: {
        async createdComponent() {
            this.addEventListeners();

            this.snippetSetRepository.search(this.snippetSetCriteria)
                .then((sets) => {
                    this.snippetSets = sets;
                });

            this.userService.getUser().then((response) => {
                this.currentAuthor = \`user/\${response.data.username}\`;
            });

            const filterItems = await this.snippetService.getFilter();
            this.filterItems = filterItems.data;

            const authorFilters = await this.snippetSetService.getAuthors();
            this.authorFilters = authorFilters.data;

            await this.getFilterSettings();

            if (this.hasActiveFilters) {
                this.initializeSnippetSet(this.activeFilters);
            }
        },

        beforeDestroyComponent() {
            this.saveUserConfig();
            this.removeEventListeners();
        },

        createFilterSettings() {
            const authorFilters = this.authorFilters.reduce((acc, item) => ({ ...acc, [item]: false }), {});
            const moreFilters = this.filterItems.reduce((acc, item) => ({ ...acc, [item]: false }), {});

            return {
                emptySnippets: false,
                editedSnippets: false,
                addedSnippets: false,
                ...authorFilters,
                ...moreFilters,
            };
        },

        getList() {
            if (this.hasActiveFilters) {
                this.initializeSnippetSet(this.activeFilters);
            } else {
                this.initializeSnippetSet();
            }
        },

        getColumns() {
            const columns = [{
                property: 'id',
                label: 'sw-settings-snippet.list.columnKey',
                inlineEdit: true,
                allowResize: true,
                rawData: true,
                primary: true,
            }];

            if (this.snippetSets) {
                this.snippetSets.forEach((item) => {
                    columns.push({
                        property: item.id,
                        label: item.name,
                        allowResize: true,
                        inlineEdit: 'string',
                        rawData: true,
                    });
                });
            }
            return columns;
        },

        initializeSnippetSet(filter = this.filter) {
            if (!this.$route.query.ids) {
                this.backRoutingError();
                return;
            }

            this.isLoading = true;

            const sort = {
                sortBy: this.sortBy,
                sortDirection: this.sortDirection,
            };

            this.snippetSetService.getCustomList(this.page, this.limit, filter, sort).then((response) => {
                this.metaId = this.queryIds[0];
                this.total = response.total;
                this.grid = this.prepareGrid(response.data);
                this.isLoading = false;
            });
        },

        prepareGrid(grid) {
            function prepareContent(items) {
                const content = items.reduce((acc, item) => {
                    item.resetTo = item.value;
                    acc[item.setId] = item;
                    acc.isCustomSnippet = item.author.includes('user/');
                    return acc;
                }, {});
                content.id = items[0].translationKey;

                return content;
            }

            return Object.values(grid).reduce((accumulator, items) => {
                accumulator.push(prepareContent(items));
                return accumulator;
            }, []);
        },

        onEdit(snippet) {
            if (snippet?.id) {
                this.$router.push({
                    name: 'sw.settings.snippet.detail',
                    params: {
                        id: snippet.id,
                    },
                });
            }
        },
    },
};
`,
        output: `
import { ref, inject, computed, onBeforeUnmount, onBeforeMount } from 'vue';
import Sanitizer from 'src/core/helper/sanitizer.helper';
import template from './sw-settings-snippet-list.html.twig';
import './sw-settings-snippet-list.scss';

const { Mixin, Data: { Criteria } } = Shopware;

export default {
    setup() {
          const entityName = ref('snippet');
      const sortBy = ref('id');
      const sortDirection = ref('ASC');
      const metaId = ref('');
      const currentAuthor = ref('');
      const snippetSets = ref(null);
      const hasResetableItems = ref(true);
      const showOnlyEdited = ref(false);
      const showOnlyAdded = ref(false);
      const emptySnippets = ref(false);
      const grid = ref(undefined);
      const resetItems = ref(undefined);
      const filterItems = ref(undefined);
      const authorFilters = ref(undefined);
      const appliedFilter = ref(undefined);
      const appliedAuthors = ref(undefined);
      const emptyIcon = ref(undefined);
      const skeletonItemAmount = ref(25);
      const filterSettings = ref(null);
      const snippetSetService = inject('snippetSetService');
      const snippetService = inject('snippetService');
      const userService = inject('userService');
      const repositoryFactory = inject('repositoryFactory');
      const acl = inject('acl');
      const userConfigService = inject('userConfigService');
          const filter = computed(() => {
            const filter = {};
            if (showOnlyEdited.value) {
                filter.edited = true;
            }
            if (showOnlyAdded.value) {
                filter.added = true;
            }
            if (emptySnippets.value) {
                filter.empty = true;
            }
            if (this.term) {
                filter.term = this.term;
            }
            if (appliedFilter.value.length > 0) {
                filter.namespace = appliedFilter.value;
            }
            if (appliedAuthors.value.length > 0) {
                filter.author = appliedAuthors.value;
            }

            return filter;
        });
          const contextMenuEditSnippet = computed(() => {
            return acl.can('snippet.editor') ?
                this.$t('global.default.edit') :
                this.$t('global.default.view');
        });
          const hasActiveFilters = computed(() => {
            if (!filterSettings.value) {
                return false;
            }

            return Object.values(filterSettings.value).some((value) => value === true);
        });
          const activeFilters = computed(() => {
            let filter = {};

            if (!hasActiveFilters.value) {
                return filter;
            }

            if (filterSettings.value.editedSnippets) {
                filter = { ...filter, edited: true };
            }
            if (filterSettings.value.addedSnippets) {
                filter = { ...filter, added: true };
            }
            if (filterSettings.value.emptySnippets) {
                filter = { ...filter, empty: true };
            }

            filter = { ...filter, author: [] };
            authorFilters.value.forEach((item) => {
                if (filterSettings.value[item] === true) {
                    filter.author.push(item);
                }
            });

            filter = { ...filter, namespace: [] };
            filterItems.value.forEach((item) => {
                if (filterSettings.value[item] === true) {
                    filter.namespace.push(item);
                }
            });

            return filter;
        });
      const createdComponent = async () => {
            this.addEventListeners();

            this.snippetSetRepository.search(this.snippetSetCriteria)
                .then((sets) => {
                    snippetSets.value = sets;
                });

            userService.getUser().then((response) => {
                currentAuthor.value = \`user/\${response.data.username}\`;
            });

            const filterItems = await snippetService.getFilter();
            filterItems.value = filterItems.data;

            const authorFilters = await snippetSetService.getAuthors();
            authorFilters.value = authorFilters.data;

            await this.getFilterSettings();

            if (hasActiveFilters.value) {
                initializeSnippetSet(activeFilters.value);
            }
        };
      const beforeDestroyComponent = () => {
            this.saveUserConfig();
            this.removeEventListeners();
        };
      const createFilterSettings = () => {
            const authorFilters = authorFilters.value.reduce((acc, item) => ({ ...acc, [item]: false }), {});
            const moreFilters = filterItems.value.reduce((acc, item) => ({ ...acc, [item]: false }), {});

            return {
                emptySnippets: false,
                editedSnippets: false,
                addedSnippets: false,
                ...authorFilters,
                ...moreFilters,
            };
        };
      const getList = () => {
            if (hasActiveFilters.value) {
                initializeSnippetSet(activeFilters.value);
            } else {
                initializeSnippetSet();
            }
        };
      const getColumns = () => {
            const columns = [{
                property: 'id',
                label: 'sw-settings-snippet.list.columnKey',
                inlineEdit: true,
                allowResize: true,
                rawData: true,
                primary: true,
            }];

            if (snippetSets.value) {
                snippetSets.value.forEach((item) => {
                    columns.push({
                        property: item.id,
                        label: item.name,
                        allowResize: true,
                        inlineEdit: 'string',
                        rawData: true,
                    });
                });
            }
            return columns;
        };
      const initializeSnippetSet = (filter = filter.value) => {
            if (!this.$route.query.ids) {
                this.backRoutingError();
                return;
            }

            this.isLoading = true;

            const sort = {
                sortBy: sortBy.value,
                sortDirection: sortDirection.value,
            };

            snippetSetService.getCustomList(this.page, this.limit, filter, sort).then((response) => {
                metaId.value = this.queryIds[0];
                this.total = response.total;
                grid.value = prepareGrid(response.data);
                this.isLoading = false;
            });
        };
      const prepareGrid = (grid) => {
            function prepareContent(items) {
                const content = items.reduce((acc, item) => {
                    item.resetTo = item.value;
                    acc[item.setId] = item;
                    acc.isCustomSnippet = item.author.includes('user/');
                    return acc;
                }, {});
                content.id = items[0].translationKey;

                return content;
            }

            return Object.values(grid).reduce((accumulator, items) => {
                accumulator.push(prepareContent(items));
                return accumulator;
            }, []);
        };
      const onEdit = (snippet) => {
            if (snippet?.id) {
                this.$router.push({
                    name: 'sw.settings.snippet.detail',
                    params: {
                        id: snippet.id,
                    },
                });
            }
        };
      onBeforeUnmount(() => {
        beforeDestroyComponent();
    });
      onBeforeMount(() => {
        createdComponent();
    });

          return {
            entityName,
            sortBy,
            sortDirection,
            metaId,
            currentAuthor,
            snippetSets,
            hasResetableItems,
            showOnlyEdited,
            showOnlyAdded,
            emptySnippets,
            grid,
            resetItems,
            filterItems,
            authorFilters,
            appliedFilter,
            appliedAuthors,
            emptyIcon,
            skeletonItemAmount,
            filterSettings,
            snippetSetService,
            snippetService,
            userService,
            repositoryFactory,
            acl,
            userConfigService,
            filter,
            contextMenuEditSnippet,
            hasActiveFilters,
            activeFilters,
            createdComponent,
            beforeDestroyComponent,
            createFilterSettings,
            getList,
            getColumns,
            initializeSnippetSet,
            prepareGrid,
            onEdit,
          };
        },
template,

    compatConfig: Shopware.compatConfig,

    

    mixins: [
        Mixin.getByName('sw-settings-list'),
    ],

    

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    

    

    

    
};
`,
    },
    {
        name: 'Invalid: Real world example 5',
        code: `
            import template from './sw-sales-channel-detail-domains.html.twig';
import './sw-sales-channel-detail-domains.scss';

const { Mixin, Context } = Shopware;
const { Criteria } = Shopware.Data;
const { ShopwareError } = Shopware.Classes;

export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'repositoryFactory',
    ],

    mixins: [
        Mixin.getByName('notification'),
    ],

    props: {
        salesChannel: {
            required: true,
        },
    },

    data() {
        return {
            currentDomain: null,
            currentDomainBackup: {
                url: null,
                language: null,
                languageId: null,
                currency: null,
                currencyId: null,
                snippetSet: null,
                snippetSetId: null,
            },
            isLoadingDomains: false,
            deleteDomain: null,
            sortBy: 'url',
            sortDirection: 'ASC',
            error: null,
        };
    },

    computed: {
        domainRepository() {
            return this.repositoryFactory.create(
                this.salesChannel.domains.entity,
                this.salesChannel.domains.source,
            );
        },

        currentDomainModalTitle() {
            if (this.currentDomain?.isNew()) {
                return this.$t('sw-sales-channel.detail.titleCreateDomain');
            }

            return this.$t('sw-sales-channel.detail.titleEditDomain', 0, {
                name: this.unicodeUriFilter(this.currentDomainBackup.url),
            });
        },
    },

    methods: {
        async domainExistsInDatabase(url) {
            const globalDomainRepository = this.repositoryFactory.create(this.salesChannel.domains.entity);
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('url', url));

            const items = await globalDomainRepository.search(criteria);

            if (items.total === 0) {
                return false;
            }

            return items.first().salesChannelId !== this.salesChannel.id;
        },

        setCurrentDomainBackup(domain) {
            this.currentDomainBackup = {
                url: domain.url,
                language: domain.language,
                languageId: domain.languageId,
                currency: domain.currency,
                currencyId: domain.currencyId,
                snippetSet: domain.snippetSet,
                snippetSetId: domain.snippetSetId,
            };
        },

        resetCurrentDomainToBackup() {
            this.currentDomain.url = this.currentDomainBackup.url;
            this.currentDomain.language = this.currentDomainBackup.language;
            this.currentDomain.languageId = this.currentDomainBackup.languageId;
            this.currentDomain.currency = this.currentDomainBackup.currency;
            this.currentDomain.currencyId = this.currentDomainBackup.currencyId;
            this.currentDomain.snippetSet = this.currentDomainBackup.snippetSet;
            this.currentDomain.snippetSetId = this.currentDomainBackup.snippetSetId;
        },
    },
};
            `,
        output: `
            import { ref, reactive, inject, computed } from 'vue';
import template from './sw-sales-channel-detail-domains.html.twig';
import './sw-sales-channel-detail-domains.scss';

const { Mixin, Context } = Shopware;
const { Criteria } = Shopware.Data;
const { ShopwareError } = Shopware.Classes;

export default {
    setup(props) {
          const currentDomain = ref(null);
      const currentDomainBackup = reactive({
                url: null,
                language: null,
                languageId: null,
                currency: null,
                currencyId: null,
                snippetSet: null,
                snippetSetId: null,
            });
      const isLoadingDomains = ref(false);
      const deleteDomain = ref(null);
      const sortBy = ref('url');
      const sortDirection = ref('ASC');
      const error = ref(null);
      const repositoryFactory = inject('repositoryFactory');
          const domainRepository = computed(() => {
            return repositoryFactory.create(
                props.salesChannel.domains.entity,
                props.salesChannel.domains.source,
            );
        });
          const currentDomainModalTitle = computed(() => {
            if (currentDomain.value?.isNew()) {
                return this.$t('sw-sales-channel.detail.titleCreateDomain');
            }

            return this.$t('sw-sales-channel.detail.titleEditDomain', 0, {
                name: this.unicodeUriFilter(currentDomainBackup.url),
            });
        });
      const domainExistsInDatabase = async (url) => {
            const globalDomainRepository = repositoryFactory.create(props.salesChannel.domains.entity);
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('url', url));

            const items = await globalDomainRepository.search(criteria);

            if (items.total === 0) {
                return false;
            }

            return items.first().salesChannelId !== props.salesChannel.id;
        };
      const setCurrentDomainBackup = (domain) => {
            Object.assign(currentDomainBackup, {
                url: domain.url,
                language: domain.language,
                languageId: domain.languageId,
                currency: domain.currency,
                currencyId: domain.currencyId,
                snippetSet: domain.snippetSet,
                snippetSetId: domain.snippetSetId,
            })
;
        };
      const resetCurrentDomainToBackup = () => {
            currentDomain.value.url = currentDomainBackup.url;
            currentDomain.value.language = currentDomainBackup.language;
            currentDomain.value.languageId = currentDomainBackup.languageId;
            currentDomain.value.currency = currentDomainBackup.currency;
            currentDomain.value.currencyId = currentDomainBackup.currencyId;
            currentDomain.value.snippetSet = currentDomainBackup.snippetSet;
            currentDomain.value.snippetSetId = currentDomainBackup.snippetSetId;
        };

          return {
            currentDomain,
            currentDomainBackup,
            isLoadingDomains,
            deleteDomain,
            sortBy,
            sortDirection,
            error,
            repositoryFactory,
            domainRepository,
            currentDomainModalTitle,
            domainExistsInDatabase,
            setCurrentDomainBackup,
            resetCurrentDomainToBackup,
          };
        },
template,

    compatConfig: Shopware.compatConfig,

    

    mixins: [
        Mixin.getByName('notification'),
    ],

    props: {
        salesChannel: {
            required: true,
        },
    },

    

    

    
};
            `,
    },
    {
        name: 'Invalid: Real world example 6',
        code: `
            export default {
                data() {
                    return {
                        numberRangeId: undefined,
                        numberRange: {},
                    };
                },
                computed: {
                    numberRangeRepository() {
                        return this.repositoryFactory.create('number_range');
                    },
                    numberRangeCriteria() {
                        const criteria = new Criteria(1, 25);

                        criteria.addAssociation('type');
                        criteria.addAssociation('numberRangeSalesChannels');

                        return criteria;
                    },
                },
                methods: {
                    getState() {
                        if (!this.numberRange.type.technicalName) {
                            return Promise.resolve();
                        }

                        return this.numberRangeService.previewPattern(
                            this.numberRange.type.technicalName,
                            '{n}',
                            0,
                        ).then((response) => {
                            if (response.number > 1) {
                                this.state = response.number - 1;
                                return Promise.resolve();
                            }

                            this.state = this.numberRange.start;
                            return Promise.resolve();
                        });
                    },
                    async loadEntityData() {
                        this.numberRange = await this.numberRangeRepository.get(
                            this.numberRangeId,
                            Shopware.Context.api,
                            this.numberRangeCriteria,
                        );

                        this.getState();
                        this.splitPattern();
                        await this.loadSalesChannels();
                    },
                },
            }
`,
        output: `
            import { ref, reactive, computed } from 'vue';
export default {
                setup() {
          const numberRangeId = ref(undefined);
      const numberRange = reactive({});
          const numberRangeRepository = computed(() => {
                        return this.repositoryFactory.create('number_range');
                    });
          const numberRangeCriteria = computed(() => {
                        const criteria = new Criteria(1, 25);

                        criteria.addAssociation('type');
                        criteria.addAssociation('numberRangeSalesChannels');

                        return criteria;
                    });
      const getState = () => {
                        if (!numberRange.type.technicalName) {
                            return Promise.resolve();
                        }

                        return this.numberRangeService.previewPattern(
                            numberRange.type.technicalName,
                            '{n}',
                            0,
                        ).then((response) => {
                            if (response.number > 1) {
                                this.state = response.number - 1;
                                return Promise.resolve();
                            }

                            this.state = numberRange.start;
                            return Promise.resolve();
                        });
                    };
      const loadEntityData = async () => {
                        Object.assign(numberRange, await numberRangeRepository.value.get(
                            numberRangeId.value,
                            Shopware.Context.api,
                            numberRangeCriteria.value,
                        ))
;

                        getState();
                        this.splitPattern();
                        await this.loadSalesChannels();
                    };

          return {
            numberRangeId,
            numberRange,
            numberRangeRepository,
            numberRangeCriteria,
            getState,
            loadEntityData,
          };
        },

                
                
            }
`,
    },
];
