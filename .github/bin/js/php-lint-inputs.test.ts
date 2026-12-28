import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changedLintInputs, detectPhpLintSkip, isLintInput, isPhpstanInput, type ChangedFile } from './php-lint-inputs.ts';

const ADMIN_FILE = 'src/Administration/Resources/app/administration/src/app/main.ts';

const run = async (
    files: ChangedFile[] | Error | undefined,
    {
        eventName = 'pull_request',
        changedFiles = Array.isArray(files) ? files.length : 1,
        mergeGroup = { base_sha: 'base', head_sha: 'head' } as { base_sha: string; head_sha: string } | null,
    } = {},
) => {
    const outputs: Record<string, string> = {};
    const messages: string[] = [];
    const compared: string[] = [];
    let requested = 0;

    await detectPhpLintSkip({
        github: {
            paginate: async () => {
                requested++;
                if (files instanceof Error) {
                    throw files;
                }

                return files ?? [];
            },
            rest: {
                pulls: { listFiles: {} },
                repos: {
                    compareCommitsWithBasehead: async ({ basehead }) => {
                        compared.push(basehead);
                        if (files instanceof Error) {
                            throw files;
                        }

                        return { data: { files } };
                    },
                },
            },
        },
        core: {
            setOutput: (name, value) => {
                outputs[name] = value;
            },
            info: (message) => messages.push(message),
            warning: (message) => messages.push(message),
        },
        context: {
            eventName,
            repo: { owner: 'shopware', repo: 'shopware' },
            payload: {
                pull_request: eventName === 'pull_request' ? { number: 1, changed_files: changedFiles } : undefined,
                merge_group: eventName === 'merge_group' ? (mergeGroup ?? undefined) : undefined,
            },
        },
    });

    return { skip: outputs.skip_lint, skipPhpstan: outputs.skip_phpstan, messages, requested, compared };
};

for (const path of [
    'src/Core/Framework/Uuid/Uuid.php',
    '.php-cs-fixer.dist.php',
    'composer.json',
    'src/Core/composer.json',
    'src/Storefront/Resources/snippet/storefront.en.json',
    'src/Administration/Resources/app/administration/src/module/sw-product/snippet/de.json',
    'snippet-validation.json',
    '.github/workflows/php.yml',
    '.github/bin/js/php-lint-inputs.ts',
]) {
    test(`isLintInput accepts ${path}`, () => {
        assert.equal(isLintInput(path), true);
    });
}

for (const path of [
    ADMIN_FILE,
    'src/Storefront/Resources/views/storefront/base.html.twig',
    'src/Administration/Resources/app/administration/package.json',
    'tests/acceptance/tests/Snippets.spec.ts',
    'RELEASE_INFO-6.7.md',
    '.github/workflows/admin.yml',
    'docs/php.md',
]) {
    test(`isLintInput rejects ${path}`, () => {
        assert.equal(isLintInput(path), false);
    });
}

test('changedLintInputs counts the previous name of a renamed file', () => {
    assert.deepEqual(changedLintInputs([{ filename: 'src/Foo.txt', previous_filename: 'src/Foo.php' }]), [
        'src/Foo.php',
    ]);
});

test('the lint is skipped when no changed file is a lint input', async () => {
    const result = await run([{ filename: ADMIN_FILE }, { filename: 'RELEASE_INFO-6.7.md' }]);

    assert.equal(result.skip, 'true');
});

test('the lint runs when one changed file is a lint input', async () => {
    const result = await run([{ filename: ADMIN_FILE }, { filename: 'src/Core/Defaults.php' }]);

    assert.equal(result.skip, 'false');
    assert.match(result.messages[0], /src\/Core\/Defaults\.php/);
});

test('the lint runs for other events without listing files', async () => {
    const result = await run([{ filename: ADMIN_FILE }], { eventName: 'workflow_dispatch' });

    assert.equal(result.skip, 'false');
    assert.equal(result.requested, 0);
    assert.deepEqual(result.compared, []);
});

test('a merge group is compared with its base and skipped when no changed file is a lint input', async () => {
    const result = await run([{ filename: ADMIN_FILE }], { eventName: 'merge_group' });

    assert.equal(result.skip, 'true');
    assert.deepEqual(result.compared, ['base...head']);
    assert.equal(result.requested, 0);
});

test('a merge group runs the lint when one changed file is a lint input', async () => {
    const result = await run([{ filename: ADMIN_FILE }, { filename: 'src/Core/Defaults.php' }], {
        eventName: 'merge_group',
    });

    assert.equal(result.skip, 'false');
    assert.match(result.messages[0], /src\/Core\/Defaults\.php/);
});

test('a merge group runs the lint when the event carries no commits', async () => {
    const result = await run([{ filename: ADMIN_FILE }], { eventName: 'merge_group', mergeGroup: null });

    assert.equal(result.skip, 'false');
    assert.deepEqual(result.compared, []);
});

for (const [name, files] of [
    ['no file list', undefined],
    ['an empty file list', []],
    ['a file list at the limit of the compare API', Array.from({ length: 300 }, () => ({ filename: ADMIN_FILE }))],
] as const) {
    test(`a merge group runs the lint for ${name}`, async () => {
        assert.equal((await run(files === undefined ? undefined : [...files], { eventName: 'merge_group' })).skip, 'false');
    });
}

test('a merge group is skipped just below the limit of the compare API', async () => {
    const files = Array.from({ length: 299 }, () => ({ filename: ADMIN_FILE }));

    assert.equal((await run(files, { eventName: 'merge_group' })).skip, 'true');
});

test('a merge group runs the lint when the comparison fails', async () => {
    const result = await run(new Error('API down'), { eventName: 'merge_group' });

    assert.equal(result.skip, 'false');
    assert.match(result.messages[0], /API down/);
});

test('the lint runs when the pull request reports no changed file', async () => {
    assert.equal((await run([], { changedFiles: 0 })).skip, 'false');
});

test('the lint runs when the file list would be truncated', async () => {
    const result = await run([{ filename: ADMIN_FILE }], { changedFiles: 3000 });

    assert.equal(result.skip, 'false');
    assert.equal(result.requested, 0);
});

test('the lint runs when the listed files do not match the reported count', async () => {
    assert.equal((await run([{ filename: ADMIN_FILE }], { changedFiles: 2 })).skip, 'false');
});

test('the lint runs when the file list cannot be fetched', async () => {
    const result = await run(new Error('API down'));

    assert.equal(result.skip, 'false');
    assert.match(result.messages[0], /API down/);
});

for (const path of [
    'src/Core/Framework/Uuid/Uuid.php',
    'src/Administration/Resources/app/administration/build.php',
    'src/Core/Framework/DependencyInjection/services.xml',
    'src/Core/Framework/Resources/config/packages/feature.yaml',
    'phpstan.neon.dist',
    'phpunit.xml.dist',
    'composer.json',
    '.github/workflows/php.yml',
    '.github/bin/js/php-lint-inputs.ts',
    '.github/bin/generate-phpunit-matrix.php',
]) {
    test(`isPhpstanInput accepts ${path}`, () => {
        assert.equal(isPhpstanInput(path), true);
    });
}

for (const path of [
    ADMIN_FILE,
    'src/Administration/Resources/app/administration/src/module/sw-product/snippet/de.json',
    'src/Storefront/Resources/app/storefront/src/main.js',
    'src/Storefront/Resources/views/storefront/base.html.twig',
    'src/Storefront/Resources/snippet/storefront.en.json',
    'tests/acceptance/tests/Snippets.spec.ts',
    'RELEASE_INFO-6.7.md',
    'src/Core/Framework/README.md',
    '.github/workflows/admin.yml',
]) {
    test(`isPhpstanInput rejects ${path}`, () => {
        assert.equal(isPhpstanInput(path), false);
    });
}

test('PHPStan is skipped for a pull request that changes nothing it reads', async () => {
    const result = await run([{ filename: ADMIN_FILE }, { filename: 'RELEASE_INFO-6.7.md' }]);

    assert.equal(result.skipPhpstan, 'true');
});

test('PHPStan runs for a pull request that changes a file it may read', async () => {
    const result = await run([
        { filename: ADMIN_FILE },
        { filename: 'src/Core/Framework/DependencyInjection/services.xml' },
    ]);

    assert.equal(result.skip, 'true');
    assert.equal(result.skipPhpstan, 'false');
});

test('PHPStan runs when a file it may read was renamed away', async () => {
    const result = await run([{ filename: 'docs/Uuid.md', previous_filename: 'src/Core/Framework/Uuid/Uuid.php' }]);

    assert.equal(result.skipPhpstan, 'false');
});

test('PHPStan always runs in the merge queue', async () => {
    const result = await run([{ filename: ADMIN_FILE }], { eventName: 'merge_group' });

    assert.equal(result.skip, 'true');
    assert.equal(result.skipPhpstan, 'false');
});

const untrustedFileLists: [string, ChangedFile[] | Error, Parameters<typeof run>[1]][] = [
    ['another event', [{ filename: ADMIN_FILE }], { eventName: 'workflow_dispatch' }],
    ['a pull request that reports no changed file', [], { changedFiles: 0 }],
    ['a file list that would be truncated', [{ filename: ADMIN_FILE }], { changedFiles: 3000 }],
    ['listed files that do not match the reported count', [{ filename: ADMIN_FILE }], { changedFiles: 2 }],
    ['a file list that cannot be fetched', new Error('API down'), {}],
];

for (const [name, files, options] of untrustedFileLists) {
    test(`PHPStan runs for ${name}`, async () => {
        assert.equal((await run(files, options)).skipPhpstan, 'false');
    });
}
