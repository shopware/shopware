import template from './sw-cms-slot.html.twig';
import './sw-cms-slot.scss';
import { type CmsElementConfig } from '../../service/cms.service';

const { deepCopyObject } = Shopware.Utils.object;

/**
 * @private since v6.5.0
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['cmsService', 'cmsElementFavorites'],

    props: {
        element: {
            type: Object as PropType<Entity<'cms_slot'>>,
            required: true,
        },

        active: {
            type: Boolean,
            required: false,
            default: false,
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            showElementSettings: false,
            isElementSettingsInitialized: false,
            showElementSelection: false,
            elementNotFound: false,
        };
    },

    computed: {
        slotElementId() {
            return this.element.id;
        },

        cmsServiceState() {
            return this.cmsService.getCmsServiceState();
        },

        elementConfig() {
            return this.cmsServiceState.elementRegistry[this.element.type];
        },

        elementModalTitle() {
            const title = this.$t('sw-cms.detail.title.elementSettingsModal');
            if (this.elementConfig?.label !== undefined) {
                return `${title} (${this.$t(this.elementConfig.label)})`;
            }
            return title;
        },

        cmsElements() {
            const currentPageType = Shopware.Store.get('cmsPage').currentPageType;

            if (!currentPageType) {
                return {};
            }

            const elements = Object.entries(this.cmsService.getCmsElementRegistry()).filter(([name]) =>
                this.cmsService.isElementAllowedInPageType(name, currentPageType),
            );

            return Object.fromEntries(elements);
        },

        groupedCmsElements() {
            const result = [];
            const collator = new Intl.Collator(Shopware.Store.get('session').currentLocale ?? undefined);
            const sortLabel = (element: (typeof this.cmsElements)[string]) =>
                element?.label ? this.$t(element.label) : (element?.name ?? '');
            const elements = Object.values(this.cmsElements).sort(
                (first, second) =>
                    collator.compare(sortLabel(first), sortLabel(second)) ||
                    collator.compare(first?.name ?? '', second?.name ?? ''),
            );
            const favorites = elements.filter((element) => element && this.cmsElementFavorites.isFavorite(element.name));
            const nonFavorites = elements.filter(
                (element) => !element || !this.cmsElementFavorites.isFavorite(element.name),
            );

            if (favorites.length) {
                result.push({
                    title: 'sw-cms.elements.general.switch.groups.favorites',
                    items: favorites,
                });
            }

            result.push({
                title: 'sw-cms.elements.general.switch.groups.all',
                items: nonFavorites,
            });

            return result;
        },

        componentClasses() {
            const componentClass = `sw-cms-slot-${this.element.slot}`;

            return {
                'is--disabled': this.disabled,
                [componentClass]: !!this.element.slot,
            };
        },

        cmsSlotSettingsClasses() {
            if (this.elementConfig?.defaultConfig && !this.isElementLocked) {
                return null;
            }

            return 'is--disabled';
        },

        tooltipDisabled() {
            if (this.elementConfig?.disabledConfigInfoTextKey) {
                return {
                    message: this.$t(this.elementConfig.disabledConfigInfoTextKey),
                    disabled: !!this.elementConfig.defaultConfig && !this.isElementLocked,
                };
            }

            return {
                message: this.$t('sw-cms.elements.general.config.tab.settings'),
                disabled: true,
            };
        },

        modalVariant() {
            return this.element.type === 'html' ? 'full' : 'large';
        },

        isElementLocked() {
            return (
                this.element.locked ||
                (Shopware.Store.get('cmsPage').currentPage?.type === Shopware.Constants.CMS.PAGE_TYPES.PRODUCT_DETAIL &&
                    ['buy-box', 'product-description-reviews'].includes(this.element.type))
            );
        },
    },

    mounted() {
        this.mountedComponent();
    },

    methods: {
        mountedComponent() {
            // Show a "Not found" error after 10 seconds, when no element has been found
            setTimeout(() => {
                if (!this.elementConfig) {
                    this.elementNotFound = true;
                }
            }, 10000);
        },

        onSettingsButtonClick() {
            if (!this.elementConfig?.defaultConfig || this.isElementLocked) {
                return;
            }

            this.isElementSettingsInitialized = true;
            this.showElementSettings = true;
        },

        async onCloseSettingsModal() {
            if (!this.showElementSettings) {
                return;
            }

            const childComponent = this.$refs.elementComponentRef as
                | {
                      handleUpdateContent?: () => boolean | void | Promise<boolean | void>;
                  }
                | undefined;

            if (childComponent?.handleUpdateContent) {
                const result = await childComponent.handleUpdateContent();

                if (result === false) {
                    return;
                }
            }

            this.showElementSettings = false;
        },

        onElementButtonClick() {
            this.showElementSelection = true;
        },

        onCloseElementModal() {
            this.showElementSelection = false;
        },

        onSelectElement(element: CmsElementConfig) {
            this.element.data = deepCopyObject(element?.defaultData || {});
            this.element.config = deepCopyObject(element?.defaultConfig || {});
            this.element.type = element.name;
            this.element.locked = false;

            if (this.element.translated?.config) {
                this.element.translated.config = {};
            }

            this.showElementSelection = false;
        },

        onToggleElementFavorite(elementName: string) {
            this.cmsElementFavorites.update(!this.cmsElementFavorites.isFavorite(elementName), elementName);
        },

        toggleHoverElement(element: CmsElementConfig, targetState: boolean) {
            element.hover = targetState;
        },

        getFavoriteIconToggleState(element: CmsElementConfig): boolean {
            return (
                (this.cmsElementFavorites.isFavorite(element.name) && !element?.hover) ||
                (!this.cmsElementFavorites.isFavorite(element.name) && !!element?.hover)
            );
        },

        elementInElementGroup(element: CmsElementConfig, elementGroup: string) {
            if (elementGroup === 'favorite') {
                return this.cmsElementFavorites.isFavorite(element.name);
            }

            return true;
        },
    },
});
