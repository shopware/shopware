import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { getInlineMappingTokenLabel } from '../element-mapping.util';

describe('getInlineMappingTokenLabel', () => {
    const catalogues = {
        root: [{ path: 'category.name', label: 'mapping.categoryName' } as ContentSystemMappingCandidate],
        item: [{ path: 'product.name', label: 'mapping.productName' } as ContentSystemMappingCandidate],
    };
    const labels: Record<string, string> = {
        'mapping.categoryName': 'Category name',
        'mapping.productName': 'Product name',
    };
    const exists = (key: string) => key in labels;
    const translate = (key: string, values?: Record<string, unknown>) =>
        key === 'sw-experience-studio.detail.elementSettings.mapping.itemLabel'
            ? `Item: ${String(values?.label)}`
            : (labels[key] ?? key);

    it('names a root token from the root catalogue', () => {
        expect(getInlineMappingTokenLabel({ path: 'category.name', scope: 'root' }, catalogues, exists, translate)).toBe(
            'Category name',
        );
    });

    it('names an item token from the item catalogue and marks it as reading the current item', () => {
        expect(getInlineMappingTokenLabel({ path: 'product.name', scope: 'item' }, catalogues, exists, translate)).toBe(
            'Item: Product name',
        );
        expect(getInlineMappingTokenLabel({ path: 'category.name', scope: 'item' }, catalogues, exists, translate)).toBe(
            'Item: category.name',
        );
    });
});
