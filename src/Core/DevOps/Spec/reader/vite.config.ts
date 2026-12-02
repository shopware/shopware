import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vite';
import { specModel } from './spec-model-plugin.ts';

const projectDir = fileURLToPath(new URL('../../../../../', import.meta.url));

/**
 * SPEC_READER_HOST        defaults to localhost; use 0.0.0.0 inside a container
 * SPEC_READER_PORT        defaults to 5180
 * SPEC_READER_SOURCE_URL  link template for test files, e.g. vscode://file/home/me/shopware/{path}:{line}
 */
export default defineConfig({
    root: fileURLToPath(new URL('.', import.meta.url)),
    plugins: [
        vue(),
        specModel(projectDir.replace(/\/$/, '')),
    ],
    server: {
        host: process.env.SPEC_READER_HOST ?? 'localhost',
        port: Number(process.env.SPEC_READER_PORT ?? 5180),
        strictPort: true,
    },
    clearScreen: false,
});
