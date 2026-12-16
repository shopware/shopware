import template from './sw-category-tree.html.twig';
import './sw-category-tree.scss';
import { deletedIds } from 'src/app/service/entity-change.service';
import useCategoryTreeRefresh from './use-category-tree-refresh';

const { Criteria } = Shopware.Data;

/**
 * @sw-package discovery
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'syncService'],

    emits: ['category-checked-elements-count', 'unsaved-changes'],

    mixins: ['notification'],

    props: {
        categoryId: {
            type: String,
            required: false,
            default: null,
        },

        currentLanguageId: {
            type: String,
            required: true,
        },

        allowEdit: {
            type: Boolean,
            required: false,
            default: true,
        },

        allowCreate: {
            type: Boolean,
            required: false,
            default: true,
        },

        allowDelete: {
            type: Boolean,
            required: false,
            default: true,
        },
    },

    data() {
        return {
            loadedCategories: {},
            translationContext: 'sw-category',
            linkContext: 'sw.category.detail',
            isLoadingInitialData: true,
            loadedParentIds: [],
            sortable: this.allowEdit,
            /**
             * Reloads saved categories after the running refresh, see useCategoryTreeRefresh().
             *
             * @private
             */
            requestCategoryReload: null,
            /**
             * The subcategory counts of the checked categories when they were checked, see uncheckRemovedCategories().
             *
             * @private
             */
            checkedChildCounts: {},
        };
    },

    computed: {
        categoriesToDelete() {
            return Shopware.Store.get('swCategoryDetail').categoriesToDelete;
        },

        categoryRepository() {
            return this.repositoryFactory.create('category');
        },

        category() {
            return Shopware.Store.get('swCategoryDetail').category;
        },

        categories() {
            return Object.values(this.loadedCategories);
        },

        disableContextMenu() {
            if (!this.allowEdit) {
                return true;
            }

            return this.currentLanguageId !== Shopware.Context.api.systemLanguageId;
        },

        contextMenuTooltipText() {
            if (!this.allowEdit) {
                return this.$t('sw-privileges.tooltip.warning');
            }

            return null;
        },

        criteria() {
            return new Criteria()
                .addAssociation('navigationSalesChannels')
                .addAssociation('footerSalesChannels')
                .addAssociation('serviceSalesChannels');
        },

        criteriaWithChildren() {
            const parentCriteria = Criteria.fromCriteria(this.criteria).setLimit(1);
            parentCriteria.associations.push({
                association: 'children',
                criteria: Criteria.fromCriteria(this.criteria),
            });

            return parentCriteria;
        },

        cmsPageRepository() {
            return this.repositoryFactory.create('cms_page');
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed, the server re-indexes the products of a moved category
         */
        productRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-category-tree.productRepository is deprecated. Will be removed, the server re-indexes the products of a moved category.',
            );

            return this.repositoryFactory.create('product');
        },
    },

    watch: {
        categoriesToDelete(value) {
            if (value === undefined) {
                return;
            }

            this.$refs.categoryTree.onDeleteElements(value);

            Shopware.Store.get('swCategoryDetail').categoriesToDelete = undefined;
        },

        allowEdit(value) {
            this.sortable = value;
        },

        category(newVal, oldVal) {
            // load data when path is available
            if (!oldVal && this.isLoadingInitialData) {
                this.openInitialTree();
                return;
            }

            // back to index
            if (newVal === null) {
                return;
            }

            // reload after save, see useCategoryTreeRefresh()
            if (oldVal && newVal.id === oldVal.id) {
                return;
            }

            this.loadActiveCategory().then(() => {
                this.$refs.categoryTree.openTreeById();
            });
        },

        currentLanguageId() {
            this.openInitialTree();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.requestCategoryReload = useCategoryTreeRefresh(this);

            if (this.category !== null) {
                this.openInitialTree();
            }

            if (!this.categoryId) {
                this.loadRootCategories().finally(() => {
                    this.isLoadingInitialData = false;
                });
            }
        },

        openInitialTree() {
            this.isLoadingInitialData = true;
            this.loadedCategories = {};
            this.loadedParentIds = [];

            this.loadRootCategories().then(() => {
                if (!this.category || this.category.path === null) {
                    this.isLoadingInitialData = false;
                    return Promise.resolve();
                }

                return this.loadActiveCategory().then(() => {
                    this.isLoadingInitialData = false;
                });
            });
        },

        /**
         * Reloads the given categories and former entry points in place. The tree is not reset,
         * so expanded and checked categories stay as they are.
         *
         * @private
         */
        reloadCategories(ids, formerEntryPointIds) {
            const allIds = [...new Set([...ids, ...formerEntryPointIds])].filter((id) => id !== null);

            return this.categoryRepository.search(Criteria.fromCriteria(this.criteria).setIds(allIds)).then((categories) => {
                // A former entry point whose parent is not in the tree shows at its top level, unlike a saved category.
                this.placeCategories(categories, ids, ({ id, parentId }) => {
                    return formerEntryPointIds.includes(id) && !ids.includes(id) && !(parentId in this.loadedCategories);
                });
            });
        },

        /**
         * Removes deleted categories and reloads the loaded and the changed ones in place.
         *
         * @private
         */
        async applyCategoryChanges(changes) {
            const ids = new Set([...Object.keys(this.loadedCategories), ...changes.flatMap((change) => change.ids)]);
            const categories = await this.categoryRepository.search(Criteria.fromCriteria(this.criteria).setIds([...ids]));
            const previousCategories = { ...this.loadedCategories };

            deletedIds(changes).forEach((id) => this.removeFromStore(id));
            this.placeCategories(categories, [], () => false);
            this.uncheckRemovedCategories(previousCategories);
        },

        /**
         * Puts reloaded categories in place. A category whose parent has not loaded its children leaves the tree,
         * so that the parent loads all its children once it is expanded, unless `showsAnyway` keeps it.
         * A loaded category with changes the tree has not saved yet, like a dropped category before its positions
         * are saved, stays as it is, unless it is among the `savedIds`.
         *
         * @private
         */
        placeCategories(categories, savedIds, showsAnyway) {
            const reloaded = categories.filter(({ id }) => {
                const loaded = this.loadedCategories[id];
                return !loaded || savedIds.includes(id) || !this.categoryRepository.hasChanges(loaded);
            });
            const placed = reloaded.filter(
                (category) => this.loadedParentIds.includes(category.parentId) || showsAnyway(category),
            );

            reloaded.filter((category) => !placed.includes(category)).forEach(({ id }) => this.removeFromStore(id));
            this.addCategories(placed);
        },

        /**
         * Unchecks the checked categories that are no longer in the tree, as deleting a category does.
         * `previousCategories` are the categories that the tree held before.
         *
         * @private
         */
        uncheckRemovedCategories(previousCategories) {
            const tree = this.$refs.categoryTree;

            // The tree's own deletions leave their IDs checked, which were gone before already.
            Object.keys(tree?.checkedElements ?? {})
                .filter((id) => id in previousCategories && !(id in this.loadedCategories))
                .forEach((id) => tree.checkItem({ id, checked: false, childCount: this.checkedChildCounts[id] }));
        },

        loadActiveCategory() {
            if (!this.category || this.category.path === null || this.category.id in this.loadedCategories) {
                return Promise.resolve();
            }

            const parentIds = this.category.path.split('|').filter((id) => !!id);
            const parentPromises = [];

            parentIds.forEach((id) => {
                const promise = this.categoryRepository
                    .get(id, Shopware.Context.api, this.criteriaWithChildren)
                    .then((result) => {
                        this.addCategories([result, ...result.children]);
                        this.loadedParentIds.push(id);
                    });
                parentPromises.push(promise);
            });

            return Promise.all(parentPromises);
        },

        onUpdatePositions: Shopware.Utils.debounce(function onUpdatePositions({ draggedItem, oldParentId, newParentId }) {
            if (draggedItem.children.length > 0) {
                draggedItem.children.forEach((child) => {
                    this.removeFromStore(child.id);
                });
                this.loadedParentIds = this.loadedParentIds.filter((id) => id !== draggedItem.id);
            }

            this.syncSiblings({ parentId: newParentId }).then(() => {
                if (oldParentId !== newParentId) {
                    this.syncSiblings({ parentId: oldParentId });
                }

                this.sortable = this.allowEdit;
            });
        }, 400),

        /**
         * @deprecated tag:v6.8.0 - Will be removed, the server re-indexes the products of a moved category
         */
        syncProducts(categoryId) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-category-tree.syncProducts() is deprecated. Will be removed, the server re-indexes the products of a moved category.',
            );

            const criteria = new Criteria(1, 50);
            criteria.addFilter(
                Criteria.multi('or', [
                    Criteria.equals('categoriesRo.id', categoryId),
                    Criteria.equals('categories.id', categoryId),
                ]),
            );

            const productRepository = Shopware.Feature.silence('V6_8_0_0', () => this.productRepository);

            return productRepository.iterateIds(criteria, this.indexProducts);
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed, the server re-indexes the products of a moved category
         */
        indexProducts(ids) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-category-tree.indexProducts() is deprecated. Will be removed, the server re-indexes the products of a moved category.',
            );

            const productRepository = Shopware.Feature.silence('V6_8_0_0', () => this.productRepository);
            const headers = productRepository.buildHeaders();

            const initContainer = Shopware.Application.getContainer('init');
            const httpClient = initContainer.httpClient;

            return httpClient.post('/_action/index-products', { ids }, { headers });
        },

        checkedElementsCount(count) {
            const childCounts = this.checkedChildCounts;
            this.checkedChildCounts = {};
            Object.keys(this.$refs.categoryTree?.checkedElements ?? {}).forEach((id) => {
                this.checkedChildCounts[id] = childCounts[id] ?? this.loadedCategories[id].childCount;
            });

            this.$emit('category-checked-elements-count', count);
        },

        async deleteCheckedItems(checkedItems) {
            const ids = Object.keys(checkedItems);

            const hasNavigationCategories = ids.some((id) => {
                return (
                    this.loadedCategories[id]?.navigationSalesChannels !== null &&
                    this.loadedCategories[id]?.navigationSalesChannels.length > 0
                );
            });

            if (hasNavigationCategories) {
                this.createNotificationError({
                    message: this.$t('sw-category.general.errorNavigationEntryPointMultiple'),
                });

                const categories = ids.map((id) => {
                    return this.loadedCategories[id];
                });

                // reload to remove selection
                ids.forEach((deleted) => {
                    delete this.loadedCategories[deleted];
                });
                this.$nextTick(() => {
                    this.addCategories(categories);
                });

                return;
            }

            await this.categoryRepository.syncDeleted(ids, Shopware.Context.api);

            const categories = ids.map((id) => this.loadedCategories[id]);

            await this.fixSortingForCategories(categories);

            ids.forEach((id) => {
                this.removeFromStore(id);
            });
        },

        onDeleteCategory({ data: category, children, checked }) {
            if (category.isNew()) {
                delete this.loadedCategories[category.id];
                return Promise.resolve();
            }

            if (this.isErrorNavigationEntryPoint(category)) {
                // remove delete flags
                category.isDeleted = false;
                if (children.length > 0) {
                    children.forEach((child) => {
                        child.data.isDeleted = false;
                    });
                }

                // reinsert category in sorting because the tree
                // already overwrites the afterCategoryId of the following category
                const next = this.getNextCategory(category);

                if (next) {
                    next.afterCategoryId = category.id;
                }

                // reload after changes
                this.loadedCategories = { ...this.loadedCategories };

                this.createNotificationError({
                    message: this.entryPointWarningMessage(category),
                });
                return Promise.resolve();
            }

            return this.categoryRepository.delete(category.id).then(async () => {
                this.removeFromStore(category.id);

                if (category.parentId !== null) {
                    const updatedParent = await this.categoryRepository.get(
                        category.parentId,
                        Shopware.Context.api,
                        this.criteria,
                    );
                    this.addCategory(updatedParent);
                }

                await this.fixSortingForCategories([category], true);

                if (category.id === this.categoryId) {
                    this.$router.push({ name: 'sw.category.index' });
                }

                if (checked === true) {
                    this.$refs.categoryTree.checkedElementsCount = Math.max(
                        0,
                        this.$refs.categoryTree.checkedElementsCount - 1,
                    );
                    this.$emit('category-checked-elements-count', this.$refs.categoryTree.checkedElementsCount);
                }
            });
        },

        fixSortingForCategories(categories, isSorted = false) {
            const categoriesToBeChanged = [];

            categories.forEach((category) => {
                // We need the second parameter, because the value of `afterCategoryId` of the actual next category
                // is either updated already in case of `onDeleteCategory`, but not in case of `deleteCheckedItems`
                const nextCategory = this.getNextCategory(category, isSorted ? 'afterCategoryId' : 'id');

                if (!nextCategory) {
                    return;
                }

                nextCategory.afterCategoryId = category.afterCategoryId;

                if (categories.find((item) => item.id === nextCategory.id)) {
                    return;
                }

                categoriesToBeChanged.push(nextCategory);
            });

            return this.categoryRepository.saveAll(categoriesToBeChanged);
        },

        getNextCategory(category, key = 'id') {
            return Object.values(this.loadedCategories).find((item) => {
                return item.parentId === category.parentId && item.afterCategoryId === category[key];
            });
        },

        changeCategory(category) {
            const route = {
                name: 'sw.category.detail',
                params: { id: category.id },
            };
            if (this.category && this.categoryRepository.hasChanges(this.category)) {
                this.$emit('unsaved-changes', route);
            } else {
                this.$router.push(route);
            }
        },

        onGetTreeItems(parentId) {
            if (this.loadedParentIds.includes(parentId)) {
                return Promise.resolve();
            }

            return this.reloadChildren(parentId);
        },

        getChildrenFromParent(parentId) {
            return this.onGetTreeItems(parentId);
        },

        /**
         * Loads the children of a category, also if it loaded them before. Those stay in the tree meanwhile,
         * and the category keeps counting as one whose children are loaded.
         *
         * @private
         */
        reloadChildren(parentId) {
            const criteria = Criteria.fromCriteria(this.criteria).addFilter(Criteria.equals('parentId', parentId));
            // in case the criteria has been altered to search specific ids e.g. by dragndrop position change
            // reset all ids so categories can be found solely by parentId
            criteria.setIds([]);

            return this.categoryRepository.search(criteria).then((children) => {
                this.addCategories(children);
                this.loadedParentIds = [...new Set([...this.loadedParentIds, parentId])];
            });
        },

        loadRootCategories() {
            const criteria = Criteria.fromCriteria(this.criteria).addFilter(Criteria.equals('parentId', null));

            return this.categoryRepository.search(criteria).then((result) => {
                this.addCategories(result);
                this.loadedParentIds.push(null);
            });
        },

        createNewElement(contextItem, parentId, name = '') {
            this.sortable = false;

            if (!parentId && contextItem) {
                parentId = contextItem.parentId;
            }
            const newCategory = this.createNewCategory(name, parentId);
            this.addCategory(newCategory);
            return newCategory;
        },

        createNewCategory(name, parentId) {
            const newCategory = this.categoryRepository.create();

            newCategory.name = name;
            newCategory.parentId = parentId;
            newCategory.childCount = 0;
            newCategory.active = false;
            newCategory.visible = true;

            newCategory.save = () => {
                return this.categoryRepository.save(newCategory).then(() => {
                    this.requestCategoryReload([newCategory.id, parentId]).then(() => {
                        this.sortable = this.allowEdit;
                    });
                });
            };

            return newCategory;
        },

        syncSiblings({ parentId }) {
            const siblings = this.categories.filter((category) => category.parentId === parentId);

            return this.categoryRepository
                .sync(siblings)
                .then(() => this.reloadChildren(parentId))
                .then(() => {
                    this.categoryRepository.get(parentId, Shopware.Context.api, this.criteria).then((parent) => {
                        this.addCategory(parent);
                    });
                });
        },

        addCategory(category) {
            if (!category) {
                return;
            }

            this.loadedCategories[category.id] = category;
        },

        addCategories(categories) {
            categories.forEach((category) => {
                this.loadedCategories[category.id] = category;
            });
        },

        removeFromStore(id) {
            const deletedIds = this.getDeletedIds(id);
            this.loadedParentIds = this.loadedParentIds.filter((loadedId) => {
                return !deletedIds.includes(loadedId);
            });

            deletedIds.forEach((deleted) => {
                delete this.loadedCategories[deleted];
            });
        },

        getDeletedIds(idToDelete) {
            const idsToDelete = [idToDelete];
            Object.keys(this.loadedCategories).forEach((id) => {
                const currentCategory = this.loadedCategories[id];
                if (currentCategory.parentId === idToDelete) {
                    idsToDelete.push(...this.getDeletedIds(id));
                }
            });
            return idsToDelete;
        },

        getCategoryUrl(category) {
            return this.$router.resolve({
                name: this.linkContext,
                params: { id: category.id },
            }).href;
        },

        isHighlighted({ data: category }) {
            return (
                (category.navigationSalesChannels !== null && category.navigationSalesChannels.length > 0) ||
                (category.serviceSalesChannels !== null && category.serviceSalesChannels.length > 0) ||
                (category.footerSalesChannels !== null && category.footerSalesChannels.length > 0)
            );
        },

        isErrorNavigationEntryPoint(category) {
            const { navigationSalesChannels, serviceSalesChannels, footerSalesChannels } = category;

            return [navigationSalesChannels, serviceSalesChannels, footerSalesChannels].some(
                (navigation) => navigation !== null && navigation?.length > 0,
            );
        },

        entryPointWarningMessage(category) {
            const { serviceSalesChannels, footerSalesChannels } = category;

            if (serviceSalesChannels !== null && serviceSalesChannels?.length > 0) {
                return this.$t(
                    'sw-category.general.errorNavigationEntryPoint',
                    {
                        entryPointLabel: this.$t('sw-category.base.entry-point-card.types.labelServiceNavigation'),
                    },
                    0,
                );
            }

            if (footerSalesChannels !== null && footerSalesChannels?.length > 0) {
                return this.$t(
                    'sw-category.general.errorNavigationEntryPoint',
                    {
                        entryPointLabel: this.$t('sw-category.base.entry-point-card.types.labelFooterNavigation'),
                    },
                    0,
                );
            }

            return this.$t(
                'sw-category.general.errorNavigationEntryPoint',
                {
                    entryPointLabel: this.$t('sw-category.base.entry-point-card.types.labelMainNavigation'),
                },
                0,
            );
        },
    },
};
