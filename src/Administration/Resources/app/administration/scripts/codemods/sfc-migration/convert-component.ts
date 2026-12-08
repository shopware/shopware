/**
 * @sw-package framework
 */

/**
 * The per-component pipeline: twig template + Options API script in, validated setup SFC out.
 * transform template → transform script → assemble → prettier → validate. The fixture snapshots and the CLI
 * both go through this function, so what the tests pin is what the CLI writes.
 */

import { collectTemplateComponentTags, collectTemplateIdentifiers } from './template-ast';
import { transformScript, type ScriptResult } from './transform-script';
import { transformTemplate } from './transform-template';
import { formatSfc, validateSfc } from './validate';

type ConvertInput = {
    jsSource: string;
    twigSource: string;
    componentName: string;
    vuePath: string;
    lang: 'js' | 'ts';
    templateImportRange: { start: number; end: number };
    /** The component belongs to an extension rather than the Administration itself. */
    extensionTarget?: boolean;
};

/** The one status vocabulary: three the conversion produces, two only the batch runner can. */
type Outcome = 'full' | 'partial' | 'skipped' | 'already-migrated' | 'error';

type ConvertResult = {
    outcome: Outcome;
    reasons: string[];
    sfc: string | null;
};

/** The unformatted SFC: root Twig comments, the module prelude, `<template>` and `<script setup>`. */
function assembleSfc(markup: string, sfcComments: string[], script: ScriptResult, lang: 'js' | 'ts'): string {
    const langAttribute = lang === 'ts' ? ' lang="ts"' : '';
    const commentBlock = sfcComments.length > 0 ? `${sfcComments.join('\n')}\n` : '';
    const moduleBlock = script.moduleScript
        ? `<script data-sfc-migration-module${langAttribute}>\n${script.moduleScript}\n</script>\n\n`
        : '';

    return `${commentBlock}${moduleBlock}<template>\n${markup.trim()}\n</template>\n\n<script setup${langAttribute}>\n${script.script}\n</script>\n`;
}

async function convertComponent(input: ConvertInput): Promise<ConvertResult> {
    const template = transformTemplate(input.twigSource);

    if (template.template === null) {
        return { outcome: 'skipped', reasons: template.blockers, sfc: null };
    }

    // The template goes first: a member only the markup reads still has to become a binding.
    const script = transformScript(input.jsSource, input.componentName, {
        templateImportRange: input.templateImportRange,
        templateIdentifiers: collectTemplateIdentifiers(template.template),
        templateComponentTags: collectTemplateComponentTags(template.template),
        extensionTarget: input.extensionTarget,
    });

    if (script.script === null) {
        return { outcome: 'skipped', reasons: script.reasons, sfc: null };
    }

    const rawSfc = assembleSfc(template.template, template.sfcComments ?? [], script, input.lang);
    let formatted: string;

    try {
        formatted = await formatSfc(rawSfc);
    } catch (error) {
        return { outcome: 'skipped', reasons: [`prettier: ${(error as Error).message}`], sfc: null };
    }

    const validationError = validateSfc(formatted, input.vuePath);

    if (validationError !== null) {
        return { outcome: 'skipped', reasons: [`validation: ${validationError}`], sfc: null };
    }

    const reasons = [...(template.warnings ?? []), ...script.reasons];

    return {
        outcome: reasons.length > 0 ? 'partial' : 'full',
        reasons,
        sfc: formatted,
    };
}

export { convertComponent, type ConvertInput, type ConvertResult, type Outcome };
