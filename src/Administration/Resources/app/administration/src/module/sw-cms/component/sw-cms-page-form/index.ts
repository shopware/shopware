import type { PropType } from 'vue';
import template from './sw-cms-page-form.html.twig';
import './sw-cms-page-form.scss';

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['cmsService'],

    mixins: [Shopware.Mixin.getByName('cms-state')],

    props: {
        page: {
            type: Object as PropType<Entity<'cms_page'>>,
            required: true,
        },
        elementUpdate: {
            type: Function,
            required: false,
            default: () => {},
        },
    },

    computed: {
        cmsBlocks() {
            return this.cmsService.getCmsBlockRegistry();
        },

        cmsElements() {
            return this.cmsService.getCmsElementRegistry();
        },

        slotPositions() {
            return Shopware.Constants.CMS.SLOT_POSITIONS as { [key: string]: number };
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.page.sections!.forEach((section) => {
                section.blocks!.forEach((block) => {
                    this.sortSlots(block);
                    this.initVisibility(block);
                });

                this.initVisibility(section);
            });
        },

        sortSlots(block: Entity<'cms_block'>) {
            block.slots?.sort((a, b) => {
                const positionA = this.slotPositions[a.slot] ?? this.slotPositions.default;
                const positionB = this.slotPositions[b.slot] ?? this.slotPositions.default;

                return positionA - positionB;
            });
        },

        initVisibility(entity: Entity<'cms_section'> | Entity<'cms_block'>) {
            if (entity.visibility) {
                return;
            }

            entity.visibility = {
                mobile: true,
                tablet: true,
                desktop: true,
            };
        },

        getBlockTitle(block: Entity<'cms_block'>): string {
            if (typeof block.name === 'string' && block.name.length !== 0) {
                return block.name;
            }

            const appBlockName = (block.customFields as { appBlockName?: string } | null | undefined)?.appBlockName;
            if (typeof appBlockName === 'string') {
                const appBlock = this.cmsBlocks[`app-renderer-${appBlockName}`];
                if (appBlock) {
                    return appBlock.label ?? '';
                }
            }

            if (this.cmsBlocks[block.type]) {
                return this.cmsBlocks[block.type]!.label ?? '';
            }

            return '';
        },

        displaySectionType(block: Entity<'cms_block'>): boolean {
            const blockSection = this.page.sections!.find((section) => section.id === block.sectionId);

            if (!blockSection) {
                return false;
            }

            const blocksInSameSection = blockSection.blocks!;
            const blocksNotInSamePosition = blocksInSameSection.filter((b) => {
                return b.sectionPosition !== block.sectionPosition;
            }).length;

            if (blocksNotInSamePosition === 0) {
                return false;
            }

            const blocksInSamePosition = blocksInSameSection.filter((b) => b.sectionPosition === block.sectionPosition);

            const firstBlockInPosition = blocksInSamePosition.reduce((firstBlock, actualBlock) => {
                return actualBlock.position < firstBlock.position ? actualBlock : firstBlock;
            }, block);

            return firstBlockInPosition.id === block.id;
        },

        getSectionName(section: Entity<'cms_section'>) {
            if (section.name) {
                return section.name;
            }

            return section.type === 'sidebar' ? this.$t('sw-cms.section.isSidebar') : this.$t('sw-cms.section.isDefault');
        },

        getSectionPosition(block: Entity<'cms_block'>) {
            return block.sectionPosition === 'main'
                ? this.$t('sw-cms.section.positionRight')
                : this.$t('sw-cms.section.positionLeft');
        },

        getDeviceActive(viewport: string, section: Entity<'cms_section'>, block: Entity<'cms_block'> | null = null) {
            const sectionVisibility = section.visibility as {
                [key: string]: boolean;
            };
            const blockVisibility = block?.visibility as { [key: string]: boolean } | undefined;

            const isActive = blockVisibility
                ? sectionVisibility[viewport] && blockVisibility[viewport]
                : sectionVisibility[viewport];

            return isActive ? `regular-${viewport}` : `regular-${viewport}-slash`;
        },

        displayNotification(section: Entity<'cms_section'>, block: Entity<'cms_block'>) {
            const sectionVisibility = section.visibility as {
                [key: string]: boolean;
            };
            const blockVisibility = block?.visibility as {
                [key: string]: boolean;
            };

            const isSectionDisplay = !(Object.values(sectionVisibility).indexOf(true) > -1);
            const isBlockDisplay = !(Object.values(blockVisibility).indexOf(true) > -1);

            return isSectionDisplay || isBlockDisplay;
        },
    },
});
