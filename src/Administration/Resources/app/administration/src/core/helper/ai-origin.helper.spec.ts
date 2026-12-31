/**
 * @sw-package discovery
 */
import { readFileSync } from 'fs';
import type * as FileSystem from 'fs';
import { join } from 'path';
import type * as Util from 'util';
import type * as C2paUtilities from '@contentauth/c2pa-utilities';
import type * as C2paWasm from '@contentauth/c2pa-wasm';
import type { C2pa } from '@contentauth/c2pa-web';
import detectAiOrigin from './ai-origin.helper';

/**
 * Jest has no web worker, which the C2PA SDK runs in.
 * The reader therefore uses the SDK's WebAssembly binding directly, so the manifests are still read by the SDK's code,
 * with the settings that the SDK's own `Context` serializes for it.
 */
jest.mock('@contentauth/c2pa-web', () => {
    // browsers have these, the jsdom of Jest does not
    const util = jest.requireActual<typeof Util>('util');
    Object.assign(globalThis, { TextDecoder: util.TextDecoder, TextEncoder: util.TextEncoder });

    const wasm = jest.requireActual<typeof C2paWasm>('@contentauth/c2pa-wasm');
    const fs = jest.requireActual<typeof FileSystem>('fs');
    wasm.initSync({ module: fs.readFileSync(require.resolve('@contentauth/c2pa-wasm/c2pa.wasm')) });

    return {
        createC2pa: jest.fn(() => Promise.resolve({})),
        Context: jest.requireActual<typeof C2paUtilities>('@contentauth/c2pa-utilities').Context,
        Reader: {
            fromBlob: jest.fn(async (_c2pa: unknown, format: string, blob: Blob, context: C2paUtilities.Context) => {
                const bytes = await new Promise<ArrayBuffer>((resolve) => {
                    const fileReader = new FileReader();
                    fileReader.onload = () => resolve(fileReader.result as ArrayBuffer);
                    fileReader.readAsArrayBuffer(blob);
                });

                const settings = await context.toJson();

                try {
                    const reader = await wasm.WasmReader.fromBytes(format, new Uint8Array(bytes), settings);

                    return {
                        manifestStore: () => Promise.resolve(JSON.parse(reader.json()) as unknown),
                        free: () => Promise.resolve(reader.free()),
                    };
                } catch {
                    // like the SDK: a file without a C2PA manifest has no reader
                    return null;
                }
            }),
        },
    };
});

const AI_GENERATED = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';

describe('src/core/helper/ai-origin.helper', () => {
    /** @characterization */
    it('detects nothing for an AI term outside of the C2PA manifest and the XMP', async () => {
        expect(await detectAiOrigin(new File([AI_GENERATED], 'image.jpg', { type: 'image/jpeg' }))).toBeNull();
    });

    /** @characterization */
    it('reads only images', async () => {
        expect(await detectAiOrigin(new File([AI_GENERATED], 'video.mp4', { type: 'video/mp4' }))).toBeNull();
    });

    describe('images marked with C2PA or with the IPTC digital source type in XMP', () => {
        /** @characterization */
        it.each([
            ['ai_origin_c2pa_generated.jpg', 'image/jpeg', 'ai_generated'],
            ['ai_origin_c2pa_generated.png', 'image/png', 'ai_generated'],
            ['ai_origin_c2pa_generated.webp', 'image/webp', 'ai_generated'],
            ['ai_origin_c2pa_edited.jpg', 'image/jpeg', 'ai_modified'],
            ['ai_origin_c2pa_edited.png', 'image/png', 'ai_modified'],
            ['ai_origin_c2pa_edited.webp', 'image/webp', 'ai_modified'],
            ['ai_origin_c2pa_generated_then_edited.webp', 'image/webp', 'ai_generated'],
            ['ai_origin_c2pa_resigned.webp', 'image/webp', 'ai_generated'],
            ['ai_origin_c2pa_without_ai.jpg', 'image/jpeg', null],
            ['ai_origin_adobe_firefly_google_gemini_flash.png', 'image/png', 'ai_generated'],
            ['ai_origin_google_gemini_edit.jpg', 'image/jpeg', 'ai_modified'],
            ['ai_origin_google_gemini_graswald.jpg', 'image/jpeg', 'ai_generated'],
            ['ai_origin_midjourney.png', 'image/png', 'ai_generated'],
            ['ai_origin_shopware-logo.png', 'image/png', null],
            ['ai_origin_shopware-logo.vp8x.webp', 'image/webp', null],
        ])('detects %s, a %s, as %s', async (fileName, type, aiOrigin) => {
            const file = new File(
                [new Uint8Array(readFileSync(join(__dirname, '_fixtures/ai-origin', fileName)))],
                fileName,
                { type },
            );

            expect(await detectAiOrigin(file)).toBe(aiOrigin);
        });
    });

    /** @characterization */
    it('reads the C2PA manifest store without fetching a remote manifest or resolving an identity', async () => {
        const { Reader } = await import('@contentauth/c2pa-web');
        const fileName = 'ai_origin_c2pa_generated.jpg';
        const file = new File([new Uint8Array(readFileSync(join(__dirname, '_fixtures/ai-origin', fileName)))], fileName, {
            type: 'image/jpeg',
        });

        await detectAiOrigin(file);

        // eslint-disable-next-line @typescript-eslint/unbound-method -- the mocked static method is only inspected, not called
        const context = jest.mocked(Reader.fromBlob).mock.lastCall?.[3] as C2paUtilities.Context;
        expect(JSON.parse(await context.toJson())).toMatchObject({
            verify: { remote_manifest_fetch: false },
            core: { decode_identity_assertions: false },
        });
    });

    /** @characterization */
    it('uses a setting name that the core SDK knows for not decoding identity assertions', () => {
        const { WasmContext } = jest.requireActual<typeof C2paWasm>('@contentauth/c2pa-wasm');

        // the core SDK ignores an unknown name, but checks the type of a setting it knows
        expect(() => new WasmContext(JSON.stringify({ core: { decodeIdentityAssertions: 'no' } }))).not.toThrow();
        expect(() => new WasmContext(JSON.stringify({ core: { decode_identity_assertions: 'no' } }))).toThrow();
        expect(() => new WasmContext(JSON.stringify({ core: { decode_identity_assertions: false } }))).not.toThrow();
    });

    /** @characterization */
    it('still reads the XMP when the C2PA SDK cannot start', async () => {
        await jest.isolateModulesAsync(async () => {
            const { default: detect } = await import('./ai-origin.helper');
            const { createC2pa } = await import('@contentauth/c2pa-web');
            jest.mocked(createC2pa).mockRejectedValueOnce(new Error('WebAssembly is not supported'));
            const fileName = 'ai_origin_midjourney.png';
            const file = new File(
                [new Uint8Array(readFileSync(join(__dirname, '_fixtures/ai-origin', fileName)))],
                fileName,
                {
                    type: 'image/png',
                },
            );

            expect(await detect(file)).toBe('ai_generated');
        });
    });

    /** @characterization */
    it('resolves to null when the C2PA SDK cannot start, and starts it again with the next call', async () => {
        await jest.isolateModulesAsync(async () => {
            const { startC2pa } = await import('./ai-origin.helper');
            const { createC2pa } = await import('@contentauth/c2pa-web');
            jest.mocked(createC2pa).mockClear().mockRejectedValueOnce(new Error('WebAssembly is not supported'));

            expect(await startC2pa()).toBeNull();
            expect(await startC2pa()).toEqual({});
            expect(createC2pa).toHaveBeenCalledTimes(2);
        });
    });

    /** @characterization */
    it('reads the image without C2PA when the C2PA SDK has not started in time, and uses the SDK once it has', async () => {
        jest.useFakeTimers();

        try {
            await jest.isolateModulesAsync(async () => {
                const { default: detect } = await import('./ai-origin.helper');
                const { createC2pa } = await import('@contentauth/c2pa-web');
                let started: (sdk: C2pa) => void = () => {};
                jest.mocked(createC2pa)
                    .mockClear()
                    .mockReturnValueOnce(
                        new Promise((resolve) => {
                            started = resolve;
                        }),
                    );
                const fileName = 'ai_origin_c2pa_generated.jpg';
                const file = new File(
                    [new Uint8Array(readFileSync(join(__dirname, '_fixtures/ai-origin', fileName)))],
                    fileName,
                    {
                        type: 'image/jpeg',
                    },
                );

                const waiting = detect(file);
                await jest.advanceTimersByTimeAsync(10_000);

                expect(await waiting).toBeNull();

                started({} as C2pa);
                jest.useRealTimers();

                expect(await detect(file)).toBe('ai_generated');
                expect(createC2pa).toHaveBeenCalledTimes(1);
            });
        } finally {
            jest.useRealTimers();
        }
    });

    /** @characterization */
    it('loads the WebAssembly binary of the C2PA SDK from the asset path of the Administration', async () => {
        Shopware.Context.api.assetsPath = 'https://assets.example.com/shop/bundles/';

        // a fresh module, because the SDK is started only once
        await jest.isolateModulesAsync(async () => {
            const { startC2pa } = await import('./ai-origin.helper');
            const { createC2pa } = await import('@contentauth/c2pa-web');

            await startC2pa();

            expect(createC2pa).toHaveBeenCalledWith({
                wasmSrc: 'https://assets.example.com/shop/bundles/administration/administration/assets/c2pa_bg-hash.wasm',
            });
        });
    });
});
