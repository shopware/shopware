/**
 * @sw-package framework
 *
 * Converts one Options API component (script + twig template) into a formatted,
 * compiler-validated native setup SFC.
 */

import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';
import { format } from 'prettier/standalone';
import * as prettierPluginBabel from 'prettier/plugins/babel';
import * as prettierPluginEstree from 'prettier/plugins/estree';
import * as prettierPluginHtml from 'prettier/plugins/html';
import * as prettierPluginPostcss from 'prettier/plugins/postcss';
import * as prettierPluginTypescript from 'prettier/plugins/typescript';
import { camelize, capitalize } from 'vue';
import { transformShopwareSetupSfc } from '../../../build/vue-setup-transform/index.ts';
import { transformScript } from './transform-script';
import { collectTemplateComponentTags, collectTemplateIdentifiers, transformTemplate } from './transform-template';

export type ConvertInput = {
    jsSource: string;
    twigSource: string;
    componentName: string;
    vuePath: string;
    lang: 'js' | 'ts';
    templateImportRange: { start: number; end: number };
    extensionTarget?: boolean;
};

export type Outcome = 'full' | 'partial' | 'skipped' | 'already-migrated' | 'error';

export type ConvertResult = {
    outcome: Outcome;
    reasons: string[];
    sfc: string | null;
};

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

const SELF_REFERENCE_SUFFIX = '__self';
const firstLine = (error: unknown): string => (error instanceof Error ? error.message : String(error)).split('\n')[0].trim();
const stripSelf = (name: string): string =>
    name.endsWith(SELF_REFERENCE_SUFFIX) ? name.slice(0, -SELF_REFERENCE_SUFFIX.length) : name;

function setupBinding(name: string, bindings: Readonly<Record<string, unknown>>): string | null {
    const camel = camelize(name);
    const candidates = [name, camel, capitalize(camel)];
    const dot = name.indexOf('.');
    if (dot > 0) {
        const ns = name.slice(0, dot);
        const camelNs = camelize(ns);
        candidates.push(ns, camelNs, capitalize(camelNs));
    }
    return candidates.find((c) => c in bindings) ?? null;
}

async function formatSfc(sfc: string): Promise<string> {
    return format(sfc, PRETTIER_OPTIONS);
}

export function validateSfc(sfc: string, vuePath: string): string | null {
    let lowered;
    try {
        lowered = transformShopwareSetupSfc(sfc, vuePath);
    } catch (error) {
        return firstLine(error);
    }
    if (lowered === null) return 'Vue could not parse the generated SFC';

    const { descriptor, errors } = parse(lowered.code, { filename: vuePath });
    if (errors.length > 0) return firstLine(errors[0]);

    let script;
    try {
        script = compileScript(descriptor, { id: vuePath });
    } catch (error) {
        return firstLine(error);
    }

    if (descriptor.template) {
        const unbound = compileTemplate({ source: descriptor.template.content, filename: vuePath, id: vuePath });
        if (unbound.errors.length > 0) return firstLine(unbound.errors[0]);

        const bound = compileTemplate({
            source: descriptor.template.content,
            filename: vuePath,
            id: vuePath,
            compilerOptions: { bindingMetadata: script.bindings ?? {} },
        });
        if (bound.errors.length > 0) return firstLine(bound.errors[0]);
        if (!unbound.ast || !bound.ast) return 'Vue did not return a template AST for the generated SFC';

        const bindings = script.bindings ?? {};
        const imports = script.imports ?? {};
        const remainingComponents = new Set(bound.ast.components.map(stripSelf));
        for (const unresolved of unbound.ast.components) {
            const tag = stripSelf(unresolved);
            if (remainingComponents.has(tag)) continue;
            const binding = setupBinding(tag, bindings);
            if (binding === null) continue;
            const isBlockTag = tag === 'sw-block' || tag === 'sw-block-parent';
            const imported = imports[binding];
            if (imported && !imported.isFromSetup && !isBlockTag) continue;
            return `binding '${binding}' shadows a component tag the template renders`;
        }

        const remainingDirectives = new Set(bound.ast.directives);
        for (const directive of unbound.ast.directives) {
            if (remainingDirectives.has(directive)) continue;
            const binding = setupBinding(`v-${directive}`, bindings);
            if (binding === null) continue;
            const imported = imports[binding];
            if (imported && !imported.isFromSetup) continue;
            return `binding '${binding}' shadows a directive the template renders`;
        }
    }

    return null;
}

export async function convertComponent(input: ConvertInput): Promise<ConvertResult> {
    const template = transformTemplate(input.twigSource);
    if (template.template === null) return { outcome: 'skipped', reasons: template.blockers, sfc: null };

    const script = transformScript(input.jsSource, input.componentName, {
        templateImportRange: input.templateImportRange,
        templateIdentifiers: collectTemplateIdentifiers(template.template),
        templateComponentTags: collectTemplateComponentTags(template.template),
        extensionTarget: input.extensionTarget,
    });
    if (script.script === null) return { outcome: 'skipped', reasons: script.reasons, sfc: null };

    const langAttr = input.lang === 'ts' ? ' lang="ts"' : '';
    const comments = template.sfcComments?.length ? `${template.sfcComments.join('\n')}\n` : '';
    const moduleBlock = script.moduleScript
        ? `<script data-sfc-migration-module${langAttr}>\n${script.moduleScript}\n</script>\n\n`
        : '';
    const rawSfc = `${comments}${moduleBlock}<template>\n${template.template.trim()}\n</template>\n\n<script setup${langAttr}>\n${script.script}\n</script>\n`;

    let formatted: string;
    try {
        formatted = await formatSfc(rawSfc);
    } catch (error) {
        return { outcome: 'skipped', reasons: [`prettier: ${(error as Error).message}`], sfc: null };
    }

    const validationError = validateSfc(formatted, input.vuePath);
    if (validationError !== null) return { outcome: 'skipped', reasons: [`validation: ${validationError}`], sfc: null };

    const reasons = [...(template.warnings ?? []), ...script.reasons];
    return { outcome: reasons.length > 0 ? 'partial' : 'full', reasons, sfc: formatted };
}
