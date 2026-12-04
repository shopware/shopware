---
title: Mark AI-generated and AI-modified media
date: 2026-12-03
area: administration
tags: [media, ai, provenance, c2pa, iptc, eu-ai-act, adr]
---

## Context

From 2 August 2026, Article 50 of the EU AI Act requires that AI-generated and AI-manipulated content stays recognisable as such.
Article 50(2) obliges the providers of generative AI systems to mark their output in a machine-readable way.
Article 50(4) obliges deployers to disclose deepfakes visibly.
A shop is a deployer, not a provider, also when it creates thumbnails of an image.
The Commission's Code of Practice on transparency of AI-generated content (final version of 10 June 2026) asks providers for signed metadata and an invisible watermark.
It names no metadata standard and asks nothing machine-readable of deployers.

Merchants still need to know which of their images are AI-generated, to label them and to meet platform rules.
Google Merchant Center, for example, requires the IPTC digital source type in AI-generated product images.

The issue is [#23472](https://github.com/shopware/shopware/issues/23472).
Refinement decided:
- We support only the two labels that the metadata standards know: "AI-generated" and "partly AI-generated".
- We do not build a mapping table between signals and custom statuses.

A first approach detected the AI origin on the server while it stored the file ([#23642](https://github.com/shopware/shopware/pull/23642)).
Its review raised these points, which this decision follows:
- The server should treat media files as blobs, and presigned uploads should not pass the file through Shopware again.
- The uploader knows the file best: the Administration can check it in the browser, and API uploaders set the value themselves.
- Signals from tool internals (generation parameters, tool names) change with every tool release and need constant maintenance.
  Only stable, agreed standards should be read.
- Detection is best effort, so the merchant must be able to correct the value.

### How providers mark images

There is no single format.
Providers use four mechanisms, often more than one at a time.

1. **C2PA Content Credentials.**
   A signed manifest store embedded in the file: JPEG APP11 segments, the PNG `caBX` chunk, the WebP `C2PA` chunk.
   Adobe apps can also publish the manifest store to Adobe's Content Credentials cloud instead of embedding it.
   Photoshop recommends this option on export.
   The file then carries only the URL of the store in the XMP property `dcterms:provenance`.
   The `c2pa.actions` assertion lists what happened to the image, and each action can carry an IPTC digital source type.
2. **IPTC Digital Source Type in XMP.**
   The property `Iptc4xmpExt:DigitalSourceType` holds a term from the IPTC vocabulary.
   It is not signed.
   It exists only in XMP; there is no IIM dataset and no EXIF tag for it.
3. **Tool-specific text.**
   Stable Diffusion front ends write their generation parameters into PNG text chunks or the EXIF user comment.
   Some tools name themselves in EXIF `Software` or `Make`.
   None of this is standardised.
4. **Invisible watermarks** in the pixels: SynthID, TrustMark, Digimarc and others.
   Only their vendors can detect them.

Both standards use the IPTC vocabulary for the two labels:

| IPTC term | IPTC label | Our label |
|---|---|---|
| `trainedAlgorithmicMedia` | Created using Generative AI | AI-generated |
| `compositeWithTrainedAlgorithmicMedia` | Edited using Generative AI | AI-modified |
| `compositeSynthetic` | Composite including generative AI elements | AI-modified |
| `algorithmicMedia` | Created by an algorithm without training data | none |
| `digitalCapture`, `computationalCapture`, `algorithmicallyEnhanced`, … | not generative AI | none |

The term URIs start with `http://cv.iptc.org/newscodes/digitalsourcetype/`.

| Provider / tool | Mechanism |
|---|---|
| OpenAI, Google Gemini and Imagen, Adobe Firefly and Photoshop, Microsoft Designer and Copilot, Black Forest Labs FLUX, Amazon, Runway, Samsung | C2PA, partly also IPTC XMP |
| Google Photos Magic Editor, Pixel Studio, Meta AI, Midjourney | IPTC XMP |
| AUTOMATIC1111, ComfyUI, NovelAI, Fooocus, InvokeAI, Ideogram | tool-specific text |
| Self-hosted open-weight models | nothing |

In a sample of 1,777 real images, 376 carried an AI signal.
309 of them carried it in C2PA or IPTC XMP, and 67 only in tool-specific text.

## Decision

### Field

The `media` entity gets a nullable enum field `aiOrigin` (`ai_origin`, `VARCHAR(16)`), backed by `MediaAiOrigin`:

- `ai_generated`: the whole image was created by generative AI (`trainedAlgorithmicMedia`).
- `ai_modified`: an existing image was edited with generative AI, or AI elements were combined with other content (`compositeWithTrainedAlgorithmicMedia`, `compositeSynthetic`).
- `null`: no AI origin is known.
  It does not mean "made by a human" and must never be shown as such.

The field is `ApiAware` and writable.
Thumbnails take the value from their media at runtime.

### The uploader sets the value

The server never reads the file to find the AI origin.
Both upload endpoints accept the value with the file:

- `POST /api/_action/media/{mediaId}/upload` takes an optional query parameter `aiOrigin`.
- `POST /api/_action/media/{mediaId}/finalize-upload` takes an optional property `aiOrigin` in its body.

An unknown value is rejected.
Integrations that upload through the API set the value themselves, or update the field later.

### The Administration detects it in the browser

Before an image is uploaded, the Administration reads its markings in the browser and sends the result with the upload:

- **C2PA**, embedded or in Adobe's cloud, is read with `@contentauth/c2pa-web`, the official SDK of the Content Authenticity Initiative (MIT).
  It reads ingredients and fetches cloud manifests itself; Adobe allows that request from any origin.
  Its WebAssembly binary (9.3 MB, 3.3 MB compressed) is built into the Administration's own assets and loaded from its asset path, so asset hosts and subdirectory installations work without a CDN.
  The Administration starts the SDK in the background after the login, so the first upload does not wait for the download.
  One instance of the SDK serves all uploads.
- **IPTC XMP** is read with `ExifReader` (MPL-2.0), which reads XMP from JPEG, PNG and WebP and has no dependencies.
  It is loaded with a dynamic import as well.
  `exifr`, the other widely used metadata reader, cannot read WebP files and has had no release since 2021.

Generated wins over modified, when both occur.
Only these two standards are read.
Tool-specific text is not, following the review of the first approach.

A failing detection never stops an upload; the value then stays `null`.

### No signature validation

The C2PA signature is not checked against the C2PA trust list.
The label serves disclosure, not trust.
The only way to abuse a missing validation is to make one's own image look AI-generated.

## Consequences

- Images uploaded in the Administration straight from a generator are labelled automatically when the provider marks them with C2PA or IPTC XMP.
- Images from tools that only write their own metadata, such as Stable Diffusion front ends or Ideogram, are not detected and have to be labelled through the API.
- Detection is best effort.
  Screenshots, re-encoding, metadata stripping and self-hosted generators leave no signal.
- Uploads through the API, from a URL, through import/export or through apps are labelled only when the uploader sends the value.
- Existing media keep `null` until the value is set through the API.
- The server reads no files for this feature, so presigned uploads stay direct-to-storage.
- The Administration has two new dependencies: `@contentauth/c2pa-web` and `ExifReader`.
  Every logged-in user downloads the WebAssembly binary of the C2PA SDK once in the background, 3.3 MB when the web server compresses it; the browser caches it afterwards.
- The detection is tested with neutral 8 × 8 pixel images: C2PA manifests built and signed with the SDK itself, with a test certificate, and the XMP of the providers.
  Jest has no web worker, so the tests read the manifests with the SDK's WebAssembly binding directly.
- `media.ai_origin` is a new nullable column, and `MediaEntity::getAiOrigin()` is new public API.
- The upload and finalize endpoints have a new optional parameter.
- Setting the value by hand in the Administration, showing the label to customers in the Storefront, as Article 50(4) asks for deepfakes, and keeping the marking in generated thumbnails are separate follow-ups.
