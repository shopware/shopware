/**
 * @sw-package framework
 *
 * The hand-written part of the types that templates of single-file components use.
 * `global-components.d.ts` is generated and assigns them to the names of the components and directives.
 */
import type { DefineComponent, Directive } from 'vue';
import type { DragConfig, DropConfig } from 'src/app/directive/dragdrop.directive';

type UppercaseLetter =
    | 'A'
    | 'B'
    | 'C'
    | 'D'
    | 'E'
    | 'F'
    | 'G'
    | 'H'
    | 'I'
    | 'J'
    | 'K'
    | 'L'
    | 'M'
    | 'N'
    | 'O'
    | 'P'
    | 'Q'
    | 'R'
    | 'S'
    | 'T'
    | 'U'
    | 'V'
    | 'W'
    | 'X'
    | 'Y'
    | 'Z';

/* eslint-disable @typescript-eslint/no-explicit-any -- nothing is known about the props, events and slots */
interface UnknownProps {
    [prop: string]: any;
    /** `@change` arrives as `onChange`. A function type spares inline handlers the annotation of their parameters. */
    [listener: `on${UppercaseLetter}${string}`]: ((...payload: any[]) => any) | undefined;
}

/**
 * @private
 *
 * A component with a Twig template. Extensions can change its props and blocks at runtime and no type checker reads
 * the template, so every prop, event and slot is `any`: the type only says that the component exists.
 * A component gets its real type when it becomes a single-file component.
 */
export interface TwigComponent {
    new (): {
        $props: UnknownProps;
        $slots: Record<string, (props: any) => any>;
    };
}
/* eslint-enable @typescript-eslint/no-explicit-any */

/**
 * @private
 *
 * `sw-block` requires `sw-internal-component-name`. The Shopware setup transform adds that prop at build time, so no
 * source file contains it and the type check would report every `sw-block`.
 */
export type SwBlock = DefineComponent<{ name?: string; extends?: string; data?: object | null }>;

type Placement = 'top' | 'right' | 'bottom' | 'left';

interface TooltipConfig {
    message?: string;
    position?: Placement;
    width?: number | string;
    showDelay?: number;
    hideDelay?: number;
    disabled?: boolean;
    appearance?: string;
    showOnDisabledElements?: boolean;
    zIndex?: number | null;
}

interface PopoverConfig {
    active?: boolean;
    targetSelector?: string;
    resizeWidth?: boolean;
    style?: Record<string, string>;
}

/**
 * What a template passes to each directive. A directive without an entry fails `generate-global-components.spec.ts`,
 * because the type check skips the errors of declaration files.
 */
interface DirectiveValues {
    autofocus: undefined;
    // `v-click-outside` is a package without types
    'click-outside': unknown;
    /* eslint-disable @typescript-eslint/no-explicit-any -- the callbacks receive whatever `data` the template passes */
    draggable: Partial<DragConfig<any>> | null | undefined;
    droppable: Partial<DropConfig<any>> | null | undefined;
    /* eslint-enable @typescript-eslint/no-explicit-any */
    popover: PopoverConfig | null | undefined;
    responsive: Record<string, number | ((elementSize: DOMRectReadOnly) => boolean)>;
    tooltip: string | TooltipConfig;
}

/** @private */
export type GlobalDirective<Name extends keyof DirectiveValues> = Directive<HTMLElement, DirectiveValues[Name]>;
