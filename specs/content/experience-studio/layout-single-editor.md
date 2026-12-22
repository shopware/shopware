---
id: ES-SINGLE-EDITOR
title: Single layout editor
status: agreed
links:
  - https://github.com/shopware/shopware/pull/22715
  - layout-overview.md
  - layout-workspaces.md
  - layout-management.md
  - layout-presets.md
  - preview-tab.md
---

# Single layout editor

## Goal

Merchants often change one template or one page, for example a text on a landing page.
For this task, merchants need to work on this item only, and they must not need a workspace for it.
While merchants change the item, they need to see what shoppers get.
Merchants who work in workspaces need the same ways to change an item here, so that they learn them only once.

[Layout overview](layout-overview.md) describes how merchants open an item.
It also defines the terms item, kind, draft and Overview.
[Layout workspaces](layout-workspaces.md) describes workspaces.

## Terms

- **Single editor**: where the merchant changes one item, outside of a workspace.
- **Element**: a part of an item, such as a headline, an image or a button.
- **Preview**: the view of the item as shoppers see it in the Storefront.
- **Viewport**: the kind of device that the preview shows: mobile, tablet or desktop.
- **Preview options**: what the preview shows the item with.
  These are the sales channel, the language, the viewport, and the product, category or landing page.

## Business rules

- **R1** The merchant changes one item without a workspace.
  [Layout overview](layout-overview.md) and [Layout workspaces](layout-workspaces.md) say where the merchant opens an item in the single editor.
  The single editor shows only this item, and it tells the merchant which item it is.
  The merchant does not select a workspace, and the single editor changes no workspace.
  A new item also opens in the single editor, unless the merchant creates it in a workspace.
  A link to the item opens the same item again, also after a reload and for a different user.
  Why: A small change to one item must be possible without a workspace.
  Users send each other links to items.
- **R2** While the merchant changes the item, the merchant sees the preview of the item.
  The preview shows each change at once, before the merchant saves.
  Why: The merchant judges a change by what shoppers get.
- **R3** The merchant changes the item in the same ways as in a workspace.
  The merchant adds, changes, moves and removes elements, inserts presets, maps data, and translates texts.
  The merchant also takes a change back with undo, and makes it again with redo.
  Each way does the same in the single editor as in a workspace.
  An element or a preset that an extension adds is also the same in both.
  Why: Merchants learn once how to change an item.
  A way that works differently in the two places leads to mistakes.
- **R4** The merchant checks the item as shoppers get it.
  For this, the merchant selects the preview options.
  The merchant selects one of three viewports: mobile, tablet or desktop.
  The single editor has one preview.
  To see more than one preview of an item at the same time, the merchant uses a workspace.
  Why: The single editor is for a change to one item.
  To compare previews is a task for a workspace.
- **R5** Each time the single editor opens an item, the preview starts in the same way.
  The viewport is desktop.
  The sales channel is the first sales channel with a Storefront, by name.
  The language is the default language of this sales channel.
  The preview shows the product, category or landing page that the preview of the Overview shows first.
  [Layout overview](layout-overview.md) describes which one that is.
  A product, category or landing page of a different sales channel can also use the item.
  When nothing in this sales channel uses the item, the preview shows one of them.
  The preview does not start with a product that is not active, or with a category that is a folder or a link.
  The single editor does not keep the preview options of an earlier visit.
  Why: A template opens with the same product each time, and with a product that shoppers get with this template.
  The sales channel and the language start as in a workspace, so the merchant first sees the same preview in both.
- **R6** The merchant saves and discards the changes of the item in the single editor.
  A save in the single editor does the same as a save of this item in a workspace.
  The single editor tells the merchant when the item has changes that are not saved.
  When the merchant leaves with changes that are not saved, the single editor asks the merchant to save, to discard or to stay.
  Why: The merchant must not lose work by leaving.
- **R7** The roles of the Experience Studio allow the same in the single editor as in a workspace.
  A user with the viewer role sees the item, its elements and its preview, and selects the preview options.
  Only a user with the editor role changes the item and saves.
  Why: A viewer checks an item, and must not change it by mistake.
- **R8** When the single editor cannot open the item, it tells the merchant why.
  This is the case when the item does not exist any more.
  The single editor then shows no item, and it offers the way back to the Overview.
  Why: Users send each other links to items, and a user can delete an item at each time.
- **R9** The merchant gets back to the item that the merchant last had open in the single editor.
  The merchant goes to the single editor from the Overview or from a workspace, and selects no item for this.
  The single editor then opens this last item.
  When the merchant did not open an item in the single editor before, the single editor asks the merchant to select one.
  The single editor asks in the same way when the last item does not exist any more.
  The single editor knows the last item until the merchant reloads the Administration or logs in again.
  After that, the single editor asks the merchant to select an item.
  Why: The merchant goes to the Overview or to a workspace to look something up, and then needs the way back to the item.
  The merchant needs this way back for the task at hand, and starts a later visit with a new task.
- **R10** The merchant can open the preview of the item in its own browser tab from the single editor.
  The tab starts with the sales channel, the language, and the product, category or landing page of the preview in the single editor.
  [Layout preview in a separate tab](preview-tab.md) describes the tab and what it shows.
  Why: The merchant checks the page in full size, or sends a link to it, without going back to the Overview.

## Examples

### ES-SINGLE-EDITOR-001: The single editor shows one item without a workspace

Rules: R1, R2

- Given the page "Summer sale" has a headline and a button
- And the workspace "Hero ideas" exists
- When the merchant opens "Summer sale" from Pages
- Then the single editor shows the name "Summer sale", the elements of the page and its preview
- And the single editor does not ask for a workspace, and it shows no other item

### ES-SINGLE-EDITOR-002: A link opens the same item again

Rule: R1

- Given the merchant opened the page "Summer sale" in the single editor
- When the merchant reloads the browser page
- Then the single editor shows "Summer sale" again
- When Ben opens the same link
- Then the single editor shows "Summer sale" for Ben, and Ben selects no workspace

### ES-SINGLE-EDITOR-003: A new item opens in the single editor

Rules: R1, R3

- Given the merchant opened Pages
- When the merchant creates a page with the name "Winter sale" and the URL "winter-sale"
- Then the single editor opens "Winter sale"
- And "Winter sale" has no elements, and the merchant can add the first element

### ES-SINGLE-EDITOR-005: The preview shows a change at once

Rules: R2, R3

- Given the single editor shows "Summer sale", and its headline reads "Summer sale"
- When the merchant changes the text of the headline to "Late summer" and does not save
- Then the preview shows the headline "Late summer"
- When the merchant uses undo
- Then the preview shows the headline "Summer sale"
- When the merchant uses redo
- Then the preview shows the headline "Late summer"

### ES-SINGLE-EDITOR-006: The merchant changes the item as in a workspace

Rule: R3

- Given the page "Inspiration" has a text and an image
- And an extension adds the element "Store locator"
- When the merchant opens "Inspiration" in the single editor
- And the merchant inserts the preset "Media and text" at the top level
- Then the preview shows the elements of the preset below the image
- When the merchant moves the text below the preset
- Then the preview shows the text below the preset
- And the merchant can add the element "Store locator", as in a workspace

### ES-SINGLE-EDITOR-007: The merchant translates the item in the single editor

Rules: R3, R4

- Given the sales channel "Madame Pinsel DE" has the languages German and English
- And the page "Summer sale" has the headline "Sommer" in German and no headline in English
- When the merchant selects "Madame Pinsel DE" and the language English
- And the merchant enters "Summer" as the English text of the headline
- Then the preview shows the headline "Summer"
- When the merchant selects the language German
- Then the preview shows the headline "Sommer"

### ES-SINGLE-EDITOR-008: The merchant selects the preview options

Rule: R4

- Given the products "Brush" and "Easel" are assigned to the product template "Product Detail Wide"
- And the merchant opened "Product Detail Wide" in the single editor
- When the merchant selects the viewport mobile
- Then the preview shows "Product Detail Wide" as on a mobile device
- When the merchant selects the product "Easel"
- Then the preview shows "Product Detail Wide" with "Easel"
- And "Product Detail Wide" has the same elements as before

### ES-SINGLE-EDITOR-009: The single editor has one preview in three viewports

Rule: R4

- Given the single editor shows the page "Summer sale"
- Then the merchant can select the viewports mobile, tablet and desktop
- And the single editor shows one preview, and it does not offer a second preview

### ES-SINGLE-EDITOR-010: The preview starts in the same way each time

Rule: R5

- Given the products "Brush" and "Easel" are assigned to the product template "Product Detail Wide"
- And the merchant opened "Product Detail Wide" in the single editor
- And the merchant selected the viewport mobile and the product "Easel"
- When the merchant goes back to the Overview and opens "Product Detail Wide" again
- Then the preview shows the viewport desktop and the product "Brush"

### ES-SINGLE-EDITOR-011: The merchant saves and discards the changes

Rule: R6

- Given the single editor shows "Summer sale", and its headline reads "Summer sale"
- When the merchant changes the headline to "Late summer"
- Then the single editor tells that "Summer sale" has changes that are not saved
- When the merchant discards the changes
- Then the preview shows the headline "Summer sale", and the single editor tells of no changes
- When the merchant changes the headline to "Last chance" and saves
- Then the single editor tells that it saved "Summer sale"
- And the single editor tells of no changes that are not saved

### ES-SINGLE-EDITOR-012: The single editor asks before the merchant loses changes

Rule: R6

- Given the merchant changed the headline of "Summer sale" to "Late summer" and did not save
- When the merchant goes back to the Overview
- Then the single editor asks the merchant to save, to discard or to stay
- When the merchant stays
- Then the single editor shows "Summer sale" with the headline "Late summer"
- When the merchant goes back again and discards
- Then the Overview opens
- When the merchant opens "Summer sale" again
- Then the headline reads "Summer sale"

### ES-SINGLE-EDITOR-014: A viewer sees the item and cannot change it

Rule: R7

- Given Ben has the viewer role of the Experience Studio, and not the editor role
- When Ben opens the page "Summer sale" in the single editor
- Then Ben sees the elements and the preview of "Summer sale"
- And Ben can select the viewport mobile
- And Ben cannot change the headline, add or move an element, or save

### ES-SINGLE-EDITOR-015: The single editor tells when the item does not exist

Rule: R8

- Given a user deleted the page "Old campaign"
- When the merchant opens a link to "Old campaign" in the single editor
- Then the single editor tells the merchant that the item does not exist any more
- And the single editor shows no item
- And the single editor offers the way back to the Overview

### ES-SINGLE-EDITOR-018: The preview starts with the first sales channel and its default language

Rule: R5

- Given a shop with the sales channels "Madame Pinsel AT" and "Madame Pinsel DE"
- And "Madame Pinsel AT" has the languages German and English, and German is its default language
- When the merchant opens the page "Summer sale" in the single editor
- Then the preview shows "Summer sale" in "Madame Pinsel AT" and in German
- When the merchant selects the language English, goes back to the Overview, and opens "Summer sale" again
- Then the preview shows "Summer sale" in "Madame Pinsel AT" and in German

### ES-SINGLE-EDITOR-019: The merchant gets back to the last item

Rule: R9

- Given the workspace "Hero ideas" has a draft of the page "Community"
- And the merchant opened the page "Summer sale" in the single editor
- When the merchant goes to the Overview, and then back to the single editor
- Then the single editor shows "Summer sale"
- When the merchant opens the workspace "Hero ideas", and then goes back to the single editor
- Then the single editor shows "Summer sale", and not "Community"

### ES-SINGLE-EDITOR-020: Without a last item, the single editor asks for an item

Rule: R9

- Given the merchant did not open an item in the single editor before
- When the merchant goes from the Overview to the single editor
- Then the single editor asks the merchant to select an item
- When the merchant selects the page "Inspiration"
- Then the single editor shows "Inspiration"
- Given a user deleted "Inspiration" after that
- When the merchant goes from the Overview to the single editor again
- Then the single editor asks the merchant to select an item

### ES-SINGLE-EDITOR-021: The merchant opens the preview in its own browser tab

Rule: R10

- Given the single editor shows the page "Summer sale" in "Madame Pinsel AT", in English and in the viewport mobile
- When the merchant opens the preview in a new browser tab
- Then a new browser tab shows "Summer sale" in "Madame Pinsel AT", in English and in the viewport desktop
- And the single editor still shows "Summer sale" in the viewport mobile

### ES-SINGLE-EDITOR-022: The preview starts with a landing page of a different sales channel

Rule: R5

- Given a shop with the sales channels "Madame Pinsel AT" and "Madame Pinsel DE"
- And the landing page "Black Week" shows the page "Black Week", and it is only in "Madame Pinsel DE"
- And the landing page "Summer sale" is in "Madame Pinsel AT", and it does not show the page "Black Week"
- When the merchant opens the page "Black Week" in the single editor
- Then the preview shows "Black Week" in "Madame Pinsel AT" with the landing page "Black Week"

### ES-SINGLE-EDITOR-023: The preview does not start with a product that is not active

Rule: R5

- Given the products "Brush" and "Easel" are assigned to the product template "Product Detail Wide"
- And "Brush" is not active
- When the merchant opens "Product Detail Wide" in the single editor
- Then the preview shows "Product Detail Wide" with "Easel"
- Given no category uses the category template "Category Grid"
- And the sales channel has the folder "Campaigns" and the category "Easels"
- When the merchant opens "Category Grid" in the single editor
- Then the preview shows "Category Grid" with "Easels"

### ES-SINGLE-EDITOR-024: After a reload, the single editor asks for an item

Rule: R9

- Given the merchant opened the page "Summer sale" in the single editor
- And the merchant went to the Overview
- When the merchant reloads the Administration, and then goes from the Overview to the single editor
- Then the single editor asks the merchant to select an item

## Out of scope

- The design of the single editor.
  This is what the single editor shows where, how much room each part has, and how the merchant gets to each function.
  It also is the colours, icons, wording and keyboard shortcuts.
- What a save does to an item: the own draft, the publish of one item, and two users who change the same item.
  A save is the same in the single editor and in a workspace (R6), and it needs a spec of its own.
  [Layout workspaces](layout-workspaces.md) describes the drafts.
- What each way to change an item does.
  The ways are the same in the single editor and in a workspace (R3).
  [Layout presets](layout-presets.md) describes the presets.
- How merchants work in a workspace, with more than one item and more than one preview.
  [Layout workspaces](layout-workspaces.md) describes this.
- A way to go from the single editor to a workspace with the same item, or from a workspace to the single editor.
- More than one preview in the single editor (R4).
- Preview options that the single editor keeps for a user or for an item (R5).
- A last item that the single editor keeps for a later visit (R9).
- How merchants rename, copy, delete and label an item.
  [Layout management](layout-management.md) describes this for the Overview.
- The assignment of products or categories in the single editor.
  The merchant assigns in the Overview, as [Layout management](layout-management.md) describes.
  The single editor can offer this at a later stage.
- What the preview shows when it has no sales channel, or no product, category or landing page.
  The preview is the same in the single editor and in a workspace.

## Open questions

None.
