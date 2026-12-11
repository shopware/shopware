import escape from 'lodash-es/escape';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { anchorLanguageId } from '../../util/element-settings.util';
import { type ContentElementLabelSegment, getContentElementLabelSegments } from '../../util/content-element-label.util';
import { getInlineMappingTokenLabel, type MappingScope } from '../../util/element-mapping.util';
import { countPendingMovesInto, type PendingElementOperation } from '../../util/pending-element-operation.util';
import { getRepeatedSlotCollectionTitle, translateContentSystemText } from '../../util/content-system-translation.util';
import { walkContentElements } from '../../util/content-element.util';
import { announceHoveredDropZones, clearDropTarget, sidebarTreeDragState } from '../../util/sidebar-tree-drag-state.util';
import type { ExperienceStudioElementTypeStore } from '../../store/experience-studio-element-type.store';
import type { ExperienceStudioMappingCandidateStore } from '../../store/experience-studio-mapping-candidate.store';

import template from './sw-experience-studio-sidebar-tree-node.html.twig';
import './sw-experience-studio-sidebar-tree-node.scss';

type MoveElementPayload = {
    elementId: string;
    newParentElementId: string | null;
    newSlotName: string | null;
    newIndex: number | null;
};

type DropTargetData = Omit<MoveElementPayload, 'elementId'> & {
    /** Set while the hovered element is collapsed, so a drag can open it to reach its slots. */
    expandHoveredElement?: (() => void) | null;
};

/** Elements with more slot entries than this start collapsed, so they do not bury the rest of the tree. */
const COLLAPSE_SLOT_ENTRY_THRESHOLD = 4;

/** Elements nested deeper than this start collapsed; 0 is the root level, so a fresh tree shows two levels. */
const DEFAULT_EXPANDED_MAX_DEPTH = 0;

const DRAG_HOVER_EXPAND_DELAY_MS = 700;

/** How long a row must be held before it drags; a press released earlier stays a click that selects the element. */
const DRAG_START_DELAY_MS = 250;

/** Distance between the pointer and the drag preview, so the hovered drop target stays visible. */
const DRAG_PREVIEW_POINTER_OFFSET_PX = 16;

/**
 * Why no element can be added to a slot, independent of the user's permissions.
 *
 * @private
 */
export type SlotAddBlocker = { reason: 'slot-full'; maxElements: number } | { reason: 'no-type-available' };

/**
 * Page rule that tells the tree whether an element can be added to a slot of `parentElement`.
 *
 * @private
 */
export type SlotAddBlockerResolver = (parentElement: ContentElementNode, slotName: string) => SlotAddBlocker | null;

type SlotEntry = {
    name: string;
    title: string;
    /** Translated description, empty when the slot has none. */
    description: string;
    elements: ContentElementNode[];
    /** Translated reason why nothing can be added, `null` when adding is possible. */
    addBlockedReason: string | null;
    /** Translated title of the collection the storefront repeats the slot over, `null` for a slot rendered once. */
    repeatedOver: string | null;
    /** Item source the slot's elements see: its own `repeat.as`, else the one enclosing the element. */
    itemSource: string | null;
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
            default: null,
        },
        depth: {
            type: Number,
            default: 0,
        },
        allowDragAndDrop: {
            type: Boolean,
            default: false,
        },
        validateMoveTarget: {
            type: Function as unknown as PropType<((payload: MoveElementPayload) => boolean) | null>,
            default: null,
        },
        /** Page rule for a move that leaves the element where it is; such a target is neither offered nor forbidden. */
        isMoveWithoutEffect: {
            type: Function as PropType<(payload: MoveElementPayload) => boolean>,
        },
        getSlotAddBlocker: {
            type: Function as PropType<SlotAddBlockerResolver>,
        },
        parentElementId: {
            type: String,
            default: null,
        },
        parentSlotName: {
            type: String,
            default: null,
        },
        indexInParent: {
            type: Number,
            default: null,
        },
        /** Catalogue that names the inline mapping tokens in element labels. */
        mappingCandidates: {
            type: Array as PropType<ContentSystemMappingCandidate[]>,
            default: () => [],
        },
        /** `repeat.as` of the closest repeated slot enclosing the element, `null` outside any. */
        itemSource: { type: String as PropType<string | null>, default: null },
        pendingElementOperations: {
            type: Array as PropType<PendingElementOperation[]>,
            default: () => [],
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
        /** Set by a manual toggle or by anything that opens the element; `null` follows the default for the node. */
        expandedOverride: boolean | null;
        isNameTruncated: boolean;
        truncatedSlotTitles: Record<string, boolean>;
        dragHoverExpandTimeout: number | null;
        grabPagePoint: { x: number; y: number };
    } {
        return {
            expandedOverride: null,
            isNameTruncated: false,
            truncatedSlotTitles: {},
            dragHoverExpandTimeout: null,
            grabPagePoint: { x: 0, y: 0 },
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

        labelSegments(): ContentElementLabelSegment[] {
            const type = this.elementTypeStore.getByName(this.contentElement.component);

            return getContentElementLabelSegments(this.contentElement, type, this.languageId, {
                fallback: this.typeLabel,
                resolveMappingLabel: (path, scope) =>
                    getInlineMappingTokenLabel({ path, scope }, this.mappingCatalogues, this.$te, this.$t),
            });
        },

        /** Catalogues that name the inline mapping tokens in the element label, by token scope. */
        mappingCatalogues(): Record<MappingScope, ContentSystemMappingCandidate[]> {
            const store = Shopware.Store.get(
                'experienceStudioMappingCandidate' as never,
            ) as ExperienceStudioMappingCandidateStore;

            return { root: this.mappingCandidates, item: store.getBySource(this.itemSource) };
        },

        /** The label as plain text, for tooltips and accessible names. */
        label(): string {
            return this.labelSegments.map((segment) => segment.text).join('');
        },

        /** Tooltip HTML naming the type on the type icon, empty while the type is unknown. */
        typeIconTooltipContent(): string {
            return escape(this.typeLabel ?? '');
        },

        typeIcon(): string {
            const configuredIcon = this.elementTypeStore.getByName(this.contentElement.component)?.icon;

            return configuredIcon && configuredIcon.length > 0 ? configuredIcon : 'bars-square-s';
        },

        slotEntries(): SlotEntry[] {
            const slots = this.contentElement.slots ?? {};
            const type = this.elementTypeStore.getByName(this.contentElement.component);
            const definedSlots = type?.slots ?? [];
            const slotNames = Array.from(
                new Set([
                    ...definedSlots.map((slot) => slot.name),
                    ...Object.keys(slots),
                ]),
            );

            return slotNames.map((name) => {
                const definition = definedSlots.find((slot) => slot.name === name);

                return {
                    name,
                    title: translateContentSystemText(
                        definition?.titleSnippet,
                        definition?.title ?? name,
                        this.$te,
                        this.$t,
                    ),
                    description: translateContentSystemText(definition?.descriptionSnippet, '', this.$te, this.$t),
                    elements: Array.isArray(slots[name]) ? slots[name] : [],
                    addBlockedReason: this.resolveAddBlockedReason(name),
                    repeatedOver: getRepeatedSlotCollectionTitle(type, definition, this.$te, this.$t),
                    itemSource: definition?.repeat?.as ?? this.itemSource,
                };
            });
        },

        hasSlots(): boolean {
            return this.slotEntries.length > 0;
        },

        /** Without an override it follows depth and slot-entry count, so types loading after the layout still collapse. */
        isExpanded(): boolean {
            return (
                this.expandedOverride ??
                (this.depth <= DEFAULT_EXPANDED_MAX_DEPTH && this.slotEntries.length <= COLLAPSE_SLOT_ENTRY_THRESHOLD)
            );
        },

        isRoot(): boolean {
            return this.depth === 0;
        },

        /** Whether the selected element is a direct child, which the guide line of the children marks. */
        isParentOfSelectedElement(): boolean {
            return this.slotEntries.some((slot) => slot.elements.some((child) => child.id === this.selectedElementId));
        },

        isTreeDragActive(): boolean {
            return sidebarTreeDragState.isActive;
        },

        /** While the element is dragged its children are hidden: it cannot be dropped into itself. */
        isDragged(): boolean {
            return sidebarTreeDragState.draggedElementId === this.contentElement.id;
        },

        isOverDropTargetWithoutEffect(): boolean {
            return sidebarTreeDragState.isOverTargetWithoutEffect;
        },

        /**
         * The only slot of the element while it holds elements or awaits a moved one, so the tree can omit its slot row.
         * While that slot is empty its row stays, as the one thing an expanded empty element shows. A repeated slot
         * keeps its row too, which carries the hint that its elements show once per item.
         */
        singleSlot(): SlotEntry | null {
            const [slot] = this.slotEntries;
            const holdsElements = slot && slot.elements.length + this.pendingMoveCount(slot.name, null, 0) > 0;

            return this.slotEntries.length === 1 && holdsElements && slot.repeatedOver === null ? slot : null;
        },

        /** Tooltip HTML for the element name, empty while the name fits. */
        nameTooltipContent(): string {
            return this.isNameTruncated ? escape(this.label) : '';
        },

        /**
         * The slot the add button on the element row fills: the single slot whose row the tree omits,
         * or the empty only slot while the element is collapsed and its slot row is out of sight.
         */
        elementRowAddSlot(): SlotEntry | null {
            return this.singleSlot ?? (!this.isExpanded && this.slotEntries.length === 1 ? this.slotEntries[0] : null);
        },

        /** Tooltip HTML for the add button on the element row, empty when there is none. */
        elementAddTooltipContent(): string {
            const slot = this.elementRowAddSlot;

            return slot ? escape(slot.addBlockedReason ?? slot.description) : '';
        },

        /** Number of direct child elements across all slots, zero while the element is expanded. */
        collapsedChildCount(): number {
            return this.isExpanded ? 0 : this.slotEntries.reduce((count, slot) => count + slot.elements.length, 0);
        },

        isSelected(): boolean {
            return this.selectedElementId === this.contentElement.id;
        },

        isPendingDelete(): boolean {
            return this.pendingElementOperations.some(
                (pending) => pending.elementId === this.contentElement.id && pending.operation === 'delete',
            );
        },

        /** A moved element leaves its old place at once; a placeholder at the target stands in for it. */
        isPendingMove(): boolean {
            return this.pendingElementOperations.some(
                (pending) => pending.elementId === this.contentElement.id && pending.operation === 'move',
            );
        },

        /** One placeholder row below the element per requested copy that has not arrived yet. */
        pendingDuplicateCount(): number {
            return this.pendingElementOperations.filter(
                (pending) => pending.elementId === this.contentElement.id && pending.operation === 'duplicate',
            ).length;
        },

        allowEdit(): boolean {
            return this.acl.can('experience_studio.editor');
        },
    },

    watch: {
        selectedElementId: {
            immediate: true,
            handler(selectedElementId: string | null): void {
                if (this.containsElement(selectedElementId)) {
                    this.expandElement();
                }
            },
        },
    },

    beforeUnmount(): void {
        this.cancelDragHoverExpand();
    },

    methods: {
        /** Placeholder rows to show before `index` of a slot, or at its end for `null`. */
        pendingMoveCount(slotName: string, index: number | null, siblingCount: number): number {
            const list = { parentElementId: this.contentElement.id, slotName, siblingCount };

            return countPendingMovesInto(this.pendingElementOperations, list, index);
        },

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

            this.expandedOverride = !this.isExpanded;
        },

        resolveAddBlockedReason(slotName: string): string | null {
            if (!this.allowEdit) {
                return this.$t('sw-privileges.tooltip.warning');
            }

            const blocker = this.getSlotAddBlocker?.(this.contentElement, slotName) ?? null;

            if (blocker?.reason === 'slot-full') {
                return this.$t(
                    'sw-experience-studio.detail.sidebarTree.addElementSlotFull',
                    { count: blocker.maxElements },
                    blocker.maxElements,
                );
            }

            if (blocker?.reason === 'no-type-available') {
                return this.$t('sw-experience-studio.detail.sidebarTree.addElementNoTypeAvailable');
            }

            return null;
        },

        isTextTruncated(event: PointerEvent): boolean {
            const element = event.currentTarget as HTMLElement;

            return element.scrollWidth > element.clientWidth;
        },

        // Measuring swaps the trigger element, which a drag would see as leaving and entering drop targets.
        onNamePointerEnter(event: PointerEvent): void {
            if (this.isTreeDragActive) {
                return;
            }

            this.isNameTruncated = this.isTextTruncated(event);
        },

        onSlotTitlePointerEnter(slotName: string, event: PointerEvent): void {
            if (this.isTreeDragActive) {
                return;
            }

            this.truncatedSlotTitles[slotName] = this.isTextTruncated(event);
        },

        /** Drops the hover listener of a tooltip trigger while a drag runs, so no tooltip covers drop targets. */
        tooltipTriggerAttributes(tooltip: Record<string, unknown>): Record<string, unknown> {
            if (!this.isTreeDragActive) {
                return tooltip;
            }

            const attributes = { ...tooltip };
            delete attributes.onMouseover;

            return attributes;
        },

        slotTitleHtml(slot: SlotEntry): string {
            return `<strong class="sw-experience-studio-sidebar-tree-node__tooltip-title">${escape(slot.title)}</strong>`;
        },

        /** Tooltip HTML for a slot title: the full title while it is truncated, then the description. */
        slotTitleTooltipContent(slot: SlotEntry): string {
            const description = escape(slot.description);

            if (!this.truncatedSlotTitles[slot.name]) {
                return description;
            }

            return [this.slotTitleHtml(slot), description].filter((part) => part !== '').join('<br>');
        },

        /**
         * Tooltip HTML for the add button of a slot row. It always names the slot, so a truncated title stays
         * readable from the keyboard, followed by the blocking reason or else the description.
         */
        slotAddTooltipContent(slot: SlotEntry): string {
            return [this.slotTitleHtml(slot), escape(slot.addBlockedReason ?? slot.description)]
                .filter((part) => part !== '')
                .join('<br>');
        },

        addButtonLabel(target: string): string {
            return this.$t('sw-experience-studio.detail.sidebarTree.addElementToSlot', { slot: target });
        },

        onAddElement(slot: SlotEntry, event: MouseEvent): void {
            if (slot.addBlockedReason !== null) {
                return;
            }

            this.$emit('add-element', {
                parentElementId: this.contentElement.id,
                slotName: slot.name,
                anchorElement: event.currentTarget as HTMLElement | null,
            });
        },

        onDuplicateElement(): void {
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

        /** Whether the element is this element itself or one of its descendants. */
        containsElement(elementId: string | null): boolean {
            return elementId !== null && this.collectSubtreeIds(this.contentElement).includes(elementId);
        },

        expandElement(): void {
            this.expandedOverride = true;
        },

        rememberGrabPoint(event: MouseEvent | TouchEvent): void {
            const point = 'touches' in event ? event.touches[0] : event;

            this.grabPagePoint = { x: point.pageX, y: point.pageY };
        },

        resetDragState(): void {
            this.cancelDragHoverExpand();
            sidebarTreeDragState.isActive = false;
            sidebarTreeDragState.draggedElementId = null;
            clearDropTarget();
        },

        dragConfig() {
            return {
                dragGroup: (this.$options.constants as { DRAG_GROUP: string }).DRAG_GROUP,
                delay: DRAG_START_DELAY_MS,
                disabled: !this.allowDragAndDrop || this.isPendingDelete,
                data: {
                    elementId: this.contentElement.id,
                    elementComponent: this.contentElement.component,
                    subtreeIds: this.collectSubtreeIds(this.contentElement),
                },
                // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
                onDragStart: this.onDragStart,
                // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
                onDragEnter: this.onDragEnterTarget,
                // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
                onDragLeave: this.onDragLeaveTarget,
                // eslint-disable-next-line @typescript-eslint/unbound-method
                onDrop: this.onDropElement,
            };
        },

        /** Marks the tree as dragging and turns the directive's full-width row copy into a chip beside the pointer. */
        onDragStart(dragConfig: unknown, draggedElement: HTMLElement, dragPreview: HTMLElement): void {
            sidebarTreeDragState.isActive = true;
            sidebarTreeDragState.draggedElementId = this.contentElement.id;
            dragPreview.style.width = '';
            // Rows are positioned for their insert line, a rule that outranks the directive's `position: absolute`
            // for its preview and would leave the chip in the flow at the end of the body.
            dragPreview.style.position = 'absolute';
            // The directive drops a cancelled touch drag without calling `onDrop`.
            // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
            document.addEventListener('touchcancel', this.resetDragState, { once: true });
            // After the render that opens the drop zones for the drag.
            void this.$nextTick(() => announceHoveredDropZones(draggedElement));

            // The directive keeps the preview at the grab offset under the pointer and moves it by its inline position.
            const offsetX = this.grabPagePoint.x - parseFloat(dragPreview.style.left) + DRAG_PREVIEW_POINTER_OFFSET_PX;
            const offsetY = this.grabPagePoint.y - parseFloat(dragPreview.style.top) + DRAG_PREVIEW_POINTER_OFFSET_PX;
            dragPreview.style.transform = `translate(${offsetX}px, ${offsetY}px)`;
        },

        /**
         * The drag directive reports hovered drop targets only to the dragged element, so the dragged element runs
         * the delay and the hovered element hands over how to open itself in its drop data.
         */
        onDragEnterTarget(dragData: unknown, dropData: DropTargetData | null): void {
            this.cancelDragHoverExpand();
            sidebarTreeDragState.isOverTargetWithoutEffect =
                dropData !== null && this.movesWithoutEffect({ elementId: this.contentElement.id }, dropData);

            const expandHoveredElement = dropData?.expandHoveredElement;

            if (!expandHoveredElement) {
                return;
            }

            this.dragHoverExpandTimeout = window.setTimeout(() => {
                this.dragHoverExpandTimeout = null;
                expandHoveredElement();
            }, DRAG_HOVER_EXPAND_DELAY_MS);
        },

        onDragLeaveTarget(): void {
            this.cancelDragHoverExpand();
            clearDropTarget();
        },

        movesWithoutEffect(dragData: { elementId: string }, dropData: Omit<MoveElementPayload, 'elementId'>): boolean {
            return (
                this.isMoveWithoutEffect?.({
                    elementId: dragData.elementId,
                    newParentElementId: dropData.newParentElementId,
                    newSlotName: dropData.newSlotName,
                    newIndex: dropData.newIndex,
                }) === true
            );
        },

        cancelDragHoverExpand(): void {
            if (this.dragHoverExpandTimeout === null) {
                return;
            }

            window.clearTimeout(this.dragHoverExpandTimeout);
            this.dragHoverExpandTimeout = null;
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
                    // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
                    expandHoveredElement: this.hasSlots && !this.isExpanded && !this.isDragged ? this.expandElement : null,
                } satisfies DropTargetData,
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

            if (this.movesWithoutEffect(dragData, dropData)) {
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
            // The directive ends a drag without leaving the hovered target.
            this.resetDragState();
            // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
            document.removeEventListener('touchcancel', this.resetDragState);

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
