/**
 * @sw-package framework
 */
import { computed, reactive } from 'vue';
import ErrorResolverSystemConfig from 'src/core/data/error-resolver.system-config.data';
import ShopwareError from 'src/core/data/ShopwareError';
import { deepCloneWithEntity } from 'src/core/service/extension-api-data.service';
import utils from 'src/core/service/util.service';
import template from './sw-system-config.html.twig';
import './sw-system-config.scss';

const { Mixin } = Shopware;
const {
    object,
    types,
    string: { kebabCase },
} = Shopware.Utils;
const { mapSystemConfigErrors } = Shopware.Component.getComponentHelper();

/**
 * Component which automatically renders all fields for a given system_config schema. It allows the user to edit these
 * configuration values.
 *
 * N.B: This component handles the data completely independently, therefore you need to trigger the saving of
 *      data manually with a $ref. Due to the fact that the data is stored inside this component, destroying
 *      the component could lead to unsaved changes. One primary case for this could be if it will be used
 *      inside tabs. Because if the user changes the tab content then this component gets destroyed and therefore
 *      also the corresponding data.
 */

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['systemConfigApiService'],

    /** @public */
    provide() {
        const systemConfig = reactive({
            actualConfigData: computed(() => this.actualConfigData),
            currentSalesChannelId: computed(() => this.currentSalesChannelId),
            registerValidator: this.registerValidator,
        });

        return {
            swSystemConfig: systemConfig,
            swSystemConfigCurrentSalesChannelId: computed(() => this.currentSalesChannelId),
        };
    },

    emits: ['loading-changed', 'config-changed'],

    mixins: [Mixin.getByName('notification'), Mixin.getByName('sw-inline-snippet')],

    props: {
        domain: {
            required: true,
            type: String,
        },
        salesChannelId: {
            required: false,
            type: String,
            default: null,
        },
        salesChannelSwitchable: {
            type: Boolean,
            required: false,
            default: false,
        },
        // Shows the value of salesChannel=null as placeholder when the salesChannelSwitchable prop is true
        inherit: {
            type: Boolean,
            required: false,
            default: true,
        },
    },

    data() {
        return {
            currentSalesChannelId: this.salesChannelId,
            isLoading: false,
            schema: [],
            /**
             * @deprecated tag:v6.8.0 - Will be removed, use schema instead.
             */
            config: [],
            actualConfigData: {},
            initialConfigData: {},
            validationErrors: {},
            validators: [],
            salesChannelModel: null,
            hasCssFields: false,
            activeTab: null,
            /**
             * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
             */
            isSyncingFromSchema: false,
            /**
             * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
             */
            isSyncingFromConfig: false,
        };
    },

    computed: {
        isNotDefaultSalesChannel() {
            return this.currentSalesChannelId !== null;
        },

        typesWithMapInheritanceSupport() {
            return ['text', 'textarea', 'url', 'password', 'int', 'float', 'checkbox', 'colorpicker'];
        },

        showGlobalSection() {
            return this.showTabs || this.schema.at(0)?.cards.length > 1;
        },

        showTabs() {
            return this.schema?.length > 1;
        },

        tabItems() {
            return this.schema?.map((tab) => {
                return {
                    name: this.getTabName(tab),
                    label:
                        tab.title !== null
                            ? this.getInlineSnippet(tab.title)
                            : this.$t('sw-settings.system-config.tabGeneral'),
                };
            });
        },

        defaultTabItem() {
            return this.schema?.at(0) ? this.getTabName(this.schema.at(0)) : '';
        },
    },

    watch: {
        actualConfigData: {
            handler() {
                this.validationErrors = {};
                this.emitConfig();
            },
            deep: true,
        },

        domain: {
            handler() {
                this.createdComponent();
            },
        },

        isLoading(value) {
            this.$emit('loading-changed', value);
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         */
        schema: {
            handler(newSchema) {
                // @deprecated tag:v6.8.0 - Will be removed together with config data prop.
                if (!Shopware.Feature.isActive('V6_8_0_0')) {
                    if (this.isSyncingFromConfig) {
                        return;
                    }

                    this.isSyncingFromSchema = true;
                    this.config = Shopware.Feature.silence('V6_8_0_0', () => this.schemaToConfig(newSchema));
                    this.$nextTick(() => {
                        this.isSyncingFromSchema = false;
                    });
                }
            },
            deep: true,
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         */
        config: {
            handler(newConfig) {
                // @deprecated tag:v6.8.0 - Will be removed together with config data prop.
                if (!Shopware.Feature.isActive('V6_8_0_0')) {
                    if (this.isSyncingFromSchema) {
                        return;
                    }

                    this.isSyncingFromConfig = true;
                    this.schema = Shopware.Feature.silence('V6_8_0_0', () => this.configToSchema(newConfig, this.schema));
                    this.$nextTick(() => {
                        this.isSyncingFromConfig = false;
                    });
                }
            },
            deep: true,
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        getFieldError(fieldName) {
            const scopeValidationErrors = this.validationErrors[this.currentSalesChannelId];

            if (scopeValidationErrors?.[fieldName]) {
                return scopeValidationErrors[fieldName];
            }

            return mapSystemConfigErrors(ErrorResolverSystemConfig.ENTITY_NAME, this.currentSalesChannelId, fieldName);
        },

        /**
         * Registers a custom validator that runs before the configuration is saved. Returns a function that
         * removes the validator again.
         *
         * A validator can be registered for a config field with `registerValidator(fieldName, validator)`, in
         * which case it receives the current field value and the validation context, or globally with
         * `registerValidator(validator)`, in which case it receives the validation context and receives the
         * current scope config as `value`. It may return a boolean, a message, an error or a promise of those.
         * `true`, `null`, `undefined` and an empty string mark the value as valid.
         *
         * @public
         */
        registerValidator(fieldNameOrValidator, maybeValidator) {
            const hasFieldName = typeof fieldNameOrValidator === 'string';
            const fieldName = hasFieldName ? fieldNameOrValidator : null;
            const validator = hasFieldName ? maybeValidator : fieldNameOrValidator;

            if (typeof validator !== 'function') {
                throw new TypeError('sw-system-config.registerValidator() expects a validator function');
            }

            const entry = { fieldName, validator };
            this.validators.push(entry);

            return () => {
                const index = this.validators.indexOf(entry);
                if (index !== -1) {
                    this.validators.splice(index, 1);
                }
            };
        },

        createValidationError(detail, code, status) {
            return {
                error: new ShopwareError({
                    code: code ?? 'SYSTEM_CONFIG_CUSTOM_VALIDATION',
                    status: status ?? '400',
                    detail,
                }),
                message: detail,
            };
        },

        normalizeValidationError(result) {
            if (result === true || result === null || result === undefined || result === '') {
                return null;
            }

            if (result === false) {
                return this.createValidationError('Invalid value');
            }

            if (result instanceof ShopwareError) {
                return { error: result, message: result.detail || 'Invalid value' };
            }

            if (result instanceof Error) {
                return this.createValidationError(result.message);
            }

            if (typeof result === 'string') {
                return this.createValidationError(result);
            }

            if (typeof result === 'object' && result !== null && typeof result.detail === 'string') {
                return this.createValidationError(result.detail, result.code, result.status);
            }

            return null;
        },

        getValidationValue(fieldName, scopeConfig, salesChannelId = this.currentSalesChannelId) {
            const value = scopeConfig[fieldName];

            if (value !== null && value !== undefined) {
                return value;
            }

            if (salesChannelId !== null) {
                return this.actualConfigData.null?.[fieldName];
            }

            return value;
        },

        getValidationScopeIds() {
            const scopeIds = new Set([this.currentSalesChannelId]);

            Object.keys(this.getChangedConfigData()).forEach((scopeKey) => {
                scopeIds.add(scopeKey === 'null' ? null : scopeKey);
            });

            return [...scopeIds];
        },

        async validateConfig() {
            const fieldErrors = {};
            const messages = [];
            // Copy, so a validator unregistering itself during validation does not mutate the iteration.
            const validators = [...this.validators];

            for (const salesChannelId of this.getValidationScopeIds()) {
                const scopeConfig = this.actualConfigData[salesChannelId] ?? {};
                const scopeFieldErrors = {};
                const context = {
                    actualConfigData: this.actualConfigData,
                    config: scopeConfig,
                    currentSalesChannelId: salesChannelId,
                    salesChannelId,
                };

                for (const { fieldName, validator } of validators) {
                    let result;

                    try {
                        if (fieldName !== null) {
                            result = await validator(this.getValidationValue(fieldName, scopeConfig, salesChannelId), {
                                ...context,
                                fieldName,
                            });
                        } else {
                            result = await validator(scopeConfig, context);
                        }
                    } catch (error) {
                        result = error instanceof Error ? error.message : String(error ?? 'Invalid value');
                    }

                    const validationError = this.normalizeValidationError(result);

                    if (validationError === null) {
                        continue;
                    }

                    if (fieldName !== null) {
                        scopeFieldErrors[fieldName] = validationError.error;
                    }

                    messages.push(validationError.message);
                }

                if (Object.keys(scopeFieldErrors).length > 0) {
                    fieldErrors[salesChannelId] = scopeFieldErrors;
                }
            }

            this.validationErrors = fieldErrors;

            if (messages.length > 0) {
                throw new Error([...new Set(messages)].join('\n'));
            }
        },

        async createdComponent() {
            this.isLoading = true;
            try {
                this.actualConfigData = {};
                this.initialConfigData = {};
                this.hasCssFields = false;
                this.validationErrors = {};

                await this.readConfig();
                await this.readAll();

                this.activeTab = this.getTabName(this.schema.at(0));
            } catch (error) {
                if (error?.response?.data?.errors) {
                    this.createErrorNotification(error.response.data.errors);
                } else {
                    this.createNotificationError({
                        message: this.$t('global.notification.notificationLoadingDataErrorMessage'),
                    });
                }
            } finally {
                this.isLoading = false;
            }
        },

        async readConfig() {
            // @deprecated tag:v6.8.0 - The `if` branch will be removed and only the content of the `else` branch stays, the config data prop goes and the schema comes from `getSchema()` alone.
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                // `silence()` throws on a returned promise, and only the synchronous guard needs the silence.
                let schemaLoading;
                Shopware.Feature.silence('V6_8_0_0', () => {
                    schemaLoading = this.getSchemaForDomain();
                });
                const schema = await schemaLoading;

                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.assignConfigIds(schema);
                });

                this.schema = schema;
            } else {
                this.schema = await this.systemConfigApiService.getSchema(this.domain);
            }

            this.schema.every((tab) => {
                return tab?.cards.every((card) => {
                    return card?.elements.every((field) => {
                        if (field?.config?.css) {
                            this.hasCssFields = true;
                            return false;
                        }
                        return true;
                    });
                });
            });
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         *
         * The modern schema endpoint is the preferred source of truth, but a decorated or overwritten
         * legacy `getConfig` method is still used by extensions. If that method is custom, merge the
         * legacy config into the schema result to keep the compatibility layer intact.
         */
        async getSchemaForDomain() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-system-config.getSchemaForDomain() is deprecated. Will be removed together with config data prop.',
            );
            // Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
            await Promise.resolve();

            const getConfig = this.systemConfigApiService.getConfig;
            const defaultGetConfig = Object.getPrototypeOf(this.systemConfigApiService)?.getConfig;

            const schema = await this.systemConfigApiService.getSchema(this.domain);

            if (typeof getConfig !== 'function' || getConfig === defaultGetConfig) {
                return schema;
            }

            const config = await getConfig.call(this.systemConfigApiService, this.domain);

            if (!Array.isArray(config)) {
                return schema;
            }

            return Shopware.Feature.silence('V6_8_0_0', () => this.configToSchema(config, schema));
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         *
         * Tags cards and elements with an unofficial, internal id (`__configId`). It survives immutable
         * updates (e.g. `card.map((c) => ({ ...c, title }))`) because object spread copies it along with
         * the other properties, so it is used to reliably match cards back to their original tab in
         * `configToSchema`, regardless of mutation style or reordering.
         */
        assignConfigIds(schema) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-system-config.assignConfigIds() is deprecated. Will be removed together with config data prop.',
            );

            (schema ?? []).forEach((tab) => {
                (tab.cards ?? []).forEach((card) => {
                    card.__configId = utils.createId();

                    (card.elements ?? []).forEach((element) => {
                        element.__configId = utils.createId();
                    });
                });
            });
        },

        readAll() {
            this.isLoading = true;
            // Return when data for this salesChannel was already loaded
            if (this.actualConfigData.hasOwnProperty(this.currentSalesChannelId)) {
                this.isLoading = false;
                return Promise.resolve();
            }

            return this.loadCurrentSalesChannelConfig();
        },

        async loadCurrentSalesChannelConfig() {
            this.isLoading = true;

            try {
                const values = await this.systemConfigApiService.getValues(this.domain, this.currentSalesChannelId);

                this.actualConfigData[this.currentSalesChannelId] = values;
                this.initialConfigData[this.currentSalesChannelId] = object.deepCopyObject(values);
            } finally {
                this.isLoading = false;
            }
        },

        async saveAll() {
            await this.validateConfig();

            this.isLoading = true;

            const changedConfigData = this.getChangedConfigData();
            if (!this.hasConfigChanges(changedConfigData)) {
                this.isLoading = false;
                return Promise.resolve();
            }

            const additionalParams = this.hasCacheRelevantChanges(changedConfigData) ? { silent: false } : {};

            return this.systemConfigApiService
                .batchSave(changedConfigData, additionalParams)
                .then(() => {
                    this.initialConfigData = object.deepCopyObject(this.actualConfigData);
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        getChangedConfigData() {
            const changedConfigData = {};

            Object.entries(this.actualConfigData).forEach((entry) => {
                const salesChannelId = entry[0];
                const config = entry[1];
                const initialConfig = this.initialConfigData[salesChannelId] ?? {};
                const changedConfig = {};

                Object.entries(config).forEach((configEntry) => {
                    const key = configEntry[0];
                    const value = configEntry[1];

                    if (types.isEqual(value, initialConfig[key])) {
                        return;
                    }

                    changedConfig[key] = value;
                });

                if (this.hasConfigChanges(changedConfig)) {
                    changedConfigData[salesChannelId] = changedConfig;
                }
            });

            return changedConfigData;
        },

        hasConfigChanges(configData) {
            return Object.keys(configData).length > 0;
        },

        hasCacheRelevantChanges(changedConfigData) {
            const cacheRelevantFieldNames = this.getCacheRelevantFieldNames();

            return Object.values(changedConfigData).some((config) => {
                return Object.keys(config).some((key) => {
                    return cacheRelevantFieldNames.has(key);
                });
            });
        },

        getCacheRelevantFieldNames() {
            const fieldNames = new Set();

            this.schema.forEach((tab) => {
                tab.cards?.forEach((card) => {
                    card.elements?.forEach((element) => {
                        if (element.config?.cacheRelevant === true) {
                            fieldNames.add(element.name);
                        }
                    });
                });
            });

            return fieldNames;
        },

        createErrorNotification(errors) {
            let message = `<div>${this.$t('sw-config-form-renderer.configLoadErrorMessage', {}, errors.length)}</div><ul>`;

            errors.forEach((error) => {
                message = `${message}<li>${error.detail}</li>`;
            });
            message += '</ul>';

            this.createNotificationError({
                message: message,
                autoClose: false,
            });
        },

        onSalesChannelChanged(salesChannelId) {
            this.currentSalesChannelId = salesChannelId;
            this.readAll();
        },

        hasMapInheritanceSupport(element) {
            const componentName = element.config ? element.config.componentName : undefined;

            if (componentName === 'sw-snippet-field') {
                return true;
            }

            return this.typesWithMapInheritanceSupport.includes(element.type);
        },

        getElementBind(element, mapInheritance) {
            const bind = object.deepCopyObject(element);

            if (!this.hasMapInheritanceSupport(element)) {
                delete bind.config.label;
                delete bind.config.helpText;
            } else {
                bind.mapInheritance = mapInheritance;
            }

            // Add select properties
            if (['single-select', 'multi-select'].includes(bind.type)) {
                bind.config.labelProperty = 'name';
                bind.config.valueProperty = 'id';

                if (bind.config.required) {
                    bind.config.hideClearableButton = true;
                }
            }

            if (element.type === 'text-editor') {
                bind.config.componentName = 'sw-text-editor';
            }

            if (bind.config.css && bind.config.helpText === undefined) {
                bind.config.helpText = this.$t('sw-settings.system-config.scssHelpText') + element.config.css;
            }

            return bind;
        },

        getInheritWrapperBind(element) {
            if (this.hasMapInheritanceSupport(element)) {
                return {};
            }

            if (this.isMeteorComponent(element)) {
                return {};
            }

            return {
                label: this.getInlineSnippet(element.config.label),
                helpText: this.getInlineSnippet(element.config.helpText),
            };
        },

        getInheritedValue(element) {
            let value = this.actualConfigData.null[element.name];

            if (typeof value === 'object' && !Array.isArray(value) && value !== null) {
                value = deepCloneWithEntity(value);
            }

            if (value) {
                return value;
            }

            if (element.config?.componentName) {
                const componentName = element.config.componentName;

                if (componentName === 'sw-switch-field') {
                    return false;
                }
            }

            switch (element.type) {
                case 'date':
                case 'datetime':
                case 'single-select':
                case 'colorpicker':
                case 'password':
                case 'url':
                case 'text':
                case 'textarea':
                case 'text-editor': {
                    return '';
                }

                case 'multi-select': {
                    return [];
                }

                case 'checkbox':
                case 'bool': {
                    return false;
                }

                case 'float':
                case 'int': {
                    return 0;
                }

                default: {
                    return null;
                }
            }
        },

        emitConfig() {
            this.$emit('config-changed', this.actualConfigData[this.currentSalesChannelId]);
        },

        kebabCase(value) {
            return kebabCase(value);
        },

        /**
         * New methods for Meteor components
         */
        isMeteorComponent(element) {
            const componentName = element.config ? element.config.componentName : undefined;

            // Special case for sw-text-editor, because we still support the legacy one
            const componentsWithMeteorSupport = ['sw-text-editor'];

            const typesWithMeteorSupport = [
                'bool',
                'switch',
                'text',
                'textarea',
                'url',
                'checkbox',
                'colorpicker',
                'password',
                'date',
                'datetime',
                'time',
                'single-select',
                'multi-select',
                'float',
                'int',
            ];

            return typesWithMeteorSupport.includes(element.type) || componentsWithMeteorSupport.includes(componentName);
        },

        getMeteorElementBind(element, mapInheritance) {
            const bind = {};

            // Bind necessary props to sw-form-field-renderer
            bind.value = mapInheritance?.currentValue;
            bind.type = element.type;
            bind.config = { ...(element.config || {}) };
            bind.error = this.getFieldError(element.name);

            // Inheritance bindings
            // mt-checkbox shows the inheritance switch whenever inheritedValue is not null
            bind.inheritedValue = mapInheritance?.isInheritField ? this.getInheritedValue(element) : null;
            bind.isInheritanceField = mapInheritance?.isInheritField;
            bind.isInherited = mapInheritance?.isInherited;
            bind.disabled = mapInheritance?.isInherited || element.config?.disabled;

            // Handle datepicker date/datetime value format
            if (element.type === 'date') {
                bind.dateType = 'date';
            }

            if (element.type === 'datetime') {
                bind.dateType = 'datetime';
            }

            // Handle select properties
            if (['single-select', 'multi-select'].includes(element.type)) {
                bind.config.labelProperty = 'name';
                bind.config.valueProperty = 'id';

                if (bind.config.required) {
                    bind.config.hideClearableButton = true;
                }
            }

            // Handle multi select
            if (element.type === 'multi-select') {
                bind.enableMultiSelection = true;
            }

            return bind;
        },

        getMeteorElementEventsHandler(element, mapInheritance) {
            const eventHandler = {};

            eventHandler['update:value'] = mapInheritance?.updateCurrentValue;
            eventHandler['inheritance-remove'] = mapInheritance?.removeInheritance;
            eventHandler['inheritance-restore'] = mapInheritance?.restoreInheritance;

            return eventHandler;
        },

        getTabName(tab) {
            return `tab-${tab.name ?? this.schema.indexOf(tab)}`;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         */
        schemaToConfig(schema) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-system-config.schemaToConfig() is deprecated. Will be removed together with config data prop.',
            );

            return (schema ?? []).flatMap((tab) => tab?.cards ?? []);
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         *
         * Finds the tab a card most likely belongs to by counting, per previous tab, how many of the
         * card's elements were already present there. Element names are the actual system config keys,
         * so they are stable and unique across both endpoints, unlike the internal `__configId` which is
         * only assigned to cards that went through `assignConfigIds`. Using majority overlap instead of
         * an exact match keeps the card matched to its tab even if elements were added to or removed from
         * it. Returns null if no element matches, e.g. for cards without elements.
         */
        getTabIndexByElementOverlap(card, elementNameToTabIndex) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-system-config.getTabIndexByElementOverlap() is deprecated. Will be removed together with config data prop.',
            );

            const voteCountByTabIndex = new Map();

            (card.elements ?? []).forEach((element) => {
                const tabIndex = elementNameToTabIndex.get(element.name);
                if (tabIndex === undefined) {
                    return;
                }

                voteCountByTabIndex.set(tabIndex, (voteCountByTabIndex.get(tabIndex) ?? 0) + 1);
            });

            let bestTabIndex = null;
            let bestVoteCount = 0;
            voteCountByTabIndex.forEach((voteCount, tabIndex) => {
                if (voteCount > bestVoteCount) {
                    bestVoteCount = voteCount;
                    bestTabIndex = tabIndex;
                }
            });

            return bestTabIndex;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed together with config data prop.
         *
         * Keeps existing tabs instead of collapsing everything into a single tab. Cards are primarily matched
         * back to their original tab via the internal `__configId` (see assignConfigIds), which is reliable
         * across reordering and immutable updates. This id is not available yet when merging a freshly fetched
         * legacy config (e.g. from a decorated getConfig method) with the schema for the first time, so cards
         * are additionally matched by the tab their elements were previously found in (see
         * getTabIndexByElementOverlap). Cards that cannot be matched at all (e.g. newly added ones, or ones
         * without elements) end up in the general tab (name === null) and are assigned a fresh id, so their
         * tab is tracked correctly from then on.
         */
        configToSchema(config, previousSchema) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-system-config.configToSchema() is deprecated. Will be removed together with config data prop.',
            );

            const cards = config ?? [];
            const previousTabs =
                previousSchema && previousSchema.length > 0
                    ? previousSchema
                    : [
                          {
                              name: null,
                              title: null,
                              cards: [],
                          },
                      ];

            const newSchema = previousTabs.map((tab) => ({ ...tab, cards: [] }));
            const generalTabIndex = previousTabs.findIndex((tab) => tab.name === null);
            const fallbackTabIndex = generalTabIndex !== -1 ? generalTabIndex : newSchema.length - 1;

            const idToTabIndex = new Map();
            const elementNameToTabIndex = new Map();
            previousTabs.forEach((tab, tabIndex) => {
                (tab.cards ?? []).forEach((card) => {
                    if (card.__configId !== undefined) {
                        idToTabIndex.set(card.__configId, tabIndex);
                    }

                    (card.elements ?? []).forEach((element) => {
                        elementNameToTabIndex.set(element.name, tabIndex);
                    });
                });
            });

            cards.forEach((card) => {
                let tabIndex = fallbackTabIndex;

                if (idToTabIndex.has(card.__configId)) {
                    tabIndex = idToTabIndex.get(card.__configId);
                } else {
                    const overlapTabIndex = Shopware.Feature.silence('V6_8_0_0', () =>
                        this.getTabIndexByElementOverlap(card, elementNameToTabIndex),
                    );
                    if (overlapTabIndex !== null) {
                        tabIndex = overlapTabIndex;
                    }
                }

                if (card.__configId === undefined) {
                    card.__configId = utils.createId();
                }

                (card.elements ?? []).forEach((element) => {
                    if (element.__configId === undefined) {
                        element.__configId = utils.createId();
                    }
                });

                newSchema[tabIndex].cards.push(card);
            });

            return newSchema;
        },
    },
};
