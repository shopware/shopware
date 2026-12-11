import type { Report, Spec, SpecStatus } from '../../core/model.ts';
import { isBinding, rulesWithoutExample, uncoveredExamples } from '../../core/model.ts';

export function coverage(report: Report, spec: Spec): { verified: number; total: number } {
    const total = spec.examples.length;

    return { verified: total - uncoveredExamples(report, spec).length, total };
}

export function specsIn(report: Report, domain: string, area: string): Spec[] {
    return report.specs.filter((spec) => spec.domain === domain && spec.area === area);
}

/** Everything the gaps page lists */
export function gapCount(report: Report): number {
    const binding = report.specs.filter((spec) => isBinding(spec.status));

    return (
        report.errors.length +
        binding.reduce((sum, spec) => sum + rulesWithoutExample(spec).length + uncoveredExamples(report, spec).length, 0) +
        report.specs.reduce((sum, spec) => sum + spec.openQuestions.length, 0)
    );
}

/** The variants of Meteor's badge and status dot that the reader uses */
export type BadgeVariant = 'neutral' | 'info' | 'attention' | 'critical' | 'positive';

export const STATUS_VARIANTS: Record<SpecStatus, BadgeVariant> = {
    exploring: 'info',
    agreed: 'attention',
    implemented: 'positive',
    retired: 'neutral',
};

export function coverageVariant(spec: Spec, verified: number, total: number): BadgeVariant {
    if (total > 0 && verified === total) {
        return 'positive';
    }

    return isBinding(spec.status) ? 'attention' : 'neutral';
}

/** Turns a directory name such as `experience-studio` into `Experience Studio` */
export function displayName(name: string): string {
    return name
        .split('-')
        .filter((word) => word !== '')
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}
