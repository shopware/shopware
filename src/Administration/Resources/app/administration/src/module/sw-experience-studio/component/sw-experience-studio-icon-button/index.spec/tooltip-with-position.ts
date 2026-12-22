import type { Directive } from 'vue';

type TooltipConfig = { message?: string; position?: string };

function show(element: HTMLElement, { value }: { value: TooltipConfig }): void {
    element.setAttribute('tooltip-mock-message', value.message ?? '');
    element.setAttribute('tooltip-mock-position', value.position ?? '');
}

/**
 * Stands in for the tooltip of the Administration in a test, as the stand-in of the test setup does. This one also
 * tells on which side of its element the tooltip opens, in the attribute `tooltip-mock-position`.
 *
 * @private
 * @sw-package discovery
 */
export const tooltipWithPosition: Directive<HTMLElement, TooltipConfig> = {
    beforeMount: show,
    updated: show,
};
