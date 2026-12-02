---
title: Mark AI-generated and AI-modified media
date: 2026-11-27
area: core
tags: [media, ai, provenance, c2pa, iptc, eu-ai-act, adr]
---

## Context

From 2 August 2026, Article 50 of the EU AI Act requires that AI-generated and AI-manipulated images stay recognisable as such.
Article 50(2) obliges the providers of generative AI systems to mark their output in a machine-readable way.
Article 50(4) obliges deployers to disclose deepfakes.
A shop is usually a deployer, not a provider.
The Commission published a voluntary Code of Practice on marking and labelling AI-generated content on 10 June 2026.
It recommends several layers of marking: metadata and an invisible watermark.

Before this decision, Shopware read no provenance data.
For images, it stored only width, height and type in `media.metaData`.

The issue is [#23472](https://github.com/shopware/shopware/issues/23472).
Refinement decided:
- We support only the two labels that the metadata standard knows: "AI-generated" and "partly AI-generated".
- We do not build a mapping table between signals and custom statuses.

### How providers mark images

There is no single format.
Providers use four mechanisms, often more than one at a time.

1. **C2PA Content Credentials.**
   A signed manifest store (JUMBF boxes with CBOR assertions) embedded in the file:
   - JPEG: APP11 segments;
   - PNG: the `caBX` chunk;
   - WebP: the `C2PA` chunk.

   Adobe apps can also publish the manifest store to Adobe's Content Credentials cloud instead of embedding it.
   Photoshop recommends this option on export.
   The file then carries only the URL of the store in the XMP property `dcterms:provenance`.

   The `c2pa.actions` assertion lists what happened to the image.
   Each action can carry an IPTC digital source type.
   The store can hold the manifests of ingredients, and the last manifest in the store is the active one.
2. **IPTC Digital Source Type in XMP.**
   The property `Iptc4xmpExt:DigitalSourceType` holds a term from the IPTC vocabulary.
   It is not signed.
   It exists only in XMP; there is no IIM dataset and no EXIF tag for it.
3. **Tool-specific text.**
   Stable Diffusion front ends write their generation parameters into PNG text chunks or the EXIF user comment.
   Some tools name themselves in EXIF `Software` or XMP `xmp:CreatorTool`.
   None of this is standardised.
4. **Invisible watermarks** in the pixels: SynthID, TrustMark, Digimarc, Meta, Amazon.
   They survive re-encoding to some degree.
   No detector can be called from PHP: SynthID has a public web portal and a Cloud API in partner preview only, and TrustMark needs Python and ONNX.

The vocabulary defines the two labels in the same way in both standards:

| IPTC term | IPTC label | Our label |
|---|---|---|
| `trainedAlgorithmicMedia` | Created using Generative AI | AI-generated |
| `compositeWithTrainedAlgorithmicMedia` | Edited using Generative AI | AI-modified |
| `compositeSynthetic` | Composite including generative AI elements | AI-modified |
| `algorithmicMedia` | Created by an algorithm without training data | none |
| `digitalCapture`, `computationalCapture`, `algorithmicallyEnhanced`, … | not generative AI | none |

The term URIs start with `http://cv.iptc.org/newscodes/digitalsourcetype/`.
The vocabulary was last changed on 2024-10-23.
The IPTC Photo Metadata Standard 2025.1 added `AISystemUsed`, `AISystemVersionUsed`, `AIPromptInformation` and `AIPromptWriterName`.
They show that AI was used, but not whether it generated or edited the image.

In C2PA, "generated" and "modified" are told apart by the action that carries the term.
The C2PA white paper "Use of Content Credentials to identify synthetic and non-synthetic content" (v1.0, July 2026) makes this normative:
- **Generated:** the inception action `c2pa.created` carries `trainedAlgorithmicMedia`.
- **Modified:** the image was opened (`c2pa.opened`), and a later action carries a generative AI term.
  Examples of such later actions are `c2pa.edited`, `c2pa.placed` and `c2pa.enhanced`.
  A later action with `trainedAlgorithmicMedia` still means modified: AI pixels were added to an existing image.
- An image built from an AI-generated `componentOf` ingredient is modified.
- An opened image inherits from its `parentOf` ingredient.

Providers differ as follows.
The confidence comes from the research behind this ADR: primary documentation is high, and single tests or press reports are low.

| Provider / tool | Mechanism | Generated | Modified | Confidence |
|---|---|---|---|---|
| OpenAI (ChatGPT, API) | C2PA, SynthID | `c2pa.created` + `trainedAlgorithmicMedia` | not documented | high |
| Google Gemini, Imagen, Nano Banana | C2PA, SynthID | `c2pa.created` + `trainedAlgorithmicMedia` | `compositeWithTrainedAlgorithmicMedia` | high / medium |
| Google Pixel 10 camera | C2PA | camera photos: `computationalCapture` (no AI) | AI edits: `compositeWithTrainedAlgorithmicMedia` | high |
| Google Photos Magic Editor, Pixel Studio | IPTC XMP | Pixel Studio: `trainedAlgorithmicMedia` | `compositeWithTrainedAlgorithmicMedia` | medium |
| Adobe Firefly | C2PA | `c2pa.created` + `trainedAlgorithmicMedia` | – | high |
| Photoshop Generative Fill / Expand | C2PA | – | `c2pa.edited` + `compositeWithTrainedAlgorithmicMedia` | medium |
| Microsoft Designer, Bing, Copilot | C2PA | `c2pa.created` + `trainedAlgorithmicMedia` | unknown | medium |
| Meta AI | IPTC XMP, watermark, visible label | `trainedAlgorithmicMedia` | – | medium |
| Midjourney | IPTC XMP, no C2PA | `trainedAlgorithmicMedia`, prompt with "Job ID" in the description | unknown | medium |
| Graswald AI | own XMP namespace `http://graswald.com/xmp/custom/` for on-model images, IPTC XMP for others | `Digital_source_type` `TrainedAlgorithmicMedia`, `AI_generated` `TRUE` | unknown | high |
| Black Forest Labs FLUX API | C2PA in JPEG and PNG; WebP from hosting platforms was seen without metadata | `c2pa.created` + `trainedAlgorithmicMedia`, also for edits with FLUX Kontext | – | high |
| Amazon Titan/Nova, Runway, Samsung Galaxy AI, Recraft | C2PA | `trainedAlgorithmicMedia` expected | `compositeWithTrainedAlgorithmicMedia` expected | medium |
| AUTOMATIC1111, Forge | PNG `parameters`, EXIF `UserComment` | presence of the parameters | not reliable | medium |
| ComfyUI | PNG `prompt` and `workflow` (JSON) | presence of the graph | not reliable | high |
| NovelAI | PNG `Comment` (JSON), `Software` | presence | – | medium |
| Ideogram | EXIF `Make` "Ideogram AI" in PNG | tool name | – | high |
| Apple Image Playground | EXIF `Software` (reported) | tool name | – | low |
| Self-hosted open-weight models | nothing | – | – | high (absence) |

The result: most large providers converge on C2PA, IPTC XMP or both, so two readers cover them all.
Only the open-source tools need their own rules, and those tools cannot tell "generated" from "modified".

## Decision

### Field

The `media` entity gets a nullable enum field `aiOrigin` (`ai_origin`, `VARCHAR(16)`), backed by `MediaAiOrigin`:

- `ai_generated`: the whole image was created by generative AI (`trainedAlgorithmicMedia`).
- `ai_modified`: an existing image was edited with generative AI, or AI elements were combined with other content (`compositeWithTrainedAlgorithmicMedia`, `compositeSynthetic`).
- `null`: no machine-readable AI signal was found.
  It does not mean "made by a human" and must never be shown as such.

When a signal shows that AI was used but not how, the image is labelled `ai_generated`.
Calling an AI image generated is the safe side; calling it only modified could understate the AI part.
This applies to the IPTC 2025.1 AI properties.
A signal that names the case, such as a digital source type, always wins over them.

Only the markings that providers write today are read.
Outdated formats, such as Adobe's 2023 assertion `com.adobe.generative-ai`, Microsoft's manifests before 2024 without a digital source type, or the text chunks of InvokeAI 1 and 2, are not supported.

`algorithmicMedia` is not mapped, because IPTC defines it as output of an algorithm without training data.

The field is `ApiAware` and writable.
Merchants and integrations can correct it, for example when an image lost its metadata before the upload.
Uploading a new file into the media detects the value again and overwrites a manual value, because the file changed.

### Detection on upload

`FileSaver` detects the value for every file of the `ImageType` while it writes the file to the media storage.
It reads from the stream that it already has open for that write, and saves the value on the media.
All upload paths that store a file go through it: Admin API upload, upload from URL, import/export and demo data.
Presigned (direct-to-S3) uploads do not pass the file through Shopware.
For them, `PresignedMediaUploadService` reads the file back from the storage when the upload is finalized.
A failing detection never stops an upload; the value stays `null`.

Detection runs in plain PHP, with no image library and no binary:
- GD drops all metadata, and Imagick is optional.
- A binary such as `c2patool` cannot be expected on self-hosted shops.

`AiOriginDetector` picks a format reader by the file extension: core has one each for JPEG, PNG and WebP.
These are the formats AI tools write; no AVIF, HEIF or GIF file with AI metadata from any tool was found.
Files of other formats are not read and have no AI origin.
Format readers implement `ImageFormatReader` and are tagged `shopware.media.ai_origin.format_reader`, so a plugin can add a file format or replace a core reader with a higher priority.
The reader walks the container structure once as a stream, skipping the image data, and collects:
- the XMP packets,
- the C2PA manifest stores,
- the PNG text chunks and the JPEG comment,
- the textual EXIF tags, through PHP's optional EXIF extension.

All lengths are checked against the data.
Compressed PNG text is not read, because AI tools write plain text.
Malformed metadata yields no signal; it never fails an upload.

When a file embeds no C2PA manifest store but its `dcterms:provenance` points to Adobe's Content Credentials cloud, `AiOriginDetector` fetches the store with Symfony's HTTP client and evaluates it like an embedded one.
The URL comes from an untrusted file, so only `https://cai-manifests.adobe.com/manifests/` is fetched, and redirects are not followed.
The request times out after 2 seconds without data and 5 seconds in total, and a store larger than 16 MB is dropped.
Any failure means no signal.
The fetch tells Adobe which manifest is looked up, but not the image itself.

### Detection for existing media

Images uploaded before the field existed are detected by `MediaAiOriginIndexer` (`media.ai_origin.indexer`).
It reads each stored image that has no value yet and only fills an empty value.
It does not react to writes, because uploads detect the value themselves.
It is a post-update indexer: it runs once after the update that adds the field, registered by that migration, and not with `dal:refresh:index`.
Its messages always go to the message queue, because it reads every image file from the storage.

### Processors

Because providers do not agree on one mechanism, the decision is made by processors.
A processor implements `AiOriginProcessorInterface` and is tagged `shopware.media.ai_origin.processor`.
Processors run in priority order, and the first result that is not `null` wins.
A processor returns `null` when it knows no signal in the file, so a C2PA manifest that says "no AI" does not stop an XMP property that says "AI".
Over-labelling is the safer error for a merchant.

We do not write one processor per provider when providers share a standard.
A processor for "OpenAI" and one for "Adobe" would read the same C2PA action in the same way.
Instead, there is one processor per mechanism, and one per tool that has its own mechanism:

| Priority | Processor | Covers | Results |
|---|---|---|---|
| 1000 | `C2paProcessor` | OpenAI, Google, Adobe, Microsoft, Black Forest Labs, Amazon, Samsung, Runway, … | generated, modified |
| 900 | `XmpDigitalSourceTypeProcessor` | the IPTC property: Meta, Midjourney, Google Photos, Pixel Studio, every C2PA writer that also writes XMP, and the IPTC 2025.1 AI properties; Graswald AI's own namespace | generated, modified |
| 500 | `StableDiffusionWebUiProcessor` | AUTOMATIC1111, Forge, SD.Next | generated |
| 500 | `ComfyUiProcessor` | ComfyUI | generated |
| 500 | `NovelAiProcessor` | NovelAI | generated |
| 500 | `GeneratorTextChunkProcessor` | Fooocus and InvokeAI 3 and later, by a PNG text chunk only they write | generated |
| 500 | `MidjourneyProcessor` | Midjourney files that lost only the source type | generated |
| 100 | `GeneratorSoftwareProcessor` | tools that only generate, named in EXIF `Software` or `Make`, PNG `Software` or `xmp:CreatorTool`, such as Ideogram | generated |

The tool fingerprints never return "modified".
Their metadata does not tell text-to-image from inpainting, and an editor name like "Adobe Photoshop" says nothing about AI.
A plugin or app can add a processor for another provider with the same tag.

`C2paProcessor` decides on the active manifest:
- `c2pa.created` (or `c2pa.opened`, where Adobe apps put the type of a third-party model) with an AI term gives that term's label.
- Any other action with an AI term gives "modified", unless the image it edited was AI generated: an AI edit of an AI image stays "generated".
- Action templates and Adobe's `com.adobe.digitalSourceType` parameter count like a term on the action.
- A manifest without actions and with a single ingredient only signs that ingredient again, as ChatGPT does with images from its image model, so the ingredient's origin is passed on.
- Without an AI action, the `parentOf` ingredient decides, and an AI `componentOf` ingredient gives "modified".
  This also follows C2PA 2.4 ingredients that carry their own term.

The assertions are decoded as CBOR, not searched as bytes.
A plain string search would be shorter, but ingredient manifests in the same store carry their own `c2pa.created`.
It would therefore label an image that someone edited from an AI original by the history of a different asset.

### New dependency: `spomky-labs/cbor-php`

Core requires `spomky-labs/cbor-php` (`^3.4`, MIT) to decode the CBOR assertions, instead of a decoder of our own.
- It is the most used CBOR library for PHP, mainly through WebAuthn (`web-auth/cose-lib`), and is maintained.
- It is pure PHP and supports PHP 8.0 and later, so it works on every PHP version Shopware supports.
- Its only new transitive dependency is `brick/math`, which the lock file already contains.
  It also needs `ext-mbstring` and `symfony/polyfill-php81`, which Core already has.
- The decoder is built with a maximum nesting depth of 32 instead of the library default of 1000, because the assertions are untrusted input.
  Any exception from decoding or normalising an assertion means "no signal" for that assertion.
- Only `C2paProcessor` uses the library.
  Replacing it later touches that one class.

The JUMBF boxes and the image containers are still read by Shopware's own code.
No maintained PHP package covers them for reading only.

### No signature validation

The C2PA signature and the hash binding are not validated.
Validation would need X.509 chain checks against the C2PA trust list, OCSP and hashing of the original byte ranges.
That is a large dependency for a label whose purpose is disclosure, not trust.
The only way to abuse a missing validation is to make one's own image look AI-generated.

## Consequences

- Images uploaded straight from a generator are labelled automatically when the provider marks them.
- Detection is best effort.
  Screenshots, re-encoding, metadata stripping, self-hosted generators, Brotli-compressed C2PA manifests (they need `ext-brotli`) and remote manifests outside Adobe's cloud leave no signal.
- Existing images are detected once after the update, on the message queue.
  That reads every stored image without a value, and with remote storage such as S3 it downloads each of them once.
- Presigned uploads read the file back from the storage once, because it never passed through Shopware.
- Detection reads only the metadata of JPEG, PNG and WebP files, and skips the image data without reading it.
  For a 3 MB JPEG photo that is a few hundred bytes; a C2PA manifest with thumbnails can still be several hundred KB.
- `media.ai_origin` is a new nullable column.
  `MediaEntity::getAiOrigin()` is new public API.
  `FileSaver` and `PresignedMediaUploadService` have a new constructor argument, which is internal.
- `AiOriginProcessorInterface` and `ImageFormatReader` with their tags are new extension points for plugins.
- All classes of the feature are marked `@experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN`, so the extension points can still change after feedback.
- The readers and processors are tested with synthetic files for each container format.
  The upload is tested with files from the providers themselves, reduced to the metadata the detection reads.
