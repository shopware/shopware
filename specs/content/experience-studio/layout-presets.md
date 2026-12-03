---
id: ES-PRESETS
title: Layout presets
status: implemented
links:
  - ../../../src/Core/Framework/ContentSystem/Layout/Preset/Definitions
  - ../../../src/Core/Framework/ContentSystem/Api/docs/mutation.md
  - ../../../src/Core/Framework/ContentSystem/docs/definition-load-errors.md
---

# Layout presets

## Goal

Building a page element by element is slow, and merchants should not need to know which elements make a good category or product page.
Presets are ready-made groups of elements that a merchant inserts into a layout in one step and then adapts.
A preset can be a whole page, such as a category page, or a building block, such as a buy box or an image slider.
Apps can ship their own presets, so agencies and extension vendors can offer the same head start.

## Business rules

- **R1** The Experience Studio offers presets in their own tab of the element picker, next to the single elements.
  Presets are grouped by category and ordered by priority within a category.
  Presets without a category are listed under "Other".
- **R2** Searching the picker filters the presets by name and keeps their order.
  Categories without a match are hidden while searching.
- **R3** A merchant inserts a preset at the top level of a layout or into a slot of an element.
  All elements of the preset are added in one step, after the elements already there.
- **R4** Inserted elements belong to the layout.
  The merchant edits them like any other element, and later changes to the preset do not change layouts it was inserted into.
- **R5** An inserted preset works without further setup: its elements are connected to the data they show, as if the merchant had added each element on its own.
- **R6** The picker only offers presets that fit where they would be inserted.
  - In a slot, a preset is offered only if the slot accepts its top-level element.
  - A preset that shows page data, such as the product detail page, is offered only on layouts for the kind of page that has that data.
  Why: Inserting a preset that cannot work there produces a broken page that the merchant has to clean up again.
- **R7** Every preset that Shopware ships works as shipped: a layout made from it can be saved unchanged and renders every element.
  Why: A preset that needs fixing before it can be saved teaches merchants that presets are broken.
- **R8** A preset can include other presets, so building blocks such as the buy box are maintained once.
- **R9** Apps can ship presets.
  They are offered only while the app is active, and they change or disappear when the app is updated or removed.
- **R10** An app preset can include Shopware's presets, presets of other installed apps and the app's own presets.
  An app whose presets include an unknown preset, or include each other in a circle, cannot be installed.
  Why: A broken preset found at installation can be fixed by the app vendor; found in the picker, it can only confuse the merchant.
- **R11** Preset names and descriptions are shown in the language of the Administration.
- **R12** An API client inserts a preset by naming it and cannot change its content on the way.
  A name that no registered preset has is answered with "404 Not Found".

## Examples

### ES-PRESETS-001: Presets have their own tab, grouped and ordered

Rule: R1

- Given the presets "Category page - with sidebar" (category "commerce", priority 200), "Category page - full width" (category "commerce", priority 190) and a preset without a category
- When a merchant opens the presets tab of the picker
- Then "Category page - with sidebar" is listed before "Category page - full width" under "Commerce"
- And the preset without a category is listed under "Other"

### ES-PRESETS-002: Searching filters presets by name

Rule: R2

- Given the picker offers the presets "Media & text" and "Product review section"
- When the merchant searches for "review" and opens the presets tab
- Then only "Product review section" is listed
- When the merchant clears the search
- Then both presets are listed again

### ES-PRESETS-003: Inserting a preset at the top level adds all its elements

Rule: R3

- Given a layout with one text element
- When the merchant inserts the "Media and text" preset at the top level
- Then the layout contains the text element followed by a container with an image and a text element

### ES-PRESETS-004: Inserting a preset into a slot

Rule: R3

- Given a layout with a container
- When the merchant inserts a preset into the container's content slot
- Then the preset's elements are added to that slot

### ES-PRESETS-005: An inserted image is connected to its media without further setup

Rule: R5

- Given an empty layout
- When the merchant inserts the "Media and text" preset
- Then the inserted image element is connected to its media source, exactly as an image added on its own would be

### ES-PRESETS-006: A slot only offers presets it accepts

Rule: R6

- Given a slot that only accepts text elements
- When the merchant opens the picker for that slot
- Then presets whose top-level element is a text element are offered
- And presets whose top-level element is a container are not
- And at the top level of the layout, both are offered

### ES-PRESETS-007: The product detail page preset is only offered where product data exists

Rule: R6

- Given the "Product detail page" preset, which shows data of a product or category
- When the merchant opens the picker on a category layout
- Then the preset is offered
- When the merchant opens the picker on a landing page layout or on a layout not assigned to any kind of page
- Then the preset is not offered

### ES-PRESETS-008: Every shipped preset can be saved unchanged and renders

Rule: R7

- Given any preset that Shopware ships
- When a merchant creates a layout from it and saves it without changes
- Then the layout is saved without validation errors
- And the Storefront renders every element of it

### ES-PRESETS-009: App presets are offered only while the app is active

Rule: R9

- Given the apps "A" and "B" each ship a preset, and only "A" is active
- When the merchant opens the presets tab
- Then the preset of "A" is offered and the preset of "B" is not

### ES-PRESETS-010: Updating an app updates and removes its presets

Rule: R9

- Given an installed app ships the presets "hero" and "teaser"
- When the app is updated to a version that changes "hero" and no longer contains "teaser"
- Then the picker offers the changed "hero" preset
- And "teaser" is no longer offered

### ES-PRESETS-011: An app preset can include presets of Shopware, other apps and its own

Rule: R10

- Given an app whose preset includes a Shopware preset, a preset of another installed app and another preset of the same app
- When the app is installed
- Then the installation succeeds and the preset is offered

### ES-PRESETS-012: An app with a preset including an unknown preset cannot be installed

Rule: R10

- Given an app whose preset includes `Sw:BuyBxo`, a misspelled preset name
- When the app is installed
- Then the installation fails with an error naming the preset and the unknown reference

### ES-PRESETS-013: An app with presets including each other cannot be installed

Rule: R10

- Given an app whose preset "a" includes its preset "b", and "b" includes "a"
- When the app is installed
- Then the installation fails with an error naming the circular reference

### ES-PRESETS-014: Preset names are shown in the Administration language

Rule: R11

- Given a preset with a translated name
- When a merchant with a German Administration opens the picker
- Then the preset is listed under its German name

### ES-PRESETS-015: Inserting an unknown preset answers 404

Rule: R12

- Given an API client edits a layout
- When it asks to insert the preset `Sw:DoesNotExist`
- Then the response status is 404 with the error code `CONTENT_SYSTEM__LAYOUT_PRESET_NOT_FOUND`

### ES-PRESETS-016: An inserted preset becomes ordinary elements of the layout

Rule: R4

- Given an empty layout
- When the merchant inserts the "Media and text" preset
- Then the layout contains a container with an image and a text element, each with its own new ID
- And the layout keeps no reference to the preset, so later changes to the preset do not change it

### ES-PRESETS-017: A preset includes another preset

Rule: R8

- Given a preset "Outer" that contains a gallery and includes the preset "Inner" with a text element
- When "Outer" is inserted into a container's content slot
- Then the slot contains the gallery followed by the text element

## Out of scope

- Which presets Shopware ships and what each one contains.
  Every preset is declared in its own file under `Layout/Preset/Definitions`, and that declaration is the reviewed description of it.
- Merchants saving their own layouts as presets.
- The behaviour of the elements inside a preset, such as the filter panel or the product listing.
  Elements get their own specs.

## Open questions

- Should a merchant be able to see which preset an element group came from, for example to insert the same preset again elsewhere?
  Today the inserted elements keep no link to their preset (R4).
