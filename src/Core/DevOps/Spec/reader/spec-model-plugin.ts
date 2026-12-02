import { relative, sep } from 'node:path';
import type { Plugin } from 'vite';
import { check } from '../core/check.ts';
import { defaultOptions } from '../core/config.ts';
import type { Report } from '../core/model.ts';
import { SPECS_CHANGED_EVENT, type SpecsChangedEvent } from './events.ts';

export interface ReaderPayload {
    report: Report;
    /** Link template for files in the repository, with `{path}` and `{line}` placeholders */
    sourceUrlTemplate: string;
    generatedAt: string;
}

const DEFAULT_SOURCE_URL = 'https://github.com/shopware/shopware/blob/trunk/{path}#L{line}';

/**
 * Serves the spec model at `/api/model` and tells the browser when a file under `specs/` changes,
 * so the reader updates while someone edits a spec.
 *
 * `/api/model?rescan` also rescans the tests, which are not watched.
 */
export function specModel(projectDir: string): Plugin {
    const options = defaultOptions(projectDir);
    const sourceUrlTemplate = process.env.SPEC_READER_SOURCE_URL ?? DEFAULT_SOURCE_URL;
    let payload: ReaderPayload | null = null;

    return {
        name: 'shopware-spec-model',
        configureServer(server) {
            server.watcher.add(options.specDir);

            const invalidate = (file: string): void => {
                if (!file.startsWith(options.specDir + sep)) {
                    return;
                }

                payload = null;
                const data: SpecsChangedEvent = { file: relative(projectDir, file).split(sep).join('/') };
                server.ws.send({ type: 'custom', event: SPECS_CHANGED_EVENT, data });
            };

            server.watcher.on('add', invalidate);
            server.watcher.on('change', invalidate);
            server.watcher.on('unlink', invalidate);

            server.middlewares.use('/api/model', (request, response) => {
                if (request.url?.includes('rescan')) {
                    payload = null;
                }

                try {
                    payload ??= { report: check(options), sourceUrlTemplate, generatedAt: new Date().toISOString() };
                    response.setHeader('Content-Type', 'application/json');
                    response.end(JSON.stringify(payload));
                } catch (error) {
                    response.statusCode = 500;
                    response.setHeader('Content-Type', 'text/plain');
                    response.end((error as Error).stack ?? String(error));
                }
            });
        },
    };
}
