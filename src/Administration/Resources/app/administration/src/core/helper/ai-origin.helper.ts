/**
 * @sw-package discovery
 */
import type { C2pa } from '@contentauth/c2pa-web';
import { fileReader } from 'src/core/service/util.service';

/**
 * @private
 */
export type AiOrigin = 'ai_generated' | 'ai_modified';

/**
 * The AI terms of the IPTC digital source type vocabulary, which C2PA manifests and XMP metadata use.
 */
const AI_DIGITAL_SOURCE_TYPES =
    /digitalsourcetype\/(compositeWithTrainedAlgorithmicMedia|compositeSynthetic|trainedAlgorithmicMedia)/gi;

let c2pa: Promise<C2pa | null> | null = null;

/**
 * Vite emits the binary below the `/bundles/` folder of the shop, which the asset path of the Administration points to,
 * also when the assets are served from another host.
 */
function assetUrl(url: string): string {
    const bundles = '/bundles/';

    return url.startsWith(bundles) ? `${Shopware.Context.api.assetsPath}${url.slice(bundles.length)}` : url;
}

/**
 * Starts the C2PA SDK: it downloads its WebAssembly binary with the Administration's assets, compiles it and starts a worker.
 * Resolves to `null` when the SDK cannot start; the next call tries again.
 *
 * @private
 */
export function startC2pa(): Promise<C2pa | null> {
    c2pa ??= Promise.all([import('@contentauth/c2pa-web'), import('@contentauth/c2pa-web/resources/c2pa.wasm?url')])
        .then(([{ createC2pa }, { default: wasmUrl }]) => createC2pa({ wasmSrc: assetUrl(wasmUrl) }))
        .catch(() => {
            // without the SDK, images are read without C2PA, and the next call starts it again
            c2pa = null;

            return null;
        });

    return c2pa;
}

/**
 * The C2PA manifest store embedded in the image.
 * A remote manifest is not fetched, because its URL comes from the file and would make the browser request any host.
 */
async function readC2paManifestStore(file: Blob): Promise<string> {
    const [{ Reader, Context }, sdk] = await Promise.all([import('@contentauth/c2pa-web'), startC2pa()]);
    if (sdk === null) {
        return '';
    }

    const reader = await Reader.fromBlob(sdk, file.type, file, new Context({ verify: { remoteManifestFetch: false } }));
    if (reader === null) {
        return '';
    }

    try {
        return JSON.stringify(await reader.manifestStore());
    } finally {
        await reader.free();
    }
}

/**
 * The IPTC digital source type in the XMP metadata of the image.
 */
async function readXmpDigitalSourceType(file: Blob): Promise<string> {
    const [{ load }, image] = await Promise.all([import('exifreader'), fileReader.readAsArrayBuffer<ArrayBuffer>(file)]);

    return load(image, { expanded: true, includeTags: { xmp: true } }).xmp?.DigitalSourceType?.description ?? '';
}

/**
 * Detects whether an image was generated or edited with AI, from its C2PA manifest store or its XMP metadata.
 * An image is generated if any of its markings says so.
 *
 * @private
 */
export default async function detectAiOrigin(file: Blob): Promise<AiOrigin | null> {
    if (!file.type.startsWith('image/')) {
        return null;
    }

    const markings = await Promise.all([
        readC2paManifestStore(file).catch(() => {
            // a C2PA manifest that cannot be read counts as none, the detection must never fail an upload
            return '';
        }),
        readXmpDigitalSourceType(file).catch(() => {
            // XMP that cannot be read counts as none, the detection must never fail an upload
            return '';
        }),
    ]);

    const terms = Array.from(markings.join('').matchAll(AI_DIGITAL_SOURCE_TYPES), (match) => match[1].toLowerCase());
    if (terms.includes('trainedalgorithmicmedia')) {
        return 'ai_generated';
    }

    return terms.length > 0 ? 'ai_modified' : null;
}
