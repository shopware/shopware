import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite';
import { specModel } from './spec-model-plugin.ts';

const projectDir = fileURLToPath(new URL('../../../../../', import.meta.url));

/*
 * Inside a container, localhost and port 5180 are not reachable from the host.
 * There the reader listens on all interfaces and on the storefront watcher's proxy port,
 * which the docker-dev setup publishes under the same number.
 */
const inContainer = existsSync('/.dockerenv');

/**
 * SPEC_READER_HOST        defaults to localhost, or 0.0.0.0 inside a container
 * SPEC_READER_PORT        defaults to 5180, or STOREFRONT_PROXY_PORT (9998) inside a container
 * SPEC_READER_SOURCE_URL  link template for test files, e.g. vscode://file/home/me/shopware/{path}:{line}
 */
export default defineConfig({
    root: fileURLToPath(new URL('.', import.meta.url)),
    plugins: [
        vue(),
        specModel(projectDir.replace(/\/$/, '')),
    ],
    server: {
        host: process.env.SPEC_READER_HOST ?? (inContainer ? '0.0.0.0' : 'localhost'),
        port: Number(process.env.SPEC_READER_PORT ?? (inContainer ? (process.env.STOREFRONT_PROXY_PORT ?? 9998) : 5180)),
        strictPort: true,
    },
    clearScreen: false,
});
