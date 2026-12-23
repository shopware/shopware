/**
 * @sw-package framework
 *
 * Renders `src/global-components.d.ts`, which tells the type check of `.vue` templates what each global name is.
 */
import type { GlobalComponent, GlobalNames } from './global-names';

/** The component whose type is written by hand, see `src/template-types.d.ts`. */
const HAND_WRITTEN: Record<string, string> = { 'sw-block': 'SwBlock' };

/** @private The command shown in the generated file and when it is stale. */
export const REGENERATE_COMMAND = 'composer admin:generate-global-components';

const FILE_HEADER = `/**
 * @sw-package framework
 *
 * The components and directives that templates use without an import.
 * Single-file components and Meteor components have their real types here.
 * Components with a Twig template are a \`TwigComponent\`, which accepts every prop, event and slot.
 *
 * Generated. Run \`${REGENERATE_COMMAND}\` after adding, removing or migrating a component or directive.
 */`;

/** `src/app/component/sw-example.vue` gives `./app/component/sw-example.vue`, next to the generated file. */
function specifierOf(module: string): string {
    return module.replace(/^src\//, './');
}

function componentType({ name, type }: GlobalComponent): string {
    if (Object.hasOwn(HAND_WRITTEN, name)) {
        return HAND_WRITTEN[name];
    }

    return type ? `(typeof import('${specifierOf(type.module)}'))['${type.name}']` : 'TwigComponent';
}

/** `click-outside` gives `vClickOutside`, the name Vue looks a directive up by. */
function directiveKey(name: string): string {
    return `v-${name}`.replace(/-(\w)/g, (_, letter: string) => letter.toUpperCase());
}

/** @private */
export function renderDeclarations({ components, directives }: GlobalNames): string {
    const missing = Object.keys(HAND_WRITTEN).filter((name) => !components.some((component) => component.name === name));

    if (missing.length > 0) {
        throw new Error(`Remove the hand-written type of ${missing.join(', ')}, no such component is registered.`);
    }

    return [
        FILE_HEADER,
        "import type { GlobalDirective, SwBlock, TwigComponent } from './template-types';",
        '',
        "declare module 'vue' {",
        '    interface GlobalComponents {',
        ...components.map((component) => `        '${component.name}': ${componentType(component)};`),
        '    }',
        '',
        '    interface GlobalDirectives {',
        ...directives.map((name) => `        ${directiveKey(name)}: GlobalDirective<'${name}'>;`),
        '    }',
        '}',
        '',
    ].join('\n');
}
