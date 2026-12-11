import type { ContentSystemElementTypeProperty } from 'src/core/service/api/content-system-element-type.api.service';
import { isPropertyVisible } from '../element-settings.util';
import { stringProperty } from './fixtures';

describe('element settings field visibility', () => {
    it.each([
        { condition: { field: 'mode', equals: 'explicit' }, values: { mode: 'explicit' }, visible: true },
        { condition: { field: 'mode', equals: 'explicit' }, values: { mode: 'auto-fit' }, visible: false },
        { condition: { field: 'mode', notEquals: 'explicit' }, values: { mode: 'auto-fit' }, visible: true },
        { condition: { field: 'mode', notEquals: 'explicit' }, values: { mode: 'explicit' }, visible: false },
        { condition: { field: 'mode', in: ['auto-fit', 'auto-fill'] }, values: { mode: 'auto-fill' }, visible: true },
        { condition: { field: 'mode', in: ['auto-fit', 'auto-fill'] }, values: { mode: 'explicit' }, visible: false },
        { condition: { field: 'mode', notIn: ['explicit', 'max-content'] }, values: { mode: 'auto-fit' }, visible: true },
        { condition: { field: 'mode', notIn: ['explicit', 'max-content'] }, values: { mode: 'explicit' }, visible: false },
        { condition: { field: 'headline', isEmpty: true }, values: { headline: '' }, visible: true },
        { condition: { field: 'headline', isEmpty: true }, values: { headline: 'Shopware' }, visible: false },
        { condition: { field: 'headline', isNotEmpty: true }, values: { headline: 'Shopware' }, visible: true },
        { condition: { field: 'headline', isNotEmpty: true }, values: { headline: '' }, visible: false },
    ])('evaluates visibleWhen $condition against $values as visible: $visible', ({ condition, values, visible }) => {
        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: { visibleWhen: condition },
                },
                values,
            ),
        ).toBe(visible);
    });

    it('applies AND semantics when visibleWhen is an array', () => {
        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: [
                            {
                                field: 'mode',
                                equals: 'explicit',
                            },
                            {
                                field: 'headline',
                                isNotEmpty: true,
                            },
                        ],
                    },
                },
                {
                    mode: 'explicit',
                    headline: 'Visible',
                },
            ),
        ).toBe(true);

        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: [
                            {
                                field: 'mode',
                                equals: 'explicit',
                            },
                            {
                                field: 'headline',
                                isNotEmpty: true,
                            },
                        ],
                    },
                },
                {
                    mode: 'explicit',
                    headline: '',
                },
            ),
        ).toBe(false);
    });

    it('is fail-safe for malformed visibleWhen conditions', () => {
        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: {
                            field: 'mode',
                            unknownOperator: 'explicit',
                        },
                    },
                } as ContentSystemElementTypeProperty,
                { mode: 'auto-fit' },
            ),
        ).toBe(true);

        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: {
                            field: 'mode',
                            equals: 'explicit',
                            in: ['explicit'],
                        },
                    },
                },
                { mode: 'auto-fit' },
            ),
        ).toBe(true);
    });

    it('handles missing fields without crashing', () => {
        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: {
                            field: 'missingField',
                            equals: 'explicit',
                        },
                    },
                },
                { mode: 'explicit' },
            ),
        ).toBe(false);

        expect(
            isPropertyVisible(
                {
                    ...stringProperty,
                    adminUI: {
                        visibleWhen: {
                            field: 'missingField',
                            isEmpty: true,
                        },
                    },
                },
                { mode: 'explicit' },
            ),
        ).toBe(true);
    });
});
