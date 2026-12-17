/**
 * @sw-package framework
 *
 * Reads what the template of a component offers besides its blocks: the slots it renders, the template refs
 * plugin code reaches through `this.$refs`, and the position identifiers that apps add their content at. All of
 * them are read from the template the component renders after the merge, so an extend child lists what its
 * parent renders too. CSS classes are no public API. An element that hands the position identifier of the
 * component on is a relay, which `relayed-positions.ts` follows.
 */
import { NodeTypes } from '@vue/compiler-dom';
import type { DirectiveNode, ElementNode, TemplateChildNode } from '@vue/compiler-dom';
import { byCodePoint } from '../../helpers/code-point-order';
import { BOTH_STATES, inBothStates, mergeStates } from '../../model/flag-states';
import type { Marker } from '../../../../eslint-rules/deprecation-rules/utils/api-markers';
import type { FlagContext, FlagStates } from '../../model/flag-states';
import type { UnitMembers, Member, TemplateKind, TemplatePlace } from '../../model/members';
import type { BlockNode } from './block-tree';
import { BranchStack, walkBranches } from './flag-branches';
import { blockBoundary, lineAt } from './rendered-template';
import type { RenderedTemplate } from './rendered-template';
import { contentOf, directive, staticAttribute } from './template-nodes';

type TemplateMember = Member<TemplateKind>;

/** @private */
export type TemplateMembers = UnitMembers & { relays: Relay[]; bare: BareHost[] };

/** What the reader knows of a member from its element alone, before it adds the place of the element. */
type Found = TemplateMember extends infer Each
    ? Each extends TemplateMember
        ? Omit<Each, keyof TemplatePlace | 'at' | 'markers' | 'isPrivate' | 'states'>
        : never
    : never;

const SLOT_TAG = 'slot';

/** @private */
export const POSITION_PROP = 'positionIdentifier';

// Vue takes a prop in both spellings.
const POSITION_ATTRIBUTES = [
    'position-identifier',
    POSITION_PROP,
];

// An expression that is one string without a placeholder, in any of the three quotes.
const STRING_LITERAL = /^(?:'([^'\\]*)'|"([^"\\]*)"|`([^`$\\]*)`)$/;

// The prop alone, or followed by a string.
const RELAYED = new RegExp(`^${POSITION_PROP}(?:\\s*\\+\\s*(.+))?$`);

const NO_VALUE = [
    '',
    'null',
    'undefined',
];

/**
 * @private
 *
 * An element that renders with the position identifier of its component, followed by `suffix`. It gets it `via`
 * a binding of the prop, or with `v-bind="$attrs"` from a component that takes the identifier as an attribute.
 * `expression` is the binding as the template writes it. `deprecations` are the `@deprecated` markers of the
 * blocks around the element, which announce that the component stops rendering the position.
 */
export interface Relay {
    suffix: string;
    host: string;
    via: 'prop' | 'attrs';
    expression: string;
    states: FlagStates;
    deprecations: Marker[];
}

/**
 * @private
 *
 * A component element without a position identifier, which gets the default of the prop of its component.
 */
export type BareHost = Pick<Member<'position'>, 'host' | 'block' | 'at' | 'states'>;

/** What the position identifier attributes of an element say. */
type PositionBinding =
    | { is: 'id'; name: string }
    | ({ is: 'relay' } & Pick<Relay, 'suffix' | 'via' | 'expression'>)
    | { is: 'dynamic'; expression: string }
    | { is: 'bare' }
    | { is: 'none' };

const NO_POSITION: PositionBinding = { is: 'none' };

/** @private */
export function dynamicPositionNote(expression: string): string {
    return `dynamic-position-identifier ${expression}`;
}

/** The `v-bind` of the element for the attribute `name`, as `:ref="..."` is for `ref`. */
function binding(element: ElementNode, name: string): DirectiveNode | undefined {
    return element.props.find(
        (prop): prop is DirectiveNode =>
            prop.type === NodeTypes.DIRECTIVE && prop.name === 'bind' && contentOf(prop.arg) === name,
    );
}

function passesAttributes(element: ElementNode): boolean {
    return element.props.some(
        (prop) =>
            prop.type === NodeTypes.DIRECTIVE &&
            prop.name === 'bind' &&
            prop.arg === undefined &&
            contentOf(prop.exp) === '$attrs',
    );
}

function onOneLine(expression: string | undefined): string {
    return (expression ?? '').replace(/\s+/g, ' ').trim();
}

/** @private */
export function stringLiteral(expression: string): string | undefined {
    return STRING_LITERAL.exec(expression)
        ?.slice(1)
        .find((text) => text !== undefined);
}

function relayedSuffix(expression: string): string | undefined {
    const relayed = RELAYED.exec(expression);

    if (relayed === null) {
        return undefined;
    }

    return relayed[1] === undefined ? '' : stringLiteral(relayed[1]);
}

/**
 * A bound identifier that is a plain string names the position like an attribute does, and one that is the prop of
 * the component hands that on. Any other expression gets its value at runtime, and one without a value declares no
 * position. An element without any of them gets the identifier with the attributes it is passed.
 */
function positionBinding(element: ElementNode): PositionBinding {
    const named = POSITION_ATTRIBUTES.map((name) => staticAttribute(element, name));
    const bound = POSITION_ATTRIBUTES.map((name) => contentOf(binding(element, name)?.exp));
    const expression = onOneLine(bound.find(Boolean));
    const id = named.find(Boolean) ?? stringLiteral(expression);

    if (id !== undefined) {
        return id === '' ? NO_POSITION : { is: 'id', name: id };
    }

    if (![...named, ...bound].some((value) => value !== undefined)) {
        if (passesAttributes(element)) {
            return { is: 'relay', suffix: '', via: 'attrs', expression: 'v-bind="$attrs"' };
        }

        return element.tag.includes('-') ? { is: 'bare' } : NO_POSITION;
    }

    if (NO_VALUE.includes(expression)) {
        return NO_POSITION;
    }

    const suffix = relayedSuffix(expression);

    return suffix === undefined ? { is: 'dynamic', expression } : { is: 'relay', suffix, via: 'prop', expression };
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

/** @private */
export function placeKey<Kind extends TemplateKind>(member: Member<Kind>): string {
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

    private readonly relays: Relay[] = [];

    private readonly bare: BareHost[] = [];

    private readonly notes = new Set<string>();

    /** The open blocks, each with the number of conditional elements around its start. */
    private readonly open: { block: BlockNode; depth: number }[] = [];

    private readonly branches = new BranchStack();

    private loops = 0;

    public constructor(
        private readonly template: RenderedTemplate,
        private readonly flags: FlagContext,
    ) {}

    public read(): TemplateMembers {
        this.visit(this.template.nodes);

        return {
            members: mergeStates(this.members, placeKey),
            notes: [...this.notes].sort(byCodePoint),
            sections: {},
            relays: this.relays,
            bare: this.bare,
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

    private readPosition(element: ElementNode): void {
        const position = positionBinding(element);

        if (position.is === 'id') {
            this.add(element, {
                kind: 'position',
                name: position.name,
                host: element.tag,
                identifier: position.name,
                hostDeprecations: [],
            });
        } else if (position.is === 'relay') {
            const { suffix, via, expression } = position;

            this.relays.push({
                suffix,
                via,
                expression,
                host: element.tag,
                states: this.statesAt(),
                deprecations: this.open.flatMap(({ block }) => block.markers).filter(({ tag }) => tag === 'deprecated'),
            });
        } else if (position.is === 'dynamic') {
            this.notes.add(dynamicPositionNote(position.expression));
        } else if (position.is === 'bare') {
            this.bare.push({ host: element.tag, ...this.placeOf(element) });
        }
    }

    /** A member renders where its block does, unless a conditional element between the two leaves a state out. */
    private statesAt(): FlagStates {
        const place = this.open.at(-1);

        return inBothStates(place?.block.states ?? BOTH_STATES, this.branches.within(place?.depth));
    }

    private placeOf(element: ElementNode): Pick<TemplateMember, 'block' | 'at' | 'states'> {
        return {
            block: this.open.at(-1)?.block.name ?? null,
            at: lineAt(this.template, element.loc.start.offset),
            states: this.statesAt(),
        };
    }

    private add(element: ElementNode, found: Found): void {
        this.members.push({ ...found, ...this.placeOf(element), markers: [], isPrivate: false });
    }
}

/**
 * @private
 *
 * The slots, template refs and position identifiers of the rendered `template`, each once per place that differs
 * in what a plugin sees of it, and the relays of its position identifier.
 */
export function readTemplateMembers(template: RenderedTemplate, flags: FlagContext): TemplateMembers {
    return new TemplateMemberReader(template, flags).read();
}
