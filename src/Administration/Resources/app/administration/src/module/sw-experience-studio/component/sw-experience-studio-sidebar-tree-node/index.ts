import type { ContentElementNode } from 'src/core/service/content-element.types';
import { anchorLanguageId } from '../../util/element-settings.util';
import { getContentElementLabel } from '../../util/content-element-label.util';
import { translateContentSystemText } from '../../util/content-system-translation.util';
import { walkContentElements } from '../../util/content-element.util';
import type { ExperienceStudioElementTypeStore } from '../../store/experience-studio-element-type.store';

import template from './sw-experience-studio-sidebar-tree-node.html.twig';
import './sw-experience-studio-sidebar-tree-node.scss';

type MoveElementPayload = {
    elementId: string;
    newParentElementId: string | null;
    newSlotName: string | null;
    newIndex: number | null;
};

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    name: 'sw-experience-studio-sidebar-tree-node',

    constants: {
        DRAG_GROUP: 'experience-studio-sidebar-tree',
    },

    inject: [
        'acl',
    ],

    props: {
        languageId: {
            type: String,
            default: () => anchorLanguageId(),
        },
        element: {
            type: Object as PropType<ContentElementNode>,
            required: true,
        },
        selectedElementId: {
            type: String,
            required: false,
            default: null,
        },
        depth: {
            type: Number,
            required: false,
            default: 0,
        },
        allowDragAndDrop: {
            type: Boolean,
            required: false,
            default: false,
        },
        validateMoveTarget: {
            type: Function as unknown as PropType<((payload: MoveElementPayload) => boolean) | null>,
            required: false,
            default: null,
        },
        parentElementId: {
            type: String,
            required: false,
            default: null,
        },
        parentSlotName: {
            type: String,
            required: false,
            default: null,
        },
        indexInParent: {
            type: Number,
            required: false,
            default: null,
        },
    },

    emits: [
        'select-element',
        'add-element',
        'duplicate-element',
        'delete-element',
        'move-element',
    ],

    data(): {
        isExpanded: boolean;
    } {
        return {
            isExpanded: true,
        };
    },

    computed: {
        contentElement(): ContentElementNode {
            return this.element;
        },

        elementTypeStore() {
            return Shopware.Store.get('experienceStudioElementType' as never) as ExperienceStudioElementTypeStore;
        },

        typeLabel(): string | undefined {
            const type = this.elementTypeStore.getByName(this.contentElement.component);

            return type ? translateContentSystemText(type.labelSnippet, type.label, this.$te, this.$t) : undefined;
        },

        label(): string {
            const type = this.elementTypeStore.getByName(this.contentElement.component);

            return getContentElementLabel(this.contentElement, type?.properties, this.languageId, this.typeLabel);
        },

        /**
         * An element whose type is not registered, such as one migrated from an element without equivalent, cannot be
         * saved; the tree marks it, as the preview does. Before the types are loaded, no element counts as unknown.
         */
        isUnknownType(): boolean {
            return (
                this.elementTypeStore.hasLoaded && this.elementTypeStore.getByName(this.contentElement.component) === null
            );
        },

        labelTitle(): string | undefined {
            return this.isUnknownType
                ? this.$t('sw-experience-studio.detail.sidebarTree.unknownElementType', {
                      component: this.contentElement.component,
                  })
                : this.typeLabel;
        },

        typeIcon(): string {
            if (this.isUnknownType) {
                return 'regular-exclamation-triangle';
            }

            const configuredIcon = this.elementTypeStore.getByName(this.contentElement.component)?.icon;

            return configuredIcon && configuredIcon.length > 0 ? configuredIcon : 'bars-square-s';
        },

        slotEntries(): Array<{ name: string; elements: ContentElementNode[] }> {
            const slots = this.contentElement.slots ?? {};
            const definedSlots = this.elementTypeStore.getByName(this.contentElement.component)?.slots ?? [];
            const slotNames = Array.from(
                new Set([
                    ...definedSlots.map((slot) => slot.name),
                    ...Object.keys(slots),
                ]),
            );

            return slotNames.map((name) => ({
                name,
                elements: Array.isArray(slots[name]) ? slots[name] : [],
            }));
        },

        hasSlots(): boolean {
            return this.slotEntries.length > 0;
        },

        isSelected(): boolean {
            return this.selectedElementId === this.contentElement.id;
        },

        allowEdit(): boolean {
            return this.acl.can('experience_studio.editor');
        },
    },

    methods: {
        preventDrag(event: Event): void {
            event.stopPropagation();
        },

        onSelectElement(): void {
            this.$emit('select-element', this.contentElement.id);
        },

        onToggleExpand(): void {
            if (!this.hasSlots) {
                return;
            }

            this.isExpanded = !this.isExpanded;
        },

        onAddElement(slotName: string, event: MouseEvent): void {
            this.$emit('add-element', {
                parentElementId: this.contentElement.id,
                slotName,
                anchorElement: event.currentTarget as HTMLElement | null,
            });
        },

        onDuplicateElement(): void {
            // An element of an unknown type has to be replaced, so it is not copied.
            if (this.isUnknownType) {
                return;
            }

            this.$emit('duplicate-element', this.contentElement.id);
        },

        onDeleteElement(): void {
            this.$emit('delete-element', this.contentElement.id);
        },

        collectSubtreeIds(element: ContentElementNode): string[] {
            const ids: string[] = [];
            walkContentElements([element], (node) => {
                ids.push(node.id);
            });

            return ids;
        },

        dragConfig() {
            return {
                dragGroup: (this.$options.constants as { DRAG_GROUP: string }).DRAG_GROUP,
                disabled: !this.allowDragAndDrop,
                data: {
                    elementId: this.contentElement.id,
                    elementComponent: this.contentElement.component,
                    subtreeIds: this.collectSubtreeIds(this.contentElement),
                },
                // eslint-disable-next-line @typescript-eslint/unbound-method
                onDrop: this.onDropElement,
            };
        },

        dropConfigForSlot(slotName: string) {
            return {
                dragGroup: (this.$options.constants as { DRAG_GROUP: string }).DRAG_GROUP,
                data: {
                    newParentElementId: this.contentElement.id,
                    newSlotName: slotName,
                    newIndex: null,
                },
                // eslint-disable-next-line @typescript-eslint/unbound-method
                validateDrop: this.validateMoveDrop,
            };
        },

        dropConfigForElement() {
            return {
                dragGroup: (this.$options.constants as { DRAG_GROUP: string }).DRAG_GROUP,
                data: {
                    newParentElementId: this.parentElementId,
                    newSlotName: this.parentSlotName,
                    newIndex: this.indexInParent,
                },
                // eslint-disable-next-line @typescript-eslint/unbound-method
                validateDrop: this.validateMoveDrop,
            };
        },

        validateMoveDrop(
            dragData: { elementId: string; subtreeIds: string[] } | null,
            dropData: Omit<MoveElementPayload, 'elementId'> | null,
        ): boolean {
            if (!this.allowDragAndDrop || !dragData || !dropData) {
                return false;
            }

            if (dropData.newParentElementId && dragData.subtreeIds.includes(dropData.newParentElementId)) {
                return false;
            }

            if (typeof this.validateMoveTarget === 'function') {
                return this.validateMoveTarget({
                    elementId: dragData.elementId,
                    newParentElementId: dropData.newParentElementId,
                    newSlotName: dropData.newSlotName,
                    newIndex: dropData.newIndex,
                });
            }

            return true;
        },

        onDropElement(dragData: { elementId: string } | null, dropData: Omit<MoveElementPayload, 'elementId'> | null): void {
            if (!dragData || !dropData) {
                return;
            }

            this.$emit('move-element', {
                elementId: dragData.elementId,
                newParentElementId: dropData.newParentElementId,
                newSlotName: dropData.newSlotName,
                newIndex: dropData.newIndex,
            });
        },
    },
});
