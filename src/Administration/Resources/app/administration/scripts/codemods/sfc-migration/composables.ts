/**
 * @sw-package framework
 * @private
 *
 * Mixin-to-composable conversion table for the SFC migration codemod.
 */

import path from 'node:path';
import { readRegistry } from '../../../build/vite-plugins/virtual-shopware-modules/index';

export type ComposableMemberKind = 'value' | 'ref' | 'method';

export type ComposableMember = {
    kind: ComposableMemberKind;
    sourceKey?: string;
};

export type ComposableProvidedProp = {
    name: string;
    definition: string;
};

export type ComposableCallbackKind = 'callback' | 'getter';

export type ComposableCallback = {
    name: string;
    kind: ComposableCallbackKind;
    optional?: boolean;
};

export type ComposableScaffold = {
    iocMember?: string;
    configKeys?: string[];
    checks: string[];
    forcesPartial: true;
};

export type ComposableDescriptor = {
    id: string;
    mixinNames: string[];
    import: { source: string; name: string };
    members: Record<string, ComposableMember>;
    internallyReferencedMembers?: string[];
    unmappedMembers?: string[];
    emits?: Record<string, string>;
    propArgs?: string[];
    callbackArgs?: ComposableCallback[];
    providedProps?: ComposableProvidedProp[];
    scaffold?: ComposableScaffold;
};

const methodMembers = (names: string[]): Record<string, ComposableMember> =>
    Object.fromEntries(names.map((name) => [name, { kind: 'method' as const }]));

const refMembers = (names: string[]): Record<string, ComposableMember> =>
    Object.fromEntries(names.map((name) => [name, { kind: 'ref' as const }]));

export const PUBLISHED_COMPOSABLES: ReadonlySet<string> = new Set(
    readRegistry(path.resolve(__dirname, '../../..'))['shopware:composables'].exports,
);

const CMS_STATE_MEMBERS: Record<string, ComposableMember> = {
    ...refMembers([
        'cmsPageState',
        'selectedBlock',
        'selectedSection',
        'currentDeviceView',
        'isSystemDefaultLanguage',
        'category',
        'product',
        'landingPage',
        'contentEntity',
        'inheritedSlotConfig',
    ]),
    ...methodMembers(['getSlotConfigForLanguage']),
};

const CMS_STATE_INTERNAL_MEMBERS = [
    'cmsPageState',
    'category',
    'product',
    'landingPage',
    'contentEntity',
    'getSlotConfigForLanguage',
];

export const COMPOSABLE_DESCRIPTORS: ComposableDescriptor[] = [
    {
        id: 'cms-element',
        mixinNames: ['cms-element'],
        import: {
            source: 'src/app/composables/use-cms-element-deprecated',
            name: 'useCmsElementDeprecated',
        },
        members: {
            ...CMS_STATE_MEMBERS,
            ...refMembers(['cmsElements']),
            ...methodMembers([
                'initElementConfig',
                'initBaseConfig',
                'applyContentOverride',
                'initElementData',
                'getDemoValue',
            ]),
        },
        // initElementConfig runs the other two, both config steps look the element type up in the
        // registry, and the override reads the inherited config of the content entity.
        internallyReferencedMembers: [
            ...CMS_STATE_INTERNAL_MEMBERS,
            'inheritedSlotConfig',
            'cmsElements',
            'initBaseConfig',
            'applyContentOverride',
        ],
        // The service the mixin injected, which the composable resolves itself.
        unmappedMembers: ['cmsService'],
        propArgs: ['element', 'defaultConfig'],
        // `disabled` is the third prop the mixin declared, which its own logic never read.
        providedProps: [
            { name: 'element', definition: '{\ntype: Object,\nrequired: true,\n}' },
            { name: 'defaultConfig', definition: '{\ntype: Object,\nrequired: false,\ndefault: null,\n}' },
            { name: 'disabled', definition: '{\ntype: Boolean,\nrequired: false,\ndefault: false,\n}' },
        ],
        scaffold: {
            checks: [
                'the config writes still reach the element object itself, which is the slot the cmsPage store shares with the rest of the editor',
                'the cmsElements registry and getDemoValue resolve the cms service the same way the injection did',
                'the defaults are merged at the point in the lifecycle the component expects them',
                'useCmsElementDeprecated is a stopover: useCmsElement routes the same writes through the cmsPage store',
            ],
            forcesPartial: true,
        },
    },
    {
        id: 'cms-state',
        mixinNames: ['cms-state'],
        import: { source: 'src/app/composables/use-cms-state', name: 'useCmsState' },
        members: CMS_STATE_MEMBERS,
        internallyReferencedMembers: CMS_STATE_INTERNAL_MEMBERS,
    },
    {
        id: 'listing',
        mixinNames: ['listing'],
        import: { source: 'src/app/composables/use-listing', name: 'useListing' },
        members: {
            ...refMembers([
                'page',
                'limit',
                'total',
                'sortBy',
                'sortDirection',
                'naturalSorting',
                'selection',
                'term',
                'disableRouteParams',
                'searchConfigEntity',
                'entitySearchable',
                'freshSearchTerm',
                'previousRouteName',
                'storeKey',
                'filterCriteria',
                'maxPage',
                'routeName',
                'selectionArray',
                'selectionCount',
                'searchRankingFields',
                'currentSortBy',
            ]),
            ...methodMembers([
                'updateData',
                'updateRoute',
                'resetListing',
                'getMainListingParams',
                'updateSelection',
                'onPageChange',
                'onSearch',
                'onSwitchFilter',
                'onSort',
                'onSortColumn',
                'onRefresh',
                'isValidTerm',
                'addQueryScores',
                'parseBooleanQueryParams',
                'updateCriteria',
            ]),
        },
        // The whole listing state, which the route watcher, the lifecycle hook and every on* handler
        // read back, plus the four methods they route through.
        internallyReferencedMembers: [
            'page',
            'limit',
            'total',
            'sortBy',
            'sortDirection',
            'naturalSorting',
            'selection',
            'term',
            'disableRouteParams',
            'searchConfigEntity',
            'entitySearchable',
            'freshSearchTerm',
            'previousRouteName',
            'storeKey',
            'filterCriteria',
            'selectionArray',
            'updateData',
            'updateRoute',
            'resetListing',
            'isValidTerm',
            'parseBooleanQueryParams',
        ],
        // The two services the mixin injected, which the composable resolves itself, and the `filters`
        // computed it defaulted to an empty list — a component that reads one without declaring it
        // would read nothing after the migration.
        unmappedMembers: ['feature', 'searchRankingService', 'filters'],
        // `filters` was the mixin's own computed and the component's override at once, so it arrives as
        // an optional getter: a component without filters keeps the mixin's empty list.
        callbackArgs: [{ name: 'filters', kind: 'getter', optional: true }],
        scaffold: {
            iocMember: 'getList',
            configKeys: [
                'page',
                'limit',
                'total',
                'sortBy',
                'sortDirection',
                'naturalSorting',
                'selection',
                'term',
                'disableRouteParams',
                'searchConfigEntity',
                'entitySearchable',
                'freshSearchTerm',
                'storeKey',
                'filterCriteria',
            ],
            checks: [
                'getList() is passed to useListing() and still resolves everything it reads and writes',
                'the initial load runs on mounted now, one hook later than the mixin loaded it',
                'route parameter handling, which the composable owns from here on',
            ],
            forcesPartial: true,
        },
    },
    {
        id: 'media-grid-listener',
        mixinNames: ['media-grid-listener'],
        import: { source: 'src/app/composables/use-media-grid-listener', name: 'useMediaGridListener' },
        members: {
            ...refMembers([
                'selectedItems',
                'listSelectionStartItem',
                'mediaItemSelectionHandler',
                'isListSelect',
            ]),
            ...methodMembers([
                'isItemSelected',
                'showItemSelected',
                'clearSelection',
                'navigateToFolder',
                'showDetails',
                'handleMediaItemClicked',
                'handleMediaGridItemSelected',
                'handleMediaGridItemUnselected',
            ]),
        },
        internallyReferencedMembers: [
            'selectedItems',
            'listSelectionStartItem',
            'isListSelect',
            'isItemSelected',
            'navigateToFolder',
            'handleMediaItemClicked',
            'handleMediaGridItemSelected',
            'handleMediaGridItemUnselected',
        ],
        // The mixin's selection bookkeeping, which the composable keeps to itself. `showDetails` is the
        // public equivalent of `_singleSelect`.
        unmappedMembers: [
            '_singleSelect',
            '_startListSelect',
            '_handleSelection',
            '_removeItemFromSelection',
            '_addItemToSelection',
            '_handleShiftSelect',
            '_findSelectionIndices',
        ],
        emits: {
            onFolderChange: 'media-folder-change',
        },
        // The mixin's own `selectableItems` computed returned an empty list; a range selection only
        // works against the host's.
        callbackArgs: [{ name: 'selectableItems', kind: 'getter' }],
    },
    {
        id: 'media-sidebar-modal',
        mixinNames: ['media-sidebar-modal-mixin'],
        import: { source: 'src/app/composables/use-media-sidebar-modal', name: 'useMediaSidebarModal' },
        members: {
            ...refMembers([
                'showModalReplace',
                'showModalDelete',
                'showFolderSettings',
                'showFolderDissolve',
                'showModalMove',
            ]),
            ...methodMembers([
                'openModalReplace',
                'closeModalReplace',
                'openModalDelete',
                'closeModalDelete',
                'openFolderSettings',
                'closeFolderSettings',
                'openFolderDissolve',
                'closeFolderDissolve',
                'openModalMove',
                'closeModalMove',
                'deleteSelectedItems',
                'onFolderDissolved',
                'onFolderMoved',
            ]),
        },
        // The three handlers close their own modal before emitting; every open/close writes its flag.
        internallyReferencedMembers: [
            'showModalReplace',
            'showModalDelete',
            'showFolderSettings',
            'showFolderDissolve',
            'showModalMove',
            'closeModalDelete',
            'closeFolderDissolve',
            'closeModalMove',
        ],
        // The mixin injected both for its own permission checks; the composable resolves them itself.
        unmappedMembers: ['acl', 'mediaService'],
        emits: {
            onItemsDelete: 'media-sidebar-items-delete',
            onFolderItemsDissolve: 'media-sidebar-folder-items-dissolve',
            onItemsMove: 'media-sidebar-items-move',
        },
    },
    {
        id: 'notification-translation',
        mixinNames: ['notification-translation'],
        import: {
            source: 'src/app/composables/use-notification-translation',
            name: 'useNotificationTranslation',
        },
        members: methodMembers(['getTranslatedTitle', 'getTranslatedMessage']),
    },
    {
        id: 'notification',
        mixinNames: ['notification'],
        import: { source: 'src/app/composables/use-notification', name: 'useNotification' },
        members: methodMembers([
            'createNotification',
            'createNotificationSuccess',
            'createNotificationInfo',
            'createNotificationWarning',
            'createNotificationError',
            'createSystemNotificationSuccess',
            'createSystemNotificationInfo',
            'createSystemNotificationWarning',
            'createSystemNotificationError',
            'createSystemNotification',
        ]),
        // Every create* helper routes through createNotification.
        internallyReferencedMembers: ['createNotification'],
    },
    {
        id: 'placeholder',
        mixinNames: ['placeholder'],
        import: { source: 'src/app/composables/use-placeholder', name: 'usePlaceholder' },
        members: methodMembers(['placeholder']),
    },
    {
        id: 'position',
        mixinNames: ['position'],
        import: { source: 'src/app/composables/use-position', name: 'usePosition' },
        members: methodMembers([
            'getNewPosition',
            'lowerPositionValue',
            'raisePositionValue',
            'changePosition',
            'getSiblingIndex',
            'getSibling',
            'renumberPositions',
        ]),
        // lower/raisePositionValue swap through changePosition, getSibling through getSiblingIndex.
        internallyReferencedMembers: ['changePosition', 'getSiblingIndex'],
    },
    {
        id: 'rule-between-operator',
        mixinNames: ['rule-between-operator'],
        import: { source: 'src/app/composables/use-rule-between-operator', name: 'useRuleBetweenOperator' },
        members: refMembers(['isBetween', 'betweenValue']),
        propArgs: ['condition'],
        // The mixin created the condition's value through the host before writing the pair back.
        callbackArgs: [{ name: 'ensureValueExist', kind: 'callback' }],
    },
    {
        id: 'rule-container',
        mixinNames: ['ruleContainer'],
        import: { source: 'src/app/composables/use-rule-container', name: 'useRuleContainer' },
        members: {
            ...refMembers([
                'conditionDataProviderService',
                'childAssociationField',
                'containerRowClass',
                'nextPosition',
            ]),
            ...methodMembers(['createCondition', 'insertNodeIntoTree', 'removeNodeFromTree']),
        },
        // nextPosition counts the children under the provided association field, and the watcher reads
        // it back before asking for a placeholder.
        internallyReferencedMembers: ['childAssociationField', 'nextPosition'],
        propArgs: ['condition', 'level', 'disabled'],
        callbackArgs: [{ name: 'onAddPlaceholder', kind: 'callback' }],
        // `parentCondition` is the fourth prop the mixin declared, which its own logic never read.
        providedProps: [
            { name: 'condition', definition: '{\ntype: Object,\nrequired: true,\n}' },
            { name: 'parentCondition', definition: '{\ntype: Object,\nrequired: false,\ndefault: null,\n}' },
            { name: 'level', definition: '{\ntype: Number,\nrequired: true,\n}' },
            { name: 'disabled', definition: '{\ntype: Boolean,\nrequired: false,\ndefault: false,\n}' },
        ],
    },
    {
        id: 'salutation',
        mixinNames: ['salutation'],
        import: { source: 'src/app/composables/use-salutation', name: 'useSalutation' },
        members: methodMembers(['salutation']),
        unmappedMembers: ['salutationFilter'],
    },
    {
        id: 'sw-inline-snippet',
        mixinNames: ['sw-inline-snippet'],
        import: { source: 'src/app/composables/use-inline-snippet', name: 'useInlineSnippet' },
        members: methodMembers(['getInlineSnippet']),
        unmappedMembers: ['swInlineSnippetLocale', 'swInlineSnippetFallbackLocale'],
    },
    {
        id: 'translate-with-fallback',
        mixinNames: ['translate-with-fallback'],
        import: {
            source: 'src/app/composables/use-translate-with-fallback',
            name: 'useTranslateWithFallback',
        },
        members: methodMembers(['tWithFallback']),
    },
    {
        id: 'user-settings',
        mixinNames: ['user-settings'],
        import: { source: 'src/app/composables/use-user-settings', name: 'useUserSettings' },
        members: methodMembers([
            'getUserSettingsEntity',
            'getUserSettings',
            'saveUserSettings',
            'userGridSettingsCriteria',
        ]),
        // get/saveUserSettings read through getUserSettingsEntity, which builds its own criteria.
        internallyReferencedMembers: ['getUserSettingsEntity', 'userGridSettingsCriteria'],
        // The mixin's own computeds, plus the `acl` it injected for the component; the composable
        // resolves all three itself and returns none of them.
        unmappedMembers: ['acl', 'currentUser', 'userConfigRepository'],
    },
    {
        id: 'validation',
        mixinNames: ['validation'],
        import: { source: 'src/app/composables/use-validation', name: 'useValidation' },
        members: {
            validationService: { kind: 'value' },
            ...methodMembers(['validate', 'validateRule']),
        },
        internallyReferencedMembers: ['validateRule'],
        // The mixin's computed read the host's current value under whichever of `currentValue`, `value`
        // or `selections` existed, a name the composable cannot know; its callers pass the value to
        // `validate()` instead.
        unmappedMembers: ['isValid'],
        propArgs: ['validation'],
        providedProps: [
            {
                name: 'validation',
                definition: '{\ntype: [String, Array, Object, Boolean],\nrequired: false,\ndefault: null,\n}',
            },
        ],
    },
    {
        id: 'video-cover',
        mixinNames: ['video-cover'],
        import: { source: 'src/app/composables/use-video-cover', name: 'useVideoCover' },
        members: {
            ...refMembers(['showCoverSelectionModal', 'isVideoMedia', 'hasVideoCover']),
            ...methodMembers([
                'openCoverSelectionModal',
                'closeCoverSelectionModal',
                'onCoverSelectionChange',
                'persistCoverMedia',
                'isImage',
                'isVideo',
                'removeVideoCover',
                'getCoverMediaId',
            ]),
        },
        internallyReferencedMembers: [
            'showCoverSelectionModal',
            'isVideoMedia',
            'closeCoverSelectionModal',
            'persistCoverMedia',
            'isImage',
            'isVideo',
            'getCoverMediaId',
        ],
        // The mixin injected both for its own use; the composable resolves them itself.
        unmappedMembers: ['acl', 'mediaService'],
        propArgs: ['item'],
    },
];

export const findComposableDescriptor = (name: string): ComposableDescriptor | undefined =>
    COMPOSABLE_DESCRIPTORS.find((d) => d.mixinNames.includes(name));

export const composableCallbacks = (descriptor: ComposableDescriptor): ComposableCallback[] => {
    const ioc = descriptor.scaffold?.iocMember;
    return [...(descriptor.callbackArgs ?? []), ...(ioc ? [{ name: ioc, kind: 'callback' as const }] : [])];
};

export const scaffoldRunsUnread = (descriptor: ComposableDescriptor): boolean =>
    descriptor.scaffold?.iocMember !== undefined;
