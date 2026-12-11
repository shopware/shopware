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

Merchants need to build a page fast.
They do not always know which elements make a good category page or product page.
A preset gives them a group of elements that they insert into a layout in one step and then change.
A preset can be a full page, for example a category page.
It can also be a part of a page, for example a buy box or an image slider.
Agencies and extension vendors need to give merchants the same help, so apps can add their own presets.

## Terms

- **Preset**: a group of elements with a name that a merchant inserts into a layout in one step.
- **Picker**: the place in the Experience Studio where the merchant selects an element or a preset to insert.
- **Slot**: a place in an element that can contain other elements.
- **Top level**: the elements of a layout that are not in a slot.
- **Include**: a preset includes a second preset when it contains all elements of the second preset.

## Business rules

- **R1** The picker shows the presets in their own tab, separate from the single elements.
  The tab groups the presets by category.
  In a category, the preset with the highest priority is first.
  The tab lists presets without a category under "Other".
- **R2** When the merchant searches in the picker, the tab shows only the presets with a name that matches.
  The order of the presets stays the same.
  The tab does not show a category that has no matching preset.
- **R3** The merchant inserts a preset at the top level of a layout or into a slot of an element.
  The layout gets all elements of the preset in one step.
  The new elements come after the elements that are already there.
- **R4** The inserted elements are a part of the layout.
  The merchant changes them as all other elements.
  When the preset changes later, the layouts that got its elements do not change.
- **R5** An inserted preset works immediately.
  Its elements are connected to the data that they show.
  The result is the same as when the merchant adds each element separately.
- **R6** The picker offers only the presets that work in the place where the merchant inserts them.
  - In a slot, the picker offers a preset only if the slot accepts the top-level element of the preset.
  - Some presets show the data of a page, for example the product detail page.
    The picker offers such a preset only in layouts for a kind of page that has this data.

  Why: A preset that cannot work in a place gives a broken page, and the merchant must repair it.
- **R7** Each preset of Shopware works without changes.
  The merchant can create a layout from it and save the layout without changes.
  The Storefront then renders each element.
  Why: If merchants must repair a preset before they can save, they think that presets are broken.
- **R8** A preset can include other presets.
  Then a part such as the buy box has only one definition.
- **R9** Apps can add presets.
  The picker offers the presets of an app only while the app is active.
  When the app is updated, its presets change with it.
  When the app is removed, or an update does not contain a preset, the picker does not offer the preset.
- **R10** An app preset can include presets of Shopware, presets of other installed apps and other presets of the same app.
  The installation of an app fails when one of its presets includes a preset that does not exist.
  The installation also fails when presets of the app include each other in a circle.
  Why: The app vendor can correct an error that the installation finds, but an error in the picker only confuses the merchant.
- **R11** The picker shows the name and the description of each preset in the language of the Administration.
- **R12** An API client inserts a preset by its name.
  The client cannot change the content of the preset in the same request.
  When no preset has this name, the API answers with "404 Not Found".

## Examples

### ES-PRESETS-001: The presets have their own tab, with groups and an order

Rule: R1

- Given the preset "Category page - with sidebar" has the category "commerce" and the priority 200
- And the preset "Category page - full width" has the category "commerce" and the priority 190
- And a third preset has no category
- When a merchant opens the presets tab of the picker
- Then "Commerce" lists "Category page - with sidebar" before "Category page - full width"
- And "Other" lists the preset without a category

### ES-PRESETS-002: The search filters the presets by name

Rule: R2

- Given the picker offers the presets "Media & text" and "Product review section"
- When the merchant searches for "review" and opens the presets tab
- Then the tab lists only "Product review section"
- When the merchant clears the search
- Then the tab lists the two presets again

### ES-PRESETS-003: A preset at the top level adds all its elements

Rule: R3

- Given a layout with one text element
- When the merchant inserts the preset "Media and text" at the top level
- Then the layout contains the text element first
- And after it, the layout contains a container with an image element and a text element

### ES-PRESETS-004: The merchant inserts a preset into a slot

Rule: R3

- Given a layout with a container
- When the merchant inserts a preset into the content slot of the container
- Then this slot contains the elements of the preset

### ES-PRESETS-005: An inserted image is connected to its media immediately

Rule: R5

- Given an empty layout
- When the merchant inserts the preset "Media and text"
- Then the inserted image element is connected to its media source
- And the connection is the same as for an image element that the merchant adds separately

### ES-PRESETS-006: A slot offers only the presets that it accepts

Rule: R6

- Given a slot that accepts only text elements
- When the merchant opens the picker for this slot
- Then the picker offers the presets that have a text element as their top-level element
- And the picker does not offer the presets that have a container as their top-level element
- When the merchant opens the picker for the top level of the layout
- Then the picker offers the presets of the two types

### ES-PRESETS-007: The picker offers the product detail page preset only where its data exists

Rule: R6

- Given the preset "Product detail page" shows the data of a product or a category
- When the merchant opens the picker in a category layout
- Then the picker offers the preset
- When the merchant opens the picker in a landing page layout
- Then the picker does not offer the preset
- When the merchant opens the picker in a layout that is not assigned to a kind of page
- Then the picker does not offer the preset

### ES-PRESETS-008: The merchant can save each preset of Shopware without changes, and it renders

Rule: R7

- Given one of the presets of Shopware
- When a merchant creates a layout from it and saves the layout without changes
- Then the save gives no validation errors
- And the Storefront renders each element of the layout

### ES-PRESETS-009: The picker offers app presets only while the app is active

Rule: R9

- Given the apps "A" and "B" each have a preset, and only "A" is active
- When the merchant opens the presets tab
- Then the tab offers the preset of "A" and does not offer the preset of "B"

### ES-PRESETS-010: An app update changes and removes the presets of the app

Rule: R9

- Given an installed app has the presets "hero" and "teaser"
- When the app is updated to a version that changes "hero" and does not contain "teaser"
- Then the picker offers the changed preset "hero"
- And the picker does not offer "teaser"

### ES-PRESETS-011: An app preset can include presets of Shopware, of other apps and of the same app

Rule: R10

- Given a preset of an app includes a preset of Shopware and a preset of a different installed app
- And it also includes a second preset of the same app
- When the app is installed
- Then the installation is successful, and the picker offers the preset

### ES-PRESETS-012: The installation fails when a preset includes a preset that does not exist

Rule: R10

- Given a preset of an app includes `Sw:BuyBxo`, which is a wrong spelling of a preset name
- When the app is installed
- Then the installation fails
- And the error gives the name of the app preset and the name that does not exist

### ES-PRESETS-013: The installation fails when presets include each other

Rule: R10

- Given the preset "a" of an app includes its preset "b", and "b" includes "a"
- When the app is installed
- Then the installation fails
- And the error tells that the presets include each other in a circle

### ES-PRESETS-014: The picker shows preset names in the language of the Administration

Rule: R11

- Given a preset with a translated name
- When a merchant with a German Administration opens the picker
- Then the picker lists the preset with its German name

### ES-PRESETS-015: The API answers 404 for a preset that does not exist

Rule: R12

- Given an API client edits a layout
- When the client inserts the preset `Sw:DoesNotExist`
- Then the response has the status 404 and the error code `CONTENT_SYSTEM__LAYOUT_PRESET_NOT_FOUND`

### ES-PRESETS-016: An inserted preset becomes usual elements of the layout

Rule: R4

- Given an empty layout
- When the merchant inserts the preset "Media and text"
- Then the layout contains a container with an image element and a text element
- And each of these elements has its own new ID
- And the layout has no reference to the preset
- And a later change of the preset does not change the layout

### ES-PRESETS-017: A preset includes a second preset

Rule: R8

- Given the preset "Outer" contains a gallery and includes the preset "Inner"
- And "Inner" contains a text element
- When "Outer" is inserted into the content slot of a container
- Then the slot contains the gallery first, and the text element after it

## Out of scope

- Which presets Shopware has, and what each preset contains.
  Each preset has its own file under `Layout/Preset/Definitions`, and this file is its reviewed description.
- Presets that merchants save from their own layouts.
- The behaviour of the elements in a preset, for example the filter panel or the product listing.
  Elements get their own specs.

## Open questions

- **Q1** Does a merchant need to see from which preset a group of elements came, for example to insert the same preset again?
  The inserted elements keep no link to their preset (R4).
