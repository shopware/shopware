/**
 * @sw-package framework
 *
 * Data tables for the 22 comment-only 6.8 upgrade codemods.
 */

const axiosInternalFields = {
    axiosV0: "httpClient",
    axiosV1: "httpClient",
    interceptorsV0: "httpClient.interceptors",
    interceptorsV1: "httpClient.interceptors",
    defaultsV0: "httpClient.defaults",
    defaultsV1: "httpClient.defaults",
};

const BASE_SFC = "Write the component as a native setup SFC (<name>.vue with <script setup> and swDefinePublic({ … })); the build generates this call.";
const OVERRIDE_SFC = "Write the override as a native override SFC (<component>.override.vue); the build generates this call.";
const compositionFunctions = {
    createExtendableSetup: `Shopware.Component.createExtendableSetup() is private in 6.8. ${BASE_SFC}`,
    attachOverrides: `Shopware.Component.attachOverrides() is private in 6.8. ${BASE_SFC}`,
    getExposedProps: `Shopware.Component.getExposedProps() is private in 6.8. ${BASE_SFC}`,
    registerNativeExtensionTargets: `Shopware.Component.registerNativeExtensionTargets() is private in 6.8. ${OVERRIDE_SFC}`,
    registerOverrideComponent: `Shopware.Component.registerOverrideComponent() is private in 6.8. ${OVERRIDE_SFC}`,
    getOverrideComponents: `Shopware.Component.getOverrideComponents() is private in 6.8. ${OVERRIDE_SFC}`,
};

const renamedStores = { cmsPageState: "cmsPage", swFlowState: "swFlow", paymentOverviewCardState: "paymentOverviewCard" };
const removedStores = ["usageData"];
const renamedGetters = {
    "notification/getNotificationsObject": "notifications",
    "notification/getGrowlNotificationsObject": "growlNotifications",
    "ruleConditionsConfig/getConfig": "config",
    "swSeoUrl/getNewOrModifiedUrls": "newOrModifiedUrls",
    "swSeoUrl/isLoading": null,
};
const vuexMapHelpers = {
    mapVuexState: "mapState",
    mapVuexGetters: "mapState",
    mapVuexMutations: "mapActions",
    mapVuexActions: "mapActions",
};
const ANY_STORE = "Shopware.Store.get(id)";

function piniaStore(module) {
    if (!module) return { store: ANY_STORE, note: "" };
    const id = Object.hasOwn(renamedStores, module) ? renamedStores[module] : module;
    return { store: `Shopware.Store.get('${id}')`, note: id === module ? "" : ` (Pinia id, the Vuex id was ${module})` };
}

function stateMessage(label, { kind, module = null, name = null, rest = "" }) {
    const { store, note } = piniaStore(module);
    let advice;
    switch (kind) {
        case "get":
            advice = removedStores.includes(module) ? `The Vuex module ${module} has no Pinia store; remove this access.` : `Use ${store}${rest}${note}.`;
            break;
        case "getter": {
            const renamed = Object.hasOwn(renamedGetters, `${module}/${name}`);
            const getter = renamed ? renamedGetters[`${module}/${name}`] : (name ?? "<getter>");
            advice = getter === null ? `The Pinia store ${module} has no ${name} getter; remove this access.` : `Pinia getters are store properties: use ${store}.${getter}${note}${renamed ? ` (the Vuex getter was ${name})` : ""}.`;
            break;
        }
        case "commit":
            advice = `Pinia has no mutations: call an action or assign the state on ${store}${note}.`;
            break;
        case "dispatch":
            advice = `Call the action on the Pinia store: ${store}.${name ?? "<action>"}(…)${note}.`;
            break;
        case "registerModule":
            advice = `Register a Pinia store: Shopware.Store.register({ id: ${module ? `'${module}'` : "id"}, state: () => ({ … }), getters, actions }); mutations become actions.`;
            break;
        case "unregisterModule":
            advice = `Use Shopware.Store.unregister(${module ? `'${module}'` : "id"}).`;
            break;
        case "watch":
            advice = `Use Vue's watch(() => ${ANY_STORE}.<property>, callback).`;
            break;
        case "subscribe":
            advice = `Use ${ANY_STORE}.$subscribe(callback).`;
            break;
        case "subscribeAction":
            advice = `Use ${ANY_STORE}.$onAction(callback).`;
            break;
        case "list":
            advice = "Use Shopware.Store.list().";
            break;
        default:
            advice = `Use the Pinia stores: ${ANY_STORE}.`;
    }
    return `${label} (Vuex) is removed. ${advice}`;
}

module.exports = {
    "no-agentic-commerce-ui": {
        id: "agentic-commerce-ui",
        description: "Marks the Agentic Commerce Administration UI, which 6.8 moves to SwagAgenticCommerce",
        components: {
            "sw-agentic-commerce-tracking-config": "sw-agentic-commerce-tracking-config is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            "sw-sales-channel-detail-agentic-commerce-integration": "sw-sales-channel-detail-agentic-commerce-integration is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
        },
        members: [
            {
                name: "swSalesChannelDetailGetAgenticCommerceExportConfig",
                unique: true,
                message: "The swSalesChannelDetailGetAgenticCommerceExportConfig provide is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "agenticCommerceExportConfig",
                unique: true,
                message: "agenticCommerceExportConfig is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "hasSwagAgenticCommercePlugin",
                unique: true,
                message: "sw-sales-channel-detail.hasSwagAgenticCommercePlugin is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "showAgenticCommerceDeprecationBanner",
                unique: true,
                message: "sw-sales-channel-detail.showAgenticCommerceDeprecationBanner is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "defaultAgenticCommerceExportConfig",
                unique: true,
                message: "sw-sales-channel-detail.defaultAgenticCommerceExportConfig is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "onClickInstallAgenticCommercePlugin",
                unique: true,
                message: "sw-sales-channel-detail.onClickInstallAgenticCommercePlugin() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "validateAgenticCommerceExportConfig",
                unique: true,
                message: "sw-sales-channel-detail.validateAgenticCommerceExportConfig() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "loadAgenticCommerceExportConfig",
                unique: true,
                message: "sw-sales-channel-detail.loadAgenticCommerceExportConfig() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "saveAgenticCommerceExportConfig",
                unique: true,
                message: "sw-sales-channel-detail.saveAgenticCommerceExportConfig() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "resolvedAgenticCommerceExportConfig",
                unique: true,
                message: "sw-sales-channel-detail-base.resolvedAgenticCommerceExportConfig is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "getAgenticCommerceExportElementBind",
                unique: true,
                message: "sw-sales-channel-detail-base.getAgenticCommerceExportElementBind() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "getAgenticCommerceExportCardTitle",
                unique: true,
                message: "sw-sales-channel-detail-base.getAgenticCommerceExportCardTitle() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "getAgenticCommerceExportCardPositionIdentifier",
                unique: true,
                message: "sw-sales-channel-detail-base.getAgenticCommerceExportCardPositionIdentifier() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "onAgenticCommerceExportFieldUpdate",
                unique: true,
                message: "sw-sales-channel-detail-base.onAgenticCommerceExportFieldUpdate() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "isAgenticCommerceSalesChannelType",
                unique: true,
                message: "sw-sales-channel-modal-grid.isAgenticCommerceSalesChannelType() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "showAgenticCommerceType",
                unique: true,
                message: "sw-sales-channel-modal-grid.showAgenticCommerceType() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                name: "prefillAgenticCommerceDefaults",
                unique: true,
                message: "sw-sales-channel-create-base.prefillAgenticCommerceDefaults() is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
            {
                component: [
                    "sw-sales-channel-detail",
                    "sw-sales-channel-detail-base",
                    "sw-sales-channel-create-base",
                    "sw-sales-channel-detail-product-comparison",
                ],
                name: "isAgenticCommerce",
                message: "isAgenticCommerce is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
        ],
        globals: [
            {
                path: "Shopware.Defaults.agenticCommerceTypeId",
                message: "Shopware.Defaults.agenticCommerceTypeId belongs to the Agentic Commerce Administration UI, which moved to SwagAgenticCommerce; SwagAgenticCommerce defines it when the core does not. Install it, or use the sales channel type id '5e29f9890c4d4d519a1c7f9d5c24b7c1'.",
            },
        ],
        literals: [
            {
                value: "sw.sales.channel.detail.agenticCommerceIntegration",
                message: "The route sw.sales.channel.detail.agenticCommerceIntegration is removed from the core, because the Agentic Commerce Administration UI moved to SwagAgenticCommerce. Install it and remove this code.",
            },
        ],
    },
    "no-custom-field-set-loaders": {
        id: "custom-field-set-loaders",
        description: "Marks the custom-field set loader computeds, which 6.8 replaces with customFieldDataProviderService",
        members: [
            {
                component: "sw-bulk-edit-product",
                name: "customFieldSetRepository",
                message: "sw-bulk-edit-product.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('product').",
            },
            {
                component: "sw-bulk-edit-product",
                name: "customFieldSetCriteria",
                message: "sw-bulk-edit-product.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('product').",
            },
            {
                component: "sw-bulk-edit-order",
                name: "customFieldSetRepository",
                message: "sw-bulk-edit-order.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('order').",
            },
            {
                component: "sw-bulk-edit-order",
                name: "customFieldSetCriteria",
                message: "sw-bulk-edit-order.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('order').",
            },
            {
                component: "sw-bulk-edit-customer",
                name: "customFieldSetRepository",
                message: "sw-bulk-edit-customer.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('customer').",
            },
            {
                component: "sw-bulk-edit-customer",
                name: "customFieldSetCriteria",
                message: "sw-bulk-edit-customer.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('customer').",
            },
            {
                component: "sw-settings-units-detail",
                name: "customFieldSetRepository",
                message: "sw-settings-units-detail.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('unit').",
            },
            {
                component: "sw-settings-units-detail",
                name: "customFieldSetCriteria",
                message: "sw-settings-units-detail.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('unit').",
            },
            {
                component: "sw-category-detail",
                name: "customFieldSetRepository",
                message: "sw-category-detail.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('category').",
            },
            {
                component: "sw-category-detail",
                name: "customFieldSetCriteria",
                message: "sw-category-detail.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('category').",
            },
            {
                component: "sw-category-detail",
                name: "customFieldSetLandingPageCriteria",
                message: "sw-category-detail.customFieldSetLandingPageCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('landing_page').",
                unique: true,
            },
            {
                component: "sw-customer-detail-base",
                name: "customFieldSetRepository",
                message: "sw-customer-detail-base.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('customer').",
            },
            {
                component: "sw-customer-detail-base",
                name: "customFieldSetCriteria",
                message: "sw-customer-detail-base.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('customer').",
            },
            {
                component: "sw-customer-detail-addresses",
                name: "customFieldSetRepository",
                message: "sw-customer-detail-addresses.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('customer_address').",
            },
            {
                component: "sw-manufacturer-detail",
                name: "customFieldSetRepository",
                message: "sw-manufacturer-detail.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('product_manufacturer').",
            },
            {
                component: "sw-manufacturer-detail",
                name: "customFieldSetCriteria",
                message: "sw-manufacturer-detail.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('product_manufacturer').",
            },
            {
                component: "sw-order-detail-details",
                name: "customFieldSetRepository",
                message: "sw-order-detail-details.customFieldSetRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('order').",
            },
            {
                component: "sw-order-detail-details",
                name: "customFieldSetCriteria",
                message: "sw-order-detail-details.customFieldSetCriteria is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('order').",
            },
            {
                component: "sw-sales-channel-detail",
                name: "customFieldRepository",
                message: "sw-sales-channel-detail.customFieldRepository is removed. Use Shopware.Service('customFieldDataProviderService').getCustomFieldSets('sales_channel').",
            },
            {
                component: "sw-product-stream-detail",
                name: "customFieldSetRepository",
                message: "sw-product-stream-detail.customFieldSetRepository is removed. Use the customFieldRepository computed for custom fields, or Shopware.Service('customFieldDataProviderService').getCustomFieldSets('product_stream') for the sets.",
            },
        ],
    },
    "no-flag-gated-behaviour": {
        id: "flag-gated-behaviour",
        description: "Marks code that relies on Administration behaviour that 6.8 changes behind the v6.8.0.0 flag",
        declarations: [
            {
                component: "sw-media-library",
                name: "nextMediaCriteria",
                kinds: ["computed"],
                message: "The default sorting of sw-media-library changes from fileName asc to createdAt desc in 6.8. Set sorting explicitly if this override relies on the old order.",
            },
            {
                component: "sw-media-preview-v2",
                name: "buildSourceSet",
                kinds: ["methods"],
                message: "sw-media-preview-v2.buildSourceSet() no longer runs encodeURI() on thumbnail URLs in 6.8, because the server encodes them. Use thumbnail.url as it is.",
            },
            {
                component: "sw-order-send-document-modal",
                name: "onMailTemplateChange",
                kinds: ["methods"],
                message: "sw-order-send-document-modal.onMailTemplateChange() no longer writes the order into mailTemplate.mailTemplateType.templateData in 6.8. The preview loads the order on the server through previewMailTemplate() entities.",
            },
        ],
        encodeThumbnailUrl: {
            message: "Thumbnail URLs are encoded by the server in 6.8, so encodeURI() encodes them twice. Use thumbnail.url as it is.",
        },
        sendMailTemplate: {
            service: "mailService",
            method: "sendMailTemplate",
            templateDataIndex: 7,
            message: "sendMailTemplate() no longer fills templateData from mailTemplateType.templateData. Pass templateData explicitly or use getDataAndSendMailTemplate().",
        },
    },
    "no-legacy-rule-conditions": {
        id: "rule-condition-components",
        description: "Marks the legacy rule condition components, which 6.8 replaces with the generic condition components",
        components: {
            "sw-condition-line-item-in-category": "sw-condition-line-item-in-category is removed. Use sw-condition-generic-line-item for line item conditions or sw-condition-generic otherwise, and configure the fields in Rule::getConfig().",
            "sw-condition-line-item-purchase-price": "sw-condition-line-item-purchase-price is removed. Use sw-condition-generic-line-item and configure the rule in Rule::getConfig() (field type, not isNet).",
            "sw-condition-is-net-select": "sw-condition-is-net-select is removed. The purchase price condition stores type ('gross' or 'net') instead of isNet. Use sw-condition-generic-line-item for line item conditions or sw-condition-generic otherwise, and configure the fields in Rule::getConfig().",
        },
    },
    "no-media-grid-outside-click": {
        id: "media-grid-deselect",
        description: "Marks the outside-click deselection of sw-media-grid, which 6.8 removes",
        events: [
            {
                name: "media-grid-selection-clear",
                message: "sw-media-grid no longer clears the selection on an outside click. Listen to media-item-selection-clear from the media sidebar instead.",
            },
        ],
        members: [
            {
                component: "sw-media-grid",
                name: "nonDeselectingComponents",
                message: "sw-media-grid.nonDeselectingComponents is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "clearSelectionOnClickOutside",
                message: "sw-media-grid.clearSelectionOnClickOutside() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "originatesFromExcludedComponent",
                message: "sw-media-grid.originatesFromExcludedComponent() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "isEmittedFromChildren",
                message: "sw-media-grid.isEmittedFromChildren() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "emitSelectionCleared",
                message: "sw-media-grid.emitSelectionCleared() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "createdComponent",
                kinds: ["methods"],
                message: "sw-media-grid.createdComponent() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
            {
                component: "sw-media-grid",
                name: "beforeDestroyComponent",
                kinds: ["methods"],
                message: "sw-media-grid.beforeDestroyComponent() is removed without replacement. The media sidebar clears the selection with media-item-selection-clear instead.",
            },
        ],
    },
    "no-order-detail-loading-members": {
        id: "order-detail-store",
        description: "Marks the order detail loading and editing members that 6.8 moves into the swOrderDetail store",
        members: [
            {
                name: "swOrderDetailOnCreatedByIdChange",
                unique: true,
                message: "The swOrderDetailOnCreatedByIdChange provide of sw-order-detail is removed without replacement. Read order.createdById instead.",
            },
            {
                name: "swOrderDetailOnLoadingChange",
                unique: true,
                message: "The swOrderDetailOnLoadingChange provide of sw-order-detail is removed. Use Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                name: "swOrderDetailOnEditingChange",
                unique: true,
                message: "The swOrderDetailOnEditingChange provide of sw-order-detail is removed. Use Shopware.Store.get('swOrderDetail').editing = value.",
            },
            {
                name: "updateCreatedById",
                unique: true,
                message: "sw-order-detail.updateCreatedById() is removed without replacement. Read order.createdById instead.",
            },
            {
                name: "onSaveAndReload",
                unique: true,
                message: "sw-order-detail.onSaveAndReload() is removed. Use saveAndReload().",
            },
            {
                name: "onUpdateEditing",
                unique: true,
                message: "sw-order-detail.onUpdateEditing() is removed. Use updateEditing(value) or Shopware.Store.get('swOrderDetail').editing = value.",
            },
            {
                component: "sw-order-detail",
                name: "isEditing",
                message: "sw-order-detail.isEditing is removed. Use the editing computed (Shopware.Store.get('swOrderDetail').editing).",
            },
            {
                component: "sw-order-detail",
                name: "createdById",
                message: "sw-order-detail.createdById is removed without replacement. Read order.createdById instead.",
            },
            {
                component: "sw-order-detail",
                name: "isLoading",
                message: "sw-order-detail.isLoading is removed. Read loading.order and write with Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                component: "sw-order-detail",
                name: "onChangeLanguage",
                kinds: ["methods"],
                message: "sw-order-detail.onChangeLanguage() is removed without replacement. It did nothing.",
            },
            {
                component: "sw-order-detail",
                name: "onStartEditing",
                kinds: ["methods"],
                message: "sw-order-detail.onStartEditing() is removed without replacement. It did nothing.",
            },
            {
                component: "sw-order-detail",
                name: "onUpdateLoading",
                message: "sw-order-detail.onUpdateLoading() is removed. Use Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                component: "sw-order-detail-general",
                name: "isSaveSuccessful",
                message: "The isSaveSuccessful prop of sw-order-detail-general is removed without replacement. Read Shopware.Store.get('swOrderDetail').savedSuccessful instead.",
            },
            {
                component: "sw-order-detail-general",
                name: "isLoading",
                message: "sw-order-detail-general.isLoading is removed. Use loading.order, or Shopware.Store.get('swOrderDetail').isLoading for any loading state.",
            },
            {
                component: "sw-order-detail-general",
                name: "updateLoading",
                message: "sw-order-detail-general.updateLoading() is removed. Use Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                component: "sw-order-detail-details",
                name: "isSaveSuccessful",
                message: "The isSaveSuccessful prop of sw-order-detail-details is removed without replacement. Read Shopware.Store.get('swOrderDetail').savedSuccessful instead.",
            },
            {
                component: "sw-order-detail-details",
                name: "isLoading",
                message: "sw-order-detail-details.isLoading is removed. Use Shopware.Store.get('swOrderDetail').loading.order, or .isLoading for any loading state.",
            },
            {
                component: "sw-order-detail-details",
                name: "updateLoading",
                message: "sw-order-detail-details.updateLoading() is removed. Use Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                component: "sw-order-detail-documents",
                name: "isV68Active",
                message: "sw-order-detail-documents.isV68Active is removed without replacement. Use Shopware.Feature.isActive('v6.8.0.0') if you still need it.",
            },
        ],
        events: [
            {
                component: ["sw-order-detail-general", "sw-order-detail-details", "sw-order-detail-documents"],
                name: "loading-change",
                message: "sw-order-detail no longer listens to loading-change from its views. Use Shopware.Store.get('swOrderDetail').setLoading(['order', value]).",
            },
            {
                component: ["sw-order-detail-general", "sw-order-detail-details", "sw-order-detail-documents"],
                name: "editing-change",
                message: "sw-order-detail no longer listens to editing-change from its views. Use Shopware.Store.get('swOrderDetail').editing = value.",
            },
            {
                component: ["sw-order-detail-general", "sw-order-detail-details", "sw-order-detail-documents"],
                name: "created-by-id-change",
                message: "sw-order-detail no longer listens to created-by-id-change from its views. Remove the event.",
            },
        ],
        routerView: {
            attributes: [
                "is-editing",
                "is-save-successful",
                "@created-by-id-change",
                "@loading-change",
                "@editing-change",
            ],
            message: "sw-order-detail no longer passes is-editing and is-save-successful to its router-view or listens to created-by-id-change, loading-change and editing-change. Use the swOrderDetail store (editing, savedSuccessful, setLoading(['order', value])).",
        },
    },
    "no-order-detail-shipping-costs": {
        id: "order-shipping-costs",
        description: "Marks the shipping cost members of sw-order-detail-details, which 6.8 moves to sw-order-detail-general",
        members: [
            {
                component: "sw-order-detail-details",
                name: "shippingCosts",
                message: "sw-order-detail-details.shippingCosts is removed. Shipping costs are edited in sw-order-detail-general (data shippingCosts, onShippingChargeUpdated(amount) and onShippingChargeEdited()).",
            },
            {
                component: "sw-order-detail-details",
                name: "onShippingChargeEdited",
                message: "Shipping costs are no longer edited in sw-order-detail-details. Override onShippingChargeEdited() in sw-order-detail-general instead; it takes no argument and reads this.shippingCosts.",
            },
            {
                component: "sw-order-detail-details",
                name: "currency",
                kinds: ["computed"],
                message: "sw-order-detail-details.currency is removed without replacement. Read order.currency instead.",
            },
        ],
    },
    "no-order-promotion-toggle": {
        id: "order-promotion-toggle",
        description: "Marks the automatic promotion toggle of the order detail page, which 6.8 replaces with applyAutomaticPromotions()",
        members: [
            {
                component: "sw-order-promotion-field",
                name: "automaticPromotions",
                message: "sw-order-promotion-field.automaticPromotions is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "hasAutomaticPromotions",
                message: "sw-order-promotion-field.hasAutomaticPromotions is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "changesetGenerator",
                message: "sw-order-promotion-field.changesetGenerator is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "hasOrderUnsavedChanges",
                message: "sw-order-promotion-field.hasOrderUnsavedChanges is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "disabledAutoPromotions",
                message: "sw-order-promotion-field.disabledAutoPromotions is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "createdComponent",
                kinds: ["methods"],
                message: "sw-order-promotion-field.createdComponent() is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "emitLoadingChange",
                message: "sw-order-promotion-field.emitLoadingChange() is removed. Use Shopware.Store.get('swOrderDetail').setLoading(['recalculation', state]).",
            },
            {
                component: "sw-order-promotion-field",
                name: "handleUnsavedOrderChangesResponse",
                message: "sw-order-promotion-field.handleUnsavedOrderChangesResponse() is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
            {
                component: "sw-order-promotion-field",
                name: "deleteAutomaticPromotions",
                message: "sw-order-promotion-field.deleteAutomaticPromotions() is removed. Use applyAutomaticPromotions().",
            },
            {
                component: "sw-order-promotion-field",
                name: "toggleAutomaticPromotions",
                message: "sw-order-promotion-field.toggleAutomaticPromotions(state) is removed. Use applyAutomaticPromotions(); it takes no argument.",
            },
            {
                component: "sw-order-promotion-field",
                name: "getLineItemByPromotionCode",
                message: "sw-order-promotion-field.getLineItemByPromotionCode() is removed without replacement. The field applies automatic promotions with applyAutomaticPromotions() now.",
            },
        ],
        calls: [
            {
                service: "orderService",
                method: "toggleAutomaticPromotions",
                message: "orderService.toggleAutomaticPromotions() is removed. Use orderService.applyAutomaticPromotions(orderId, versionId); it responds with { errors } instead of a cart.",
            },
        ],
        literals: [
            {
                value: /\/toggleAutomaticPromotions\b/,
                message: "The Admin API route /api/_action/order/{orderId}/toggleAutomaticPromotions is removed. Use /api/_action/order/{orderId}/applyAutomaticPromotions; it responds with { errors } instead of a cart.",
            },
        ],
    },
    "no-product-advanced-mode": {
        id: "product-advanced-mode",
        description: "Marks the product detail advanced mode, which 6.8 removes without replacement",
        components: {
            "sw-product-settings-mode": "sw-product-settings-mode is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
        },
        members: [
            {
                name: "advancedModeSetting",
                unique: true,
                message: "advancedModeSetting is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "advanceModeEnabled",
                unique: true,
                message: "advanceModeEnabled is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "getModeSettingGeneralTab",
                unique: true,
                message: "sw-product-detail.getModeSettingGeneralTab is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "getModeSettingSpecificationsTab",
                unique: true,
                message: "sw-product-detail.getModeSettingSpecificationsTab is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "showAdvanceModeSetting",
                unique: true,
                message: "sw-product-detail.showAdvanceModeSetting is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "initAdvancedModeSettings",
                unique: true,
                message: "sw-product-detail.initAdvancedModeSettings() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "createUserModeSetting",
                unique: true,
                message: "sw-product-detail.createUserModeSetting() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "getAdvancedModeDefaultSetting",
                unique: true,
                message: "sw-product-detail.getAdvancedModeDefaultSetting() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "getAdvancedModeSetting",
                unique: true,
                message: "sw-product-detail.getAdvancedModeSetting() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "saveAdvancedMode",
                unique: true,
                message: "sw-product-detail.saveAdvancedMode() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                name: "changeModeSettings",
                unique: true,
                message: "sw-product-detail.changeModeSettings() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                component: "sw-product-detail",
                name: "onChangeSetting",
                message: "sw-product-detail.onChangeSetting() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                component: "sw-product-detail",
                name: "onChangeSettingItem",
                message: "sw-product-detail.onChangeSettingItem() is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
            {
                component: [
                    "sw-product-detail",
                    "sw-product-detail-base",
                    "sw-product-detail-specifications",
                    "sw-product-price-form",
                    "sw-product-deliverability-form",
                    "sw-product-deliverability-downloadable-form",
                    "sw-product-category-form",
                ],
                name: "showModeSetting",
                message: "showModeSetting is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
        ],
        literals: [
            {
                value: "mode.setting.advancedModeSettings",
                message: "The user config key mode.setting.advancedModeSettings is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
            },
        ],
        store: {
            id: "swProductDetail",
            members: ["advancedModeSetting", "advanceModeEnabled", "showModeSetting"],
            loadingKey: "advancedMode",
            loadingMessage: "The loading state advancedMode of the swProductDetail store (setLoading(['advancedMode', …]), loading.advancedMode) is removed with the product detail advanced mode, without replacement. All tabs and cards of the product detail page are always visible.",
        },
    },
    "no-product-states": {
        id: "product-states",
        description: "Marks product states, which 6.8 replaces with the product type",
        members: [
            {
                name: "productStates",
                unique: true,
                message: "productStates is removed. Use productType, one type instead of a list: this.productType === 'digital' (is-physical → physical, is-download → digital).",
            },
            {
                name: "creationStates",
                unique: true,
                message: "creationStates is removed. Use creationType, one type instead of a list, also as query of the route sw.product.create (is-physical → physical, is-download → digital).",
            },
            {
                name: "currentProductStates",
                unique: true,
                message: "sw-product-detail-variants.currentProductStates is removed. Use currentProductType, one type instead of a list (is-physical → physical, is-download → digital).",
            },
            {
                name: "productStateOptions",
                unique: true,
                message: "sw-product-stream-value.productStateOptions is removed. Use productTypeOptions with the values physical and digital.",
            },
            {
                component: "sw-product-list",
                name: "productTypeOptions",
                message: "sw-product-list.productTypeOptions is removed. Use the productTypes computed (['physical', 'digital']).",
            },
        ],
        literals: [
            {
                value: "product-states-filter",
                message: "The product list filter product-states-filter is removed. Use product-type-filter, which filters the property type.",
            },
            {
                value: "product_state_list",
                message: "The product stream field type product_state_list is removed. Use product_type.",
            },
            {
                value: "cartLineItemProductStates",
                message: "The rule condition cartLineItemProductStates is removed. Use cartLineItemProductType.",
            },
            {
                value: "product.states",
                message: "The product field states is removed. Use type ('physical' or 'digital').",
            },
        ],
        stateValues: [
            {
                value: "is-physical",
                message: "The product state 'is-physical' is removed. Use the product type 'physical' (product.type, productType, creationType).",
            },
            {
                value: "is-download",
                message: "The product state 'is-download' is removed. Use the product type 'digital' (product.type, productType, creationType).",
            },
        ],
        statesProperty: {
            objects: /(product|variant)$/i,
            targetPrefix: "sw-product",
            exclude: /countr|machine/i,
            message: "product.states is removed. Use product.type, one type instead of a list (is-physical → physical, is-download → digital).",
        },
    },
    "no-removed-cms-helpers": {
        id: "cms-helpers",
        description: "Marks the CMS page override helpers that 6.8 removes from sw-cms-detail, sw-category-detail and sw-product-detail",
        members: [
            {
                component: ["sw-cms-detail", "sw-cms-create"],
                name: "resetCmsPageState",
                message: "sw-cms-detail.resetCmsPageState() is removed. Override or call resetRelatedStores() instead; it resets the cmsPage, swCategoryDetail and swProductDetail stores.",
            },
            {
                name: "extractSlotOverrides",
                unique: true,
                message: "sw-category-detail.extractSlotOverrides() is removed without replacement; the layout editor now writes slot config changes back to the entity itself.",
            },
            {
                name: "getCmsPageOverrides",
                unique: true,
                message: "getCmsPageOverrides() of sw-category-detail and sw-product-detail is removed without replacement; the layout editor now writes slot config changes back to the entity itself.",
            },
            {
                name: "deleteSpecifcKeys",
                unique: true,
                message: "deleteSpecifcKeys() of sw-category-detail and sw-product-detail is removed without replacement; the layout editor now writes slot config changes back to the entity itself.",
            },
        ],
    },
    "no-removed-mail-template-api": {
        id: "mail-template-api",
        description: "Marks the mail template service methods, routes and component members that 6.8 removes",
        calls: [
            {
                service: "mailService",
                method: "testMailTemplate",
                message: "mailService.testMailTemplate() is removed. Use sendMailTemplate(recipient, recipient, mailTemplate, mailTemplateMedia, salesChannelId, true, documentIds, {}, mailTemplateTypeId, mailTemplateId) and pass the template data instead of {} where the template needs it; 6.8 no longer falls back to mailTemplate.mailTemplateType.templateData.",
            },
            {
                service: "mailService",
                method: "buildRenderPreview",
                message: "mailService.buildRenderPreview() and /api/_action/mail-template/build are removed. Use mailService.previewMailTemplate(mailTemplateId, entities, templateData, salesChannelId) for a saved template or mailService.simulateMailTemplate(templateParts, eventName, salesChannelId) for unsaved content.",
            },
        ],
        literals: [
            {
                value: /\/_action\/mail-template\/build$/,
                message: "mailService.buildRenderPreview() and /api/_action/mail-template/build are removed. Use mailService.previewMailTemplate(mailTemplateId, entities, templateData, salesChannelId) for a saved template or mailService.simulateMailTemplate(templateParts, eventName, salesChannelId) for unsaved content.",
            },
            {
                value: /\/_action\/mail-template\/validate$/,
                message: "/api/_action/mail-template/validate is removed. Render the template with /api/_action/mail-template/preview (mailService.previewMailTemplate()) to validate it.",
            },
        ],
        members: [
            {
                component: "sw-mail-template-detail",
                name: "hasTemplateData",
                message: "sw-mail-template-detail.hasTemplateData is removed without replacement, together with the stored mail_template_type.template_data.",
            },
            {
                component: "sw-mail-template-detail",
                name: "mailPreviewContent",
                message: "sw-mail-template-detail.mailPreviewContent() is removed without replacement. The preview is rendered on the server by simulateMailPreview() and shown in sw-mail-template-preview-modal.",
            },
            {
                component: "sw-mail-template-detail",
                name: "replaceContent",
                message: "sw-mail-template-detail.replaceContent() is removed without replacement. The preview is rendered on the server by simulateMailPreview() and shown in sw-mail-template-preview-modal.",
            },
            {
                component: ["sw-mail-template-list", "sw-mail-header-footer-list"],
                name: "searchTerm",
                kinds: ["props", "watch"],
                message: "The searchTerm prop and watcher of sw-mail-template-list and sw-mail-header-footer-list are removed. The lists read the search term from the route through the listing mixin (this.term).",
            },
        ],
        searchTermTags: ["sw-mail-template-list", "sw-mail-header-footer-list"],
        searchTermAttributeMessage: "sw-mail-template-list and sw-mail-header-footer-list no longer have a search-term prop; they read the search term from the route. Remove this attribute.",
    },
    "no-removed-module-members": {
        id: "settings-product-promotion-members",
        description: "Marks removed members of the settings, product and promotion modules",
        components: {
            "sw-settings-services-dashboard-banner": "sw-settings-services-dashboard-banner is removed without replacement. The services banner is no longer shown on the dashboard.",
            "sw-promotion-v2-empty-state-hero": "sw-promotion-v2-empty-state-hero is removed without replacement. The promotion list uses mt-empty-state.",
        },
        members: [
            {
                name: "hideSettingRenameBanner",
                unique: true,
                message: "sw-settings-index.hideSettingRenameBanner is removed without replacement. The rename notice is a dismissible notice from changeNotices now.",
            },
            {
                name: "onCloseSettingRenameBanner",
                unique: true,
                message: "sw-settings-index.onCloseSettingRenameBanner() is removed without replacement. The rename notice is a dismissible notice from changeNotices now.",
            },
            {
                component: "sw-settings-index",
                name: "getUserConfig",
                message: "sw-settings-index.getUserConfig() is removed without replacement. It only loaded the hidden state of the rename banner.",
            },
            {
                component: "sw-settings-customer-group-detail",
                name: "seoUrlRepository",
                message: "sw-settings-customer-group-detail.seoUrlRepository is removed without replacement. SEO URLs are built in the template from salesChannel.seoUrls and domain.url.",
            },
            {
                component: "sw-settings-customer-group-detail",
                name: "seoUrlCriteria",
                message: "sw-settings-customer-group-detail.seoUrlCriteria is removed without replacement. SEO URLs are built in the template from salesChannel.seoUrls and domain.url.",
            },
            {
                component: "sw-settings-customer-group-detail",
                name: "loadSeoUrls",
                message: "sw-settings-customer-group-detail.loadSeoUrls() is removed without replacement. SEO URLs are built in the template from salesChannel.seoUrls and domain.url.",
            },
            {
                component: "sw-settings-customer-group-detail",
                name: "getSeoUrl",
                message: "sw-settings-customer-group-detail.getSeoUrl() is removed without replacement. SEO URLs are built in the template from salesChannel.seoUrls and domain.url.",
            },
            {
                name: "shippingRuleFilterCriteria",
                unique: true,
                message: "sw-settings-shipping-price-matrix.shippingRuleFilterCriteria is removed. Use ruleFilterCriteria.",
            },
            {
                name: "selectedNumberRangeSalesChannels",
                unique: true,
                message: "sw-settings-number-range-detail.selectedNumberRangeSalesChannels is removed. Use the selectedSalesChannelsCollection data.",
            },
            {
                component: "sw-settings-number-range-detail",
                name: "loadSalesChannels",
                message: "sw-settings-number-range-detail.loadSalesChannels() is removed. Use buildSelectedSalesChannelsCollection().",
            },
            {
                name: "productSortingEntityCriteria",
                unique: true,
                message: "sw-settings-listing-option-base.productSortingEntityCriteria is removed without replacement. It was not used.",
            },
            {
                name: "customFieldSetIDs",
                unique: true,
                message: "sw-settings-listing-option-criteria-grid.customFieldSetIDs is removed without replacement. The grid filters custom fields by customFieldSet.relations.entityName directly.",
            },
            {
                name: "customFieldSetRelationsRepository",
                unique: true,
                message: "sw-settings-listing-option-criteria-grid.customFieldSetRelationsRepository is removed without replacement. The grid filters custom fields by customFieldSet.relations.entityName directly.",
            },
            {
                name: "customFieldsRelationsCriteria",
                unique: true,
                message: "sw-settings-listing-option-criteria-grid.customFieldsRelationsCriteria is removed without replacement. The grid filters custom fields by customFieldSet.relations.entityName directly.",
            },
            {
                name: "fetchCustomFieldSetIds",
                unique: true,
                message: "sw-settings-listing-option-criteria-grid.fetchCustomFieldSetIds() is removed without replacement. The grid filters custom fields by customFieldSet.relations.entityName directly.",
            },
            {
                component: "sw-settings-language-list",
                name: "filterSidebarItem",
                message: "sw-settings-language-list.filterSidebarItem is removed without replacement. The language list has no filter sidebar anymore.",
            },
            {
                component: "sw-settings-language-list",
                name: "registerFilterSidebarItem",
                message: "sw-settings-language-list.registerFilterSidebarItem() is removed without replacement. The language list has no filter sidebar anymore.",
            },
            {
                component: "sw-settings-language-list",
                name: "openFilterSidebar",
                message: "sw-settings-language-list.openFilterSidebar() is removed without replacement. The language list has no filter sidebar anymore.",
            },
            {
                component: "sw-settings-document-detail",
                name: "selectedType",
                message: "sw-settings-document-detail.selectedType is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "isSaveSuccessful",
                message: "sw-settings-document-detail.isSaveSuccessful is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "isShowCountriesSelect",
                message: "sw-settings-document-detail.isShowCountriesSelect is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "countryRepository",
                message: "sw-settings-document-detail.countryRepository is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "documentTypeRepository",
                message: "sw-settings-document-detail.documentTypeRepository is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "documentBaseConfigSalesChannelRepository",
                message: "sw-settings-document-detail.documentBaseConfigSalesChannelRepository is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "loadAvailableSalesChannel",
                message: "sw-settings-document-detail.loadAvailableSalesChannel() is removed without replacement.",
            },
            {
                component: "sw-settings-document-detail",
                name: "showOption",
                message: "sw-settings-document-detail.showOption() is removed without replacement.",
            },
            {
                component: "sw-settings-document-list",
                name: "expandButtonClass",
                message: "sw-settings-document-list.expandButtonClass is removed without replacement.",
            },
            {
                component: "sw-settings-document-list",
                name: "collapseButtonClass",
                message: "sw-settings-document-list.collapseButtonClass is removed without replacement.",
            },
            {
                component: "sw-settings-snippet-set-list",
                name: "onClone",
                message: "sw-settings-snippet-set-list.onClone() is removed without replacement. The duplicate action calls onConfirmClone(id) directly, without a modal.",
            },
            {
                component: "sw-settings-snippet-set-list",
                name: "closeCloneModal",
                message: "sw-settings-snippet-set-list.closeCloneModal() is removed without replacement. The duplicate action calls onConfirmClone(id) directly, without a modal.",
            },
            {
                component: "sw-settings-snippet-set-list",
                name: "getNoPermissionsTooltip",
                message: "sw-settings-snippet-set-list.getNoPermissionsTooltip() is removed without replacement.",
            },
            {
                component: "sw-settings-snippet-list",
                name: "inlineSaveSuccessMessage",
                message: "sw-settings-snippet-list.inlineSaveSuccessMessage() is removed without replacement.",
            },
            {
                component: "sw-settings-snippet-list",
                name: "createSuccessMessage",
                message: "sw-settings-snippet-list.createSuccessMessage() is removed without replacement.",
            },
            {
                component: "sw-settings-cache-index",
                name: "processSuccess",
                message: "sw-settings-cache-index.processSuccess is removed without replacement.",
            },
            {
                component: "sw-settings-cache-index",
                name: "resetButtons",
                message: "sw-settings-cache-index.resetButtons() is removed without replacement.",
            },
            {
                component: "sw-product-cross-selling-form",
                name: "productCrossSellingRepository",
                message: "sw-product-cross-selling-form.productCrossSellingRepository is removed without replacement. It was not used.",
            },
            {
                name: "crossSellingAssigmentRepository",
                unique: true,
                message: "sw-product-cross-selling-form.crossSellingAssigmentRepository is removed without replacement. It was not used.",
            },
            {
                component: "sw-product-cross-selling-form",
                name: "disablePositioning",
                message: "sw-product-cross-selling-form.disablePositioning is removed without replacement. It was not used.",
            },
            {
                component: ["sw-product-clone-modal", "sw-product-modal-variant-generation"],
                name: "progressInPercentage",
                message: "progressInPercentage of sw-product-clone-modal and sw-product-modal-variant-generation is removed without replacement.",
            },
            {
                component: "sw-product-packaging-form",
                name: "isLoading",
                message: "sw-product-packaging-form.isLoading is removed without replacement. It was not used.",
            },
            {
                name: "loadConfigSettingGroups",
                unique: true,
                message: "sw-product-detail-variants.loadConfigSettingGroups() is removed without replacement.",
            },
            {
                component: ["sw-product-detail-base", "sw-bulk-edit-product-media"],
                name: "mediaDefaultFolderRepository",
                message: "mediaDefaultFolderRepository is removed. Use Shopware.Service('mediaDefaultFolderService').getDefaultFolderId('product').",
            },
            {
                component: ["sw-product-detail-base", "sw-bulk-edit-product-media"],
                name: "mediaDefaultFolderCriteria",
                message: "mediaDefaultFolderCriteria is removed. Use Shopware.Service('mediaDefaultFolderService').getDefaultFolderId('product').",
            },
            {
                component: ["sw-promotion-v2-cart-condition-form", "sw-promotion-discount-component"],
                name: "ruleFilter",
                kinds: ["computed"],
                message: "This ruleFilter computed is removed. It equals the default ruleFilter of sw-select-rule-create; drop the :rule-filter binding.",
            },
            {
                component: ["sw-promotion-v2-settings-rule-selection", "sw-promotion-v2-settings-trigger"],
                name: "ruleCriteria",
                message: "This ruleCriteria computed is removed. It equals the default ruleFilter of sw-select-rule-create; drop the :rule-filter binding.",
            },
            {
                name: "personaRuleFilter",
                unique: true,
                message: "sw-promotion-v2-conditions.personaRuleFilter is removed. It equals the default ruleFilter of sw-select-rule-create; drop the :rule-filter binding.",
            },
            {
                name: "cartConditionsRuleFilter",
                unique: true,
                message: "sw-promotion-v2-conditions.cartConditionsRuleFilter is removed. It equals the default ruleFilter of sw-select-rule-create; drop the :rule-filter binding.",
            },
            {
                name: "orderConditionsFilter",
                unique: true,
                message: "sw-promotion-v2-conditions.orderConditionsFilter is removed. It equals the default ruleFilter of sw-select-rule-create; drop the :rule-filter binding.",
            },
            {
                name: "maxValueAdvancedPricesTooltip",
                unique: true,
                message: "sw-promotion-discount-component.maxValueAdvancedPricesTooltip is removed without replacement.",
            },
            {
                component: "sw-promotion-detail-discounts",
                name: "deleteDiscountId",
                kinds: ["data"],
                message: "sw-promotion-detail-discounts.deleteDiscountId is removed without replacement.",
            },
            {
                component: "sw-promotion-detail-discounts",
                name: "repository",
                kinds: ["data"],
                message: "sw-promotion-detail-discounts.repository is removed without replacement.",
            },
        ],
        literals: [
            {
                value: "settings.hideRenameBanner",
                message: "The user config key settings.hideRenameBanner is removed without replacement. The rename notice is a dismissible notice from changeNotices now.",
            },
        ],
    },
    "no-removed-service-methods": {
        id: "service-calls",
        description: "Marks calls of service methods that 6.8 removes",
        calls: [
            {
                service: "integrationService",
                method: "updateAdmin",
                message: "integrationService.updateAdmin() is removed. Set `integration.admin` on the entity and save it with `Shopware.Service('repositoryFactory').create('integration').save(integration)`.",
            },
            {
                service: "validationService",
                method: "email",
                message: "validationService.email() is removed. Use `await Shopware.Service('validationApiService').validateEmailAddress(value)`; it is async and validates on the server.",
            },
            {
                service: "numberRangeService",
                method: "previewPattern",
                message: "numberRangeService.previewPattern() is removed with the type-based preview route. Use `previewPatternByNumberRangeId(numberRangeId, pattern, start)` with the id of a saved number range.",
            },
        ],
        namedImports: [
            {
                source: "src/core/service/validation.service",
                name: "email",
                message: "validationService.email() is removed. Use `await Shopware.Service('validationApiService').validateEmailAddress(value)`; it is async and validates on the server.",
            },
        ],
    },
    "no-sw-text-editor": {
        id: "sw-text-editor",
        description: "Marks sw-text-editor and its sub-components, which 6.8 replaces with mt-text-editor",
        components: {
            "sw-text-editor": "sw-text-editor is removed. Use mt-text-editor: v-model:value → v-model, @update:value → @update:model-value, button-config → custom-buttons, allow-inline-data-mapping → createTextEditorDataMappingButton() from Shopware.Component.getComponentHelper() in custom-buttons. sanitize-*, vertical-align and enable-transparent-background have no replacement.",
            "sw-text-editor-toolbar": "sw-text-editor-toolbar is removed with sw-text-editor. Configure the toolbar of mt-text-editor with custom-buttons, excluded-buttons and the #button_<name> slots.",
            "sw-text-editor-toolbar-button": "sw-text-editor-toolbar-button is removed with sw-text-editor. Add toolbar buttons to mt-text-editor with custom-buttons or a #button_<name> slot.",
            "sw-text-editor-toolbar-table-button": "sw-text-editor-toolbar-table-button is removed with sw-text-editor. mt-text-editor has built-in table support.",
            "sw-text-editor-table-toolbar": "sw-text-editor-table-toolbar is removed with sw-text-editor. mt-text-editor has built-in table support.",
            "sw-text-editor-link-menu": "sw-text-editor-link-menu is removed with sw-text-editor. mt-text-editor edits links with sw-text-editor-toolbar-button-link in its #button_link slot.",
        },
    },
    "no-system-config-config": {
        id: "system-config-schema",
        description: "Marks the config data of sw-system-config and systemConfigApiService.getConfig(), which 6.8 replaces with schema and getSchema()",
        calls: [
            {
                service: "systemConfigApiService",
                method: "getConfig",
                message: "systemConfigApiService.getConfig() is removed. Use getSchema(domain) (since 6.7.16.0); it returns tabs [{ name, title, cards }] instead of cards.",
            },
        ],
        members: [
            {
                component: "sw-system-config",
                name: "config",
                kinds: ["data", "watch"],
                message: "sw-system-config no longer has the flat config data or the config loop variable around sw_system_config_content_card. Use schema (tabs with cards, this.schema.flatMap((tab) => tab.cards)) or tab.cards inside the tab loop.",
            },
            {
                component: "sw-system-config",
                name: "isSyncingFromSchema",
                message: "sw-system-config.isSyncingFromSchema is removed without replacement. It only synced the removed config data with schema.",
            },
            {
                component: "sw-system-config",
                name: "isSyncingFromConfig",
                message: "sw-system-config.isSyncingFromConfig is removed without replacement. It only synced the removed config data with schema.",
            },
            {
                component: "sw-system-config",
                name: "getSchemaForDomain",
                message: "sw-system-config.getSchemaForDomain() is removed. Use this.systemConfigApiService.getSchema(this.domain).",
            },
            {
                component: "sw-system-config",
                name: "assignConfigIds",
                message: "sw-system-config.assignConfigIds() is removed without replacement. It only synced the removed config data with schema.",
            },
            {
                component: "sw-system-config",
                name: "schemaToConfig",
                message: "sw-system-config.schemaToConfig() is removed without replacement. It only synced the removed config data with schema.",
            },
            {
                component: "sw-system-config",
                name: "getTabIndexByElementOverlap",
                message: "sw-system-config.getTabIndexByElementOverlap() is removed without replacement. It only synced the removed config data with schema.",
            },
            {
                component: "sw-system-config",
                name: "configToSchema",
                message: "sw-system-config.configToSchema() is removed without replacement. It only synced the removed config data with schema.",
            },
        ],
        decorator: {
            service: "systemConfigApiService",
            method: "getConfig",
            message: "sw-system-config no longer merges cards from a decorated systemConfigApiService.getConfig(). Decorate getSchema(domain) instead and return tabs [{ name, title, cards }].",
        },
        literals: [
            {
                value: /system-config\/schema(?![\w-])/,
                message: "The Admin API route /api/_action/system-config/schema is removed. Use /api/_action/system-config/get-schema; it returns tabs [{ name, title, cards }] instead of cards.",
            },
        ],
    },
    "no-unused-order-components": {
        id: "order-unused-components",
        description: "Marks the order create and state history components that 6.8 removes without replacement",
        components: {
            "sw-order-create-base": "sw-order-create-base is removed without replacement. The order create page uses sw-order-create-initial, sw-order-create-general and sw-order-create-details.",
            "sw-order-create-details-header": "sw-order-create-details-header is removed without replacement. The order create page uses sw-order-create-initial, sw-order-create-general and sw-order-create-details.",
            "sw-order-create-details-body": "sw-order-create-details-body is removed without replacement. The order create page uses sw-order-create-initial, sw-order-create-general and sw-order-create-details.",
            "sw-order-create-details-footer": "sw-order-create-details-footer is removed without replacement. The order create page uses sw-order-create-initial, sw-order-create-general and sw-order-create-details.",
            "sw-order-create-address-modal": "sw-order-create-address-modal is removed without replacement. sw-order-create-details selects addresses with sw-order-customer-address-select.",
            "sw-order-state-history-card": "sw-order-state-history-card is removed without replacement. The order detail page shows the state history in sw-order-state-history-modal.",
            "sw-order-state-history-card-entry": "sw-order-state-history-card-entry is removed without replacement. The order detail page shows the state history in sw-order-state-history-modal.",
            "sw-order-user-card": "sw-order-user-card is removed without replacement. The order detail page shows the customer in sw-order-general-info and sw-order-detail-details.",
        },
    },
    "no-vite-8-pitfalls": {
        id: "vite-8",
        description: "Marks the own Vite config of an extension and default imports of CommonJS-only packages for Vite 8",
        configFile: /^vite\.config\.(js|mjs|cjs|ts|mts|cts)$/,
        configMessage: "Shopware 6.8 builds Administration code with Vite 8 (Rolldown and Oxc instead of Rollup and esbuild). If this config or its plugins take part in that build, migrate them per the Vite 7 and Vite 8 migration guides (https://v7.vite.dev/guide/migration, https://vite.dev/guide/migration) and test them with ADMIN_VITE_8=1 on 6.7. Vite 8 needs Node.js ^20.19.0 || >=22.12.0.",
        commonJsMessage: "Vite 8 changes the default import of CommonJS modules: it is module.exports if the importer is .mjs/.mts, its package.json sets \"type\": \"module\" or the module does not set __esModule, otherwise module.exports.default. Check this import.",
        ignoredSpecifiers: /^(\.|\/|src\/|~|[a-z][a-z0-9+.-]*:)/,
        assetSubpath: /\.(?!(js|cjs|mjs|jsx|ts|cts|mts|tsx)$)[a-z0-9]+$/i,
    },
    "no-worker-notification": {
        id: "worker-notification",
        description: "Marks the increment-based message queue notification APIs, which 6.8 removes",
        globals: [
            {
                path: "Shopware.WorkerNotification",
                message: "Shopware.WorkerNotification is removed without replacement. Remove this middleware; for queue statistics use Shopware.Service('messageStatsService').getStats().",
            },
        ],
        containerFactory: "workerNotification",
        containerMessage: "getContainer('factory').workerNotification is removed with Shopware.WorkerNotification without replacement. Remove this code; for queue statistics use Shopware.Service('messageStatsService').getStats().",
        configKey: "enableQueueStatsWorker",
        configMessage: "adminWorker.enableQueueStatsWorker is removed with the increment-based queue notifications. Remove this check; for queue statistics use Shopware.Service('messageStatsService').getStats().",
        imports: [
            {
                source: /^src\/core\/worker\/worker-notification-listener(\.js)?$/,
                message: "WorkerNotificationListener, POLL_BACKGROUND_INTERVAL and POLL_FOREGROUND_INTERVAL are removed without replacement. Remove this import.",
            },
            {
                source: /^src\/core\/factory\/worker-notification\.factory(\.ts)?$/,
                message: "The worker notification factory and its types NotificationService and NotificationWorkerOptions are removed with Shopware.WorkerNotification. Remove this import.",
            },
        ],
        literals: [
            {
                value: /\/_info\/queue\.json/,
                message: "/api/_info/queue.json is removed. Use /api/_info/message-stats.json through Shopware.Service('messageStatsService').getStats().",
            },
        ],
    },
    "no-axios-cancel-token": {
        id: "axios-v1",
        description: "Marks axios 0.x APIs of the Administration HTTP client, which sends requests with axios v1 in 6.8",
        cancelTokenMessage: "axios v1 is the default HTTP client in 6.8 and deprecates CancelToken. Replace it with an AbortController (`signal: controller.signal`, `controller.abort()`) and detect cancellation with httpClient.isCancel(error).",
        isCancelMessage: "axios v1 is the default HTTP client in 6.8. Detect cancellation with httpClient.isCancel(error); it covers both axios clients of the Administration.",
        axiosSources: ["axios", "src/core/factory/http.factory"],
        axiosObjects: ["axios", "Axios"],
        useAxiosV0Message: "useAxiosV1: false keeps this request on the axios 0.x client, which a later major removes. Migrate the request to axios v1 and remove the option.",
        internalFields: axiosInternalFields,
        internalFieldMessage: (field) => `httpClient.${field} is not part of the HttpClient contract. Use ${axiosInternalFields[field]} instead; the HTTP client applies interceptors and defaults to both axios clients.`,
    },
    "no-private-composition-api": {
        id: "composition-api-private",
        description: "Marks calls of the Composition API extension system, which 6.8 makes private",
        functions: compositionFunctions,
        overrideFunction: "overrideComponentSetup",
        overrideMessage: (component) => `The Composition API extension system is private in 6.8. Move this override to ${component ?? "<component>"}.override.vue (<script setup>, useSwPreviousState(), swDefineOverride({ … })).`,
        globals: Object.entries(compositionFunctions).flatMap(([name, message]) => [
            { path: `Shopware.Component.${name}`, message },
            { path: `Component.${name}`, message },
        ]),
        imports: [{
            source: /^src\/app\/adapter\/composition-extension-system(\/|$)/,
            message: "src/app/adapter/composition-extension-system is private in 6.8. Write native setup SFCs instead: <name>.vue with swDefinePublic({ … }) or <component>.override.vue with swDefineOverride({ … }).",
        }],
    },
    "no-vuex-state": {
        id: "vuex-state",
        description: "Marks Vuex APIs, which 6.8 removes in favor of Pinia stores in Shopware.Store",
        stateMessage,
        mapHelpers: vuexMapHelpers,
        mapHelperMessage: (helper, module) => {
            const { store, note } = piniaStore(module);
            return `${helper}() is removed with Vuex. Use ${vuexMapHelpers[helper]}(() => ${store}, [ … ])${note} from Shopware.Component.getComponentHelper().`;
        },
        rootStateMessage: "VuexRootState is removed with Vuex. Declare the type of the store in PiniaRootState.",
        imports: [{
            source: /^vuex(\/|$)/,
            message: "vuex is removed from the Administration in 6.8. Use Pinia stores: Shopware.Store.register() and Shopware.Store.get().",
        }],
    },
};
