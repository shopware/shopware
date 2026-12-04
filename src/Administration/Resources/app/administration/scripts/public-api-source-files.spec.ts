import fs from 'node:fs';
import path from 'node:path';
import { isPublicApiSourceFile, isTemplateSourceFile, SNIPPET_FOLDERS, snippetFolderOf } from './public-api-source-files';

const SNIPPET_FINDER = path.resolve(__dirname, '../../../../Snippet/SnippetFinder.php');

describe('isTemplateSourceFile', () => {
    it.each([
        'src/module/sw-product/page/sw-product-detail/sw-product-detail.html.twig',
        'src/module/sw-product/page/sw-product-detail/sw-product-detail.vue',
    ])('accepts %s', (filePath) => {
        expect(isTemplateSourceFile(filePath)).toBe(true);
    });

    it.each([
        'src/module/sw-product/page/sw-product-detail/index.ts',
        'src/module/sw-product/page/sw-product-detail/sw-product-detail.scss',
        'src/module/sw-product/page/sw-product-detail/snippet/en-GB.json',
    ])('rejects %s, which the extension filter excludes', (filePath) => {
        expect(isTemplateSourceFile(filePath)).toBe(false);
    });

    it.each([
        'src/app/adapter/_mocks_/sw-jest-transform-fixture.vue',
        'src/app/adapter/_mocks_/sw-fixture.html.twig',
        'scripts/codemods/sfc-migration/__fixtures__/component.vue',
        'src/module/sw-product/sw-product.spec/fixture.vue',
    ])('rejects %s, which is test scaffolding', (filePath) => {
        expect(isTemplateSourceFile(filePath)).toBe(false);
    });
});

describe('snippetFolderOf', () => {
    it.each([
        ['src/app/snippet/en.json', 'src/app/snippet'],
        ['src/module/sw-product/snippet/en-GB.json', 'src/module/sw-product/snippet'],
        ['src/module/sw-product/snippet/detail/en.json', 'src/module/sw-product/snippet'],
        ['src/module/sw-product/snippet/deprecated.json', 'src/module/sw-product/snippet'],
        ['src/app/component/base/sw-error-summary/snippet/en.json', 'src/app/component/base/sw-error-summary/snippet'],
    ])('finds the folder of %s', (filePath, folder) => {
        expect(snippetFolderOf(filePath)).toBe(folder);
        expect(isPublicApiSourceFile(filePath)).toBe(true);
    });

    it.each([
        'src/module/sw-product/snippet/de.json',
        'src/module/sw-product/page/sw-product-detail/snippet/en.json',
        'src/app/component/base/snippet/en.json',
        'src/module/sw-product/snippet/sw-product.spec/en.json',
    ])('finds none for %s, which the snapshot does not read', (filePath) => {
        expect(snippetFolderOf(filePath)).toBeNull();
        expect(isPublicApiSourceFile(filePath)).toBe(false);
    });

    it('knows the same folders that the SnippetFinder loads for the Administration', () => {
        const [, block = ''] =
            /getName\(\) === 'Administration'\) \{([\s\S]*?)continue;/.exec(fs.readFileSync(SNIPPET_FINDER, 'utf-8')) ?? [];
        const folders = [...block.matchAll(/'\/Resources\/app\/administration\/([^']+)'/g)].map(([, folder]) => folder);

        expect(folders).toEqual([...SNIPPET_FOLDERS]);
    });
});
