/**
 * @sw-package framework
 *
 * Reads what the template of a component offers besides its blocks: the slots it renders, the template refs
 * plugin code reaches through `this.$refs`, and the position identifiers that apps add their content at. All of
 * them are read from the template the component renders after the merge, so an extend child lists what its
 * parent renders too. CSS classes are no public API.
 */
import { NodeTypes } from '@vue/compiler-dom';
import type { DirectiveNode, ElementNode, TemplateChildNode } from '@vue/compiler-dom';
import { byCodePoint } from '../../helpers/code-point-order';
import { BOTH_STATES, inBothStates, mergeStates } from '../../model/flag-states';
import type { FlagContext } from '../../model/flag-states';
import type { UnitMembers, Member, TemplateKind, TemplatePlace } from '../../model/members';
import type { BlockNode } from './block-tree';
import { BranchStack, walkBranches } from './flag-branches';
import { blockBoundary, lineAt } from './rendered-template';
import type { RenderedTemplate } from './rendered-template';
import { contentOf, directive, staticAttribute } from './template-nodes';

type TemplateMember = Member<TemplateKind>;

/** What the reader knows of a member from its element alone, before it adds the place of the element. */
type Found = TemplateMember extends infer Each
    ? Each extends TemplateMember
        ? Omit<Each, keyof TemplatePlace | 'at' | 'markers' | 'isPrivate' | 'states'>
        : never
    : never;

const SLOT_TAG = 'slot';

// Vue takes a prop in both spellings.
const POSITION_ATTRIBUTES = [
    'position-identifier',
    'positionIdentifier',
];

// An expression that is one string without a placeholder, in any of the three quotes.
const STRING_LITERAL = /^(?:'([^'\\]*)'|"([^"\\]*)"|`([^`$\\]*)`)$/;

const NO_VALUE = [
    '',
    'null',
    'undefined',
];

/** The `v-bind` of the element for the attribute `name`, as `:ref="..."` is for `ref`. */
function binding(element: ElementNode, name: string): DirectiveNode | undefined {
    return element.props.find(
        (prop): prop is DirectiveNode =>
            prop.type === NodeTypes.DIRECTIVE && prop.name === 'bind' && contentOf(prop.arg) === name,
    );
}

function onOneLine(expression: string | undefined): string {
    return (expression ?? '').replace(/\s+/g, ' ').trim();
}

function stringLiteral(expression: string): string | undefined {
    return STRING_LITERAL.exec(expression)
        ?.slice(1)
        .find((text) => text !== undefined);
}

/** The props a `<slot>` passes to its content: its attributes and bindings besides the name of the slot. */
function slotScope(slot: ElementNode): string[] {
    const names = slot.props.flatMap((prop) => {
        if (prop.type === NodeTypes.ATTRIBUTE) {
            return [prop.name];
        }

        if (prop.name !== 'bind') {
            return [];
        }

        return [contentOf(prop.arg) ?? `...${onOneLine(contentOf(prop.exp))}`];
    });

    return names.filter((name) => name !== 'name').sort(byCodePoint);
}

/**
 * What makes two places of a member differ for a plugin. A ref points to one kind of target, a slot passes one
 * scope, a position identifier sits on one host, and all are rendered inside one block, which a plugin replaces
 * when it overrides that block.
 */
const PLACE_DETAILS: { [Kind in TemplateKind]: (member: Member<Kind>) => unknown } = {
    slot: ({ scope }) => scope,
    ref: ({ target, list }) => [
        target,
        list,
    ],
    position: ({ host }) => host,
};

function placeKey<Kind extends TemplateKind>(member: Member<Kind>): string {
    const details = (PLACE_DETAILS[member.kind] as (member: Member<Kind>) => unknown)(member);

    return JSON.stringify([
        member.kind,
        member.name,
        member.block,
        details,
    ]);
}

class TemplateMemberReader {
    private readonly members: TemplateMember[] = [];

    private readonly notes = new Set<string>();

    /** The open blocks, each with the number of conditional elements around its start. */
    private readonly open: { block: BlockNode; depth: number }[] = [];

    private readonly branches = new BranchStack();

    private loops = 0;

    public constructor(
        private readonly template: RenderedTemplate,
        private readonly flags: FlagContext,
    ) {}

    public read(): UnitMembers {
        this.visit(this.template.nodes);

        return {
            members: mergeStates(this.members, placeKey),
            notes: [...this.notes].sort(byCodePoint),
            sections: {},
        };
    }

    private visit(nodes: TemplateChildNode[]): void {
        walkBranches(nodes, this.flags, {
            comment: (content) => this.visitComment(content),
            element: (element, branch) => this.branches.enter(branch, () => this.visitElement(element)),
        });
    }

    private visitComment(content: string): void {
        const boundary = blockBoundary(this.template, content);

        if (boundary === 'end') {
            this.open.pop();
        } else if (boundary !== null) {
            this.open.push({ block: boundary, depth: this.branches.depth });
        }
    }

    private visitElement(element: ElementNode): void {
        const isLoop = directive(element, ['for']) !== undefined;

        this.loops += isLoop ? 1 : 0;
        this.readRef(element);
        this.readSlot(element);
        this.readPosition(element);
        this.visit(element.children);
        this.loops -= isLoop ? 1 : 0;
    }

    private readRef(element: ElementNode): void {
        const name = staticAttribute(element, 'ref');
        const bound = binding(element, 'ref');

        if (name !== undefined) {
            this.add(element, { kind: 'ref', name, target: element.tag, list: this.loops > 0 });
        } else if (bound !== undefined) {
            this.notes.add(`dynamic-ref ${onOneLine(contentOf(bound.exp))}`);
        }
    }

    private readSlot(element: ElementNode): void {
        const bound = binding(element, 'name');

        if (element.tag !== SLOT_TAG) {
            return;
        }

        if (bound !== undefined) {
            this.notes.add(`dynamic-slot ${onOneLine(contentOf(bound.exp))}`);

            return;
        }

        this.add(element, { kind: 'slot', name: staticAttribute(element, 'name') ?? 'default', scope: slotScope(element) });
    }

    /**
     * A bound identifier that is a plain string names the position like an attribute does. Any other expression
     * gets its value at runtime, and one without a value declares no position.
     */
    private readPosition(element: ElementNode): void {
        const named = POSITION_ATTRIBUTES.map((name) => staticAttribute(element, name)).find(Boolean);
        const bound = onOneLine(POSITION_ATTRIBUTES.map((name) => contentOf(binding(element, name)?.exp)).find(Boolean));
        const id = named ?? stringLiteral(bound);

        if (id) {
            this.add(element, { kind: 'position', name: id, host: element.tag });
        } else if (id === undefined && !NO_VALUE.includes(bound)) {
            this.notes.add(`dynamic-position-identifier ${bound}`);
        }
    }

    /** A member renders where its block does, unless a conditional element between the two leaves a state out. */
    private add(element: ElementNode, found: Found): void {
        const place = this.open.at(-1);

        this.members.push({
            ...found,
            block: place?.block.name ?? null,
            at: lineAt(this.template, element.loc.start.offset),
            markers: [],
            isPrivate: false,
            states: inBothStates(place?.block.states ?? BOTH_STATES, this.branches.within(place?.depth)),
        });
    }
}

/**
 * @private
 *
 * The slots, template refs and position identifiers of the rendered `template`, each once per place that differs
 * in what a plugin sees of it.
 */
export function readTemplateMembers(template: RenderedTemplate, flags: FlagContext): UnitMembers {
    return new TemplateMemberReader(template, flags).read();
}
