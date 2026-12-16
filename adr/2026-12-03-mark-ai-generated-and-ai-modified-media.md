---
title: Mark AI-generated and AI-modified media
date: 2026-12-03
area: administration
tags: [media, ai, provenance, c2pa, iptc, eu-ai-act, adr]
---

## Context

From 2 August 2026, Article 50 of the EU AI Act requires that AI-generated and AI-manipulated content stays recognisable as such.
Merchants therefore need to know which of their images were generated or edited with AI.
Platforms ask for it as well, for example Google Merchant Center requires the IPTC digital source type in AI-generated product images.

Providers of generative AI mark their output in two standard ways, often both at once:

1. **C2PA Content Credentials**: a signed manifest store, embedded in the file or published to Adobe's Content Credentials cloud, whose actions carry an IPTC digital source type.
2. **IPTC Digital Source Type in XMP**: the property `Iptc4xmpExt:DigitalSourceType` with a term from the IPTC vocabulary.

Both use the IPTC vocabulary (`http://cv.iptc.org/newscodes/digitalsourcetype/`):

| IPTC term | AI origin |
|---|---|
| `trainedAlgorithmicMedia` | AI-generated |
| `compositeWithTrainedAlgorithmicMedia` | AI-modified |
| `compositeSynthetic` | AI-modified |
| any other term | none |

## Decision

### Field

The `media` entity gets a nullable enum field `aiOrigin`, backed by `MediaAiOrigin`:

- `ai_generated`: the whole image was created by generative AI.
- `ai_modified`: an existing image was edited with generative AI, or AI elements were combined with other content.
- `null`: no AI origin is known.
  It does not mean "made by a human".

The field is part of the API and writable.
An unknown value is rejected.
Thumbnails have the AI origin of their media.

### The uploader sets the value

The value is sent with the uploaded file and replaces the value of a previous file.
The server does not read the file to determine it, so the value is self-declared and not verified.
API integrations set the value themselves.

### The Administration detects it in the browser

Before an image is uploaded, the Administration reads its markings and sends the result with the upload:

- C2PA embedded in the file, with `@contentauth/c2pa-web`, the official SDK of the Content Authenticity Initiative.
- IPTC XMP with `ExifReader`.

Only these two standards are read.
All manifests of the C2PA manifest store count, including those of the image's ingredients.
A remote C2PA manifest is not fetched and identity assertions are not decoded,
because their URL or `did:web` issuer comes from the file and would make the browser request any host during the upload.
If both an AI-generated and an AI-modified marking occur, the image is AI-generated.
A failing detection never stops an upload; the image then has no AI origin.
An image waits at most 10 seconds for the SDK to start and is otherwise read without C2PA;
the start itself is not limited, because the first download of the WebAssembly binary can take longer.

The C2PA signature is not validated, because the value serves disclosure, not trust.

## Consequences

- Images marked with C2PA or IPTC XMP get their AI origin automatically when they are uploaded in the Administration.
- Images without such markings are not detected, for example after re-encoding or metadata stripping, from tools that write only their own metadata, or with a C2PA manifest that is only published remotely.
- Uploads outside the Administration have an AI origin only when the uploader sends it.
- The Administration has two new dependencies: `@contentauth/c2pa-web` and `ExifReader`.
