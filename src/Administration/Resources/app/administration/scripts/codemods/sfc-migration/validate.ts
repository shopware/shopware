/**
 * @sw-package framework
 */

/**
 * The codemod's safety gate: a generated SFC is only accepted when the real build transform lowers it and Vue's
 * own compiler accepts the result. Whatever the toolchain would reject is reported instead of written.
 */

// The '.ts' specifier is required: a bare '../index' resolves to the CJS jiti bridge under Jest,
// which bypasses the transform pipeline (see build/vue-setup-transform/index.spec/helpers.ts).

import { transformShopwareSetupSfc } from '../../../build/vue-setup-transform/index.ts';
import { parse, compileScript, compileTemplate, type SFCScriptBlock } from '@vue/compiler-sfc';
import { camelize, capitalize } from 'vue';
// The standalone API with explicitly imported plugins is required: prettier's main entry loads its
// implementation through dynamic import(), which Jest's CJS sandbox rejects.
import { format } from 'prettier/standalone';
import * as prettierPluginHtml from 'prettier/plugins/html';
import * as prettierPluginBabel from 'prettier/plugins/babel';
import * as prettierPluginEstree from 'prettier/plugins/estree';
import * as prettierPluginTypescript from 'prettier/plugins/typescript';
import * as prettierPluginPostcss from 'prettier/plugins/postcss';

// Mirrors .prettierrc.js, inlined because resolving the config needs the dynamic import() avoided above.
// prettier-plugin-multiline-arrays is left out for the same reason; the prettier check skips .vue files anyway.
const PRETTIER_OPTIONS: Parameters<typeof format>[1] = {
    parser: 'vue',
    singleQuote: true,
    tabWidth: 4,
    printWidth: 125,
    trailingComma: 'all',
    plugins: [
        prettierPluginHtml,
        prettierPluginBabel,
        prettierPluginEstree,
        prettierPluginTypescript,
        prettierPluginPostcss,
    ],
};

// First line only: Vue compiler errors append multi-line code frames that would flood the report.
function errorMessage(error: unknown): string {
    return (error instanceof Error ? error.message : String(error)).split('\n')[0].trim();
}

/** Prettier owns all indentation of the assembled output and doubles as a syntax pre-check. */
async function formatSfc(sfc: string): Promise<string> {
    return format(sfc, PRETTIER_OPTIONS);
}

type ScriptImports = Readonly<Partial<Record<string, { isFromSetup: boolean }>>>;

const SELF_REFERENCE_SUFFIX = '__self';
/** The block runtime tags must never resolve to a binding, not even to a normal-script import. */
const BLOCK_RUNTIME_TAGS = new Set(['sw-block', 'sw-block-parent']);

function componentTag(name: string): string {
    return name.endsWith(SELF_REFERENCE_SUFFIX) ? name.slice(0, -SELF_REFERENCE_SUFFIX.length) : name;
}

/** The binding Vue's `resolveSetupReference()` selects for a template asset, in lookup order. */
function setupBinding(name: string, bindings: Readonly<Record<string, unknown>>): string | null {
    const camelName = camelize(name);
    const candidates = [name, camelName, capitalize(camelName)];
    const dotIndex = name.indexOf('.');

    if (dotIndex > 0) {
        const camelNamespace = camelize(name.slice(0, dotIndex));

        candidates.push(name.slice(0, dotIndex), camelNamespace, capitalize(camelNamespace));
    }

    return candidates.find((candidate) => candidate in bindings) ?? null;
}

/**
 * The first setup binding that turns a globally resolved component tag into a setup reference. A normal-script
 * import is the one valid case: local components stay in that script and `<script setup>` exposes them.
 */
function componentBindingCollision(
    unboundComponents: string[],
    boundComponents: string[],
    bindings: Readonly<Record<string, unknown>>,
    imports: ScriptImports,
): string | null {
    const stillGlobal = new Set(boundComponents.map(componentTag));

    for (const tag of unboundComponents.map(componentTag)) {
        const binding = stillGlobal.has(tag) ? null : setupBinding(tag, bindings);

        if (binding !== null && (imports[binding]?.isFromSetup !== false || BLOCK_RUNTIME_TAGS.has(tag))) {
            return `binding '${binding}' shadows a component tag the template renders`;
        }
    }

    return null;
}

/** The first setup binding that turns a globally resolved directive into a setup reference. */
function directiveBindingCollision(
    unboundDirectives: string[],
    boundDirectives: string[],
    bindings: Readonly<Record<string, unknown>>,
    imports: ScriptImports,
): string | null {
    const stillGlobal = new Set(boundDirectives);

    for (const directive of unboundDirectives) {
        const binding = stillGlobal.has(directive) ? null : setupBinding(`v-${directive}`, bindings);

        if (binding !== null && imports[binding]?.isFromSetup !== false) {
            return `binding '${binding}' shadows a directive the template renders`;
        }
    }

    return null;
}

/** Compiles the template without and with the script's bindings, and compares what each resolves globally. */
function validateTemplate(source: string, vuePath: string, script: SFCScriptBlock): string | null {
    const unbound = compileTemplate({ source, filename: vuePath, id: vuePath });

    if (unbound.errors.length > 0) {
        return errorMessage(unbound.errors[0]);
    }

    const bindings = script.bindings ?? {};
    const bound = compileTemplate({
        source,
        filename: vuePath,
        id: vuePath,
        compilerOptions: { bindingMetadata: bindings },
    });

    if (bound.errors.length > 0) {
        return errorMessage(bound.errors[0]);
    }

    if (!unbound.ast || !bound.ast) {
        return 'Vue did not return a template AST for the generated SFC';
    }

    const imports = script.imports ?? {};

    return (
        componentBindingCollision(unbound.ast.components, bound.ast.components, bindings, imports) ??
        directiveBindingCollision(unbound.ast.directives, bound.ast.directives, bindings, imports)
    );
}

/**
 * `null` when the SFC survives the full toolchain, otherwise the first error message.
 * The filename must be the real target path: the transform infers mode and component name from it.
 */
function validateSfc(sfc: string, vuePath: string): string | null {
    let lowered;

    try {
        lowered = transformShopwareSetupSfc(sfc, vuePath);
    } catch (error) {
        return errorMessage(error);
    }

    if (lowered === null) {
        return 'Vue could not parse the generated SFC';
    }

    const { descriptor, errors } = parse(lowered.code, { filename: vuePath });

    if (errors.length > 0) {
        return errorMessage(errors[0]);
    }

    let script: SFCScriptBlock;

    try {
        script = compileScript(descriptor, { id: vuePath });
    } catch (error) {
        return errorMessage(error);
    }

    return descriptor.template ? validateTemplate(descriptor.template.content, vuePath, script) : null;
}

export { formatSfc, validateSfc };
