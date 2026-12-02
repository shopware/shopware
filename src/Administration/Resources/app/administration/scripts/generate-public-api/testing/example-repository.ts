/**
 * @sw-package framework
 *
 * A small git repository with one card component and a feature registry, for the specs that check commits.
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { FEATURE_REGISTRY_IN_REPOSITORY } from '../../feature-flags';
import { repositoryOf } from '../source/git-source-tree';
import { featureRegistryYaml } from './feature-registry';
import type { GitRepository } from '../source/git-source-tree';

/** @private */
export const ADMINISTRATION = 'src/Administration/Resources/app/administration';

/** @private */
export const CARD = 'src/module/sw-example/component/sw-example-card';

/** @private */
export const WITH_TITLE = '{% block sw_example_card %}{% block sw_example_card_title %}{% endblock %}{% endblock %}';

/** @private */
export const WITHOUT_TITLE = '{% block sw_example_card %}{% endblock %}';

/**
 * @private
 *
 * `feature.yaml` with `next` as the next major: every version flag before it is on by default.
 */
export function featureRegistry(released: readonly string[], next: string): Record<string, string> {
    return {
        [FEATURE_REGISTRY_IN_REPOSITORY]: featureRegistryYaml([
            ...released.map((name) => ({ name, default: true })),
            { name: next },
        ]),
    };
}

/**
 * @private
 *
 * The path of a file of the card in the repository.
 */
export function cardFile(name: string): string {
    return `${ADMINISTRATION}/${CARD}/${name}`;
}

/** @private */
export function cardTemplate(content: string): Record<string, string> {
    return { [cardFile('sw-example-card.html.twig')]: content };
}

/** @private */
export interface ExampleRepository {
    root: string;
    repository: GitRepository;
    git(...args: string[]): string;
    /** Commits the files, given by their path in the repository, and returns the hash of the commit. */
    commit(subject: string, files: Record<string, string>): string;
    remove(): void;
}

/**
 * @private
 *
 * The first commit registers the card with a title block, and `v6.8.0.0` is the next major.
 */
export function createExampleRepository(): ExampleRepository {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'public-api-example-repository-'));
    const git = (...args: string[]): string =>
        execFileSync(
            'git',
            [
                '-C',
                root,
                '-c',
                'user.name=Test',
                '-c',
                'user.email=test@example.com',
                ...args,
            ],
            { encoding: 'utf8' },
        ).trim();
    const commit = (subject: string, files: Record<string, string>): string => {
        Object.entries(files).forEach(([file, content]) => {
            fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
            fs.writeFileSync(path.join(root, file), content);
        });
        git('add', '--all');
        git('commit', '--quiet', '--message', subject);

        return git('rev-parse', 'HEAD');
    };

    git('init', '--quiet');
    commit('chore: add the card', {
        [`${ADMINISTRATION}/src/module/sw-example/index.js`]:
            "Shopware.Component.register('sw-example-card', () => import('./component/sw-example-card'));",
        [`${ADMINISTRATION}/${CARD}/index.js`]:
            "import template from './sw-example-card.html.twig';\n\nexport default { template };",
        ...cardTemplate(WITH_TITLE),
        ...featureRegistry(['v6.7.0.0'], 'v6.8.0.0'),
    });

    return {
        root,
        repository: repositoryOf(path.join(root, ADMINISTRATION)),
        git,
        commit,
        remove: () => fs.rmSync(root, { recursive: true, force: true }),
    };
}
