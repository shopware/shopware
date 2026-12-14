const { CMS } = Shopware.Constants;
/**
 * @sw-package discovery
 */
const defaultPageTypes = [
    {
        name: CMS.PAGE_TYPES.SHOP,
        icon: 'regular-lightbulb',
    },
    {
        name: CMS.PAGE_TYPES.LANDING,
        icon: 'regular-dashboard',
    },
    {
        name: CMS.PAGE_TYPES.LISTING,
        icon: 'regular-shopping-basket',
    },
    {
        name: CMS.PAGE_TYPES.PRODUCT_DETAIL,
        icon: 'regular-tag',
    },
];

/**
 * @private
 */
export default () => {
    const pageTypeService = Shopware.Service().get('cmsPageTypeService');

    defaultPageTypes.forEach((type: { name: string; icon: string }) => {
        pageTypeService.register(type);
    });
};
