---
id: ES-PREVIEW-TAB
title: Layout preview in a separate tab
status: agreed
links:
  - ../../../src/Administration/Resources/app/administration/src/module/sw-experience-studio
---

# Layout preview in a separate tab

## Goal

While building a layout, merchants want to check and present the page the way shoppers will see it.
Inside the Experience Studio the page shares the screen with the Administration header, the main navigation and the editing tools, and it is shown in a small frame on the canvas.
A merchant who wants to review a page, show it to a colleague or send it to someone for approval needs a view of just the page, at full size, with a link that opens the same view again.

## Business rules

- **R1** A merchant opens the preview of one layout in a new browser tab.
  The merchant opens it from the menu of the layout's frame in the Experience Studio, from the [Single layout editor](layout-single-editor.md), or from the details of the layout in the Overview.
  From a frame, the preview starts with the frame's preview entity and language, and with the sales channel selected in the Experience Studio.
  From the single editor, the preview starts in the same way, with the selections of its preview.
  From the Overview, the preview starts with the sales channel and the preview entity that [Layout overview](layout-overview.md) R11 describes.
  It always starts at Desktop, whatever width the frame shows.
  Why: The tab is opened to look at the page in full size; a narrower width is one click away.
- **R2** The preview tab shows only the page and one toolbar with the preview entity, language, viewport and sales channel.
  The Administration header, the main navigation and every editing tool are hidden.
  Why: The tab is for looking at the page as a shopper would, not for working on it.
- **R3** The preview shows the saved state of the layout.
  Unsaved changes in the Experience Studio are not shown, and saving there does not update an open preview tab until the merchant reloads it.
  A layout that was never saved has no saved state, so the merchant can open its preview tab only after the first save.
  Why: Unsaved changes exist only in the editor of one merchant; previewing changes that are not live yet will come with drafts.
- **R4** The link of the preview tab contains the layout, preview entity, language, viewport and sales channel.
  Reloading the tab, or opening the link as another Administration user with access, shows the same preview.
- **R5** Selections in the preview tab and in the Experience Studio are independent.
  Changing the entity, language, viewport or sales channel in one does not change it in the other.
- **R6** The viewport offers Mobile, Tablet and Desktop.
  Mobile and Tablet show the page as wide as such a device, however wide the browser tab is.
  Desktop shows the page as wide as the browser tab allows, and follows when the merchant resizes the browser window.
- **R7** The selections offer the same choices as a frame in the Experience Studio.
  - The preview entity can only be chosen for layouts whose page type shows an entity, such as a product or category page.
  - The languages are those of the selected sales channel.
  - The sales channels are those with a Storefront.
- **R8** The page behaves like the Storefront, but the preview stays on the previewed page, as in a frame of the Experience Studio.
  Interactive elements such as sliders, tabs and accordions work.
  Clicking a link does not open another page.
  Why: The tab previews one layout, and its toolbar would not describe another page.
- **R9** A selection in the link that can no longer be used falls back on its own, without a notice, and the others are kept.
  - A deleted or missing preview entity falls back to the first entity of the page type.
  - A language that the sales channel does not offer falls back to the sales channel's default language.
  - A deleted or missing sales channel falls back to the first sales channel with a Storefront.
  - An unknown viewport falls back to Desktop.
  A deleted or missing layout shows a "Layout not found" message instead of a preview.
  Why: A link that was sent around should still show the page when a product used for the preview was deleted in the meantime.
- **R10** The preview tab is part of the Administration.
  Opening it needs the same permission as opening the Experience Studio.
  A user without it sees the Administration's missing-permission page and no part of the layout.
  A user who is not logged in goes through the usual Administration login and then sees the preview.
- **R11** When no sales channel with a Storefront exists, the preview tab shows an empty state instead of a preview.
- **R12** The title of the browser tab contains the name of the previewed layout.
  Why: A merchant with several preview tabs open tells them apart by their titles.
- **R13** When the preview cannot be loaded for another reason than a missing layout, the tab says so and lets the merchant try again.
  Why: A merchant must not take a lost connection for a deleted layout.

## Examples

### ES-PREVIEW-TAB-002: The preview tab shows only the page and the preview toolbar

Rule: R2

- Given the preview tab of the layout "Summer Sale" is open
- Then the tab shows the page and one toolbar with the fields preview entity, language, viewport and sales channel
- And the tab shows neither the Administration header, nor the main navigation, nor the element tree, element settings, element picker, undo, redo or save

### ES-PREVIEW-TAB-003: Unsaved changes are not shown in the preview

Rule: R3

- Given the saved heading of the layout "Summer Sale" is "Summer Sale"
- And the merchant changed the heading to "Summer Sale -50%" in the Experience Studio without saving
- When the merchant opens the preview tab of "Summer Sale"
- Then the preview shows the heading "Summer Sale"

### ES-PREVIEW-TAB-004: Saved changes appear after a reload of the preview tab

Rule: R3

- Given the preview tab of the layout "Summer Sale" shows the heading "Summer Sale"
- When the merchant changes the heading to "Summer Sale -50%" in the Experience Studio and saves
- Then the preview tab still shows "Summer Sale"
- And after the merchant reloads the preview tab, it shows "Summer Sale -50%"

### ES-PREVIEW-TAB-005: A reload keeps the selections

Rule: R4

- Given the preview tab of "Summer Sale" shows the category "Winter Boots" in "English" at Tablet width in the sales channel "Storefront"
- When the merchant reloads the tab
- Then it shows "Summer Sale" for "Winter Boots" in "English" at Tablet width in the sales channel "Storefront"

### ES-PREVIEW-TAB-006: A colleague opens the shared link and sees the same preview

Rule: R4

- Given the merchant copies the link of the preview tab that shows "Summer Sale" for "Winter Boots" in "English" at Tablet width in "Storefront"
- And a colleague is logged in to the Administration with permission to open the Experience Studio
- When the colleague opens the link
- Then the colleague sees "Summer Sale" for "Winter Boots" in "English" at Tablet width in "Storefront"

### ES-PREVIEW-TAB-007: Changing a selection in the preview tab does not change the frame

Rule: R5

- Given the frame of "Summer Sale" in the Experience Studio shows the category "Summer Shoes" in "Deutsch"
- And its preview tab is open
- When the merchant selects the category "Winter Boots" and the language "English" in the preview tab
- Then the frame in the Experience Studio still shows "Summer Shoes" in "Deutsch"

### ES-PREVIEW-TAB-008: Changing a selection in the frame does not change the preview tab

Rule: R5

- Given the preview tab of "Summer Sale" shows the viewport Mobile
- When the merchant switches the frame of "Summer Sale" in the Experience Studio to Desktop
- Then the preview tab still shows Mobile

### ES-PREVIEW-TAB-010: A fixed viewport keeps its width in a wider tab

Rule: R6

- Given the preview tab of "Summer Sale" shows the viewport Desktop in a wide browser window
- When the merchant selects the viewport "Mobile"
- Then the page is as wide as on a mobile phone, and narrower than the browser tab
- And when the merchant widens the browser window, the page keeps this width

### ES-PREVIEW-TAB-011: Layouts without a page entity have no entity selection

Rule: R7

- Given the shop page layout "About us", which does not show a product or category
- When the merchant opens its preview tab
- Then the toolbar has no preview entity field
- And it has the fields language, viewport and sales channel

### ES-PREVIEW-TAB-012: The language choices follow the sales channel

Rule: R7

- Given the sales channel "Storefront" offers "English" and "Deutsch", and the sales channel "Storefront CH" offers "Deutsch" and "Français"
- And the preview tab of "Summer Sale" shows "Deutsch" in "Storefront"
- When the merchant selects the sales channel "Storefront CH"
- Then the language field offers "Deutsch" and "Français"

### ES-PREVIEW-TAB-013: Interactive elements work as in the Storefront

Rule: R8

- Given the layout "Summer Sale" contains an image slider with three images
- When the merchant clicks the slider's next arrow in the preview tab
- Then the slider shows the second image

### ES-PREVIEW-TAB-015: A deleted preview entity falls back and keeps the other selections

Rule: R9

- Given a link to the preview of "Summer Sale" for the category "Winter Boots" in "English" at Tablet width in "Storefront"
- And the category "Winter Boots" was deleted
- When the merchant opens the link
- Then the preview shows "Summer Sale" for the first category in "English" at Tablet width in "Storefront"
- And no notice about the fallback is shown

### ES-PREVIEW-TAB-016: A language the sales channel does not offer falls back to its default language

Rule: R9

- Given a link to the preview of "Summer Sale" in "Français" in the sales channel "Storefront"
- And "Storefront" offers "English" as default language and "Deutsch", but not "Français"
- When the merchant opens the link
- Then the preview shows "Summer Sale" in "English" in "Storefront"

### ES-PREVIEW-TAB-017: A deleted sales channel falls back to the first sales channel with a Storefront

Rule: R9

- Given a link to the preview of "Summer Sale" in the sales channel "Storefront Spring Campaign"
- And "Storefront Spring Campaign" was deleted, and "Storefront" is the first sales channel with a Storefront
- When the merchant opens the link
- Then the preview shows "Summer Sale" in "Storefront"

### ES-PREVIEW-TAB-018: A deleted layout shows a message instead of a preview

Rule: R9

- Given a link to the preview of the layout "Summer Sale"
- And "Summer Sale" was deleted
- When the merchant opens the link
- Then the tab shows "Layout not found" and no page

### ES-PREVIEW-TAB-019: A user without access to the Experience Studio cannot open the preview

Rule: R10

- Given a user who is logged in to the Administration without permission to view the Experience Studio
- When the user opens a link to the preview of "Summer Sale"
- Then the user sees the Administration's missing-permission page
- And no part of "Summer Sale" is shown

### ES-PREVIEW-TAB-020: Clicking a link keeps the previewed page

Rule: R8

- Given the preview tab shows the layout "Summer Sale" for the category "Summer Shoes" with the product "Beach Sandal"
- When the merchant clicks "Beach Sandal"
- Then the preview tab still shows "Summer Sale" for the category "Summer Shoes"
- And no other browser tab opens

### ES-PREVIEW-TAB-021: A user who is not logged in sees the preview after logging in

Rule: R10

- Given a user with permission to view the Experience Studio who is not logged in to the Administration
- When the user opens a link to the preview of "Summer Sale" for "Winter Boots" in "English" at Tablet width in "Storefront"
- Then the Administration login is shown
- And after logging in, the user sees "Summer Sale" for "Winter Boots" in "English" at Tablet width in "Storefront", without the Administration header and main navigation

### ES-PREVIEW-TAB-022: Without a sales channel with a Storefront, an empty state is shown

Rule: R11

- Given the shop has only the sales channel "Headless", which has no Storefront
- When the merchant opens the preview tab of "Summer Sale"
- Then the tab shows an empty state instead of the page
- And the sales channel field offers no sales channel

### ES-PREVIEW-TAB-023: The browser tab title names the layout

Rule: R12

- Given the layouts "Summer Sale" and "About us" are open in two preview tabs
- Then the title of one browser tab contains "Summer Sale" and the title of the other contains "About us"

### ES-PREVIEW-TAB-025: Desktop follows the width of the browser tab

Rule: R6

- Given the preview tab of "Summer Sale" shows the viewport Mobile in a wide browser window
- When the merchant selects the viewport "Desktop"
- Then the page is as wide as the browser tab allows
- And when the merchant narrows the browser window, the page gets narrower with it

### ES-PREVIEW-TAB-026: The frame menu opens the preview in a new tab at Desktop with the frame's selections

Rule: R1

- Given the category page layout "Summer Sale" is open in a frame in the Experience Studio
- And the frame shows the category "Summer Shoes" in "Deutsch" at Mobile width, and the sales channel "Storefront" is selected
- When the merchant chooses "Open preview in new tab" in the frame's menu
- Then a new browser tab opens and shows "Summer Sale" for the category "Summer Shoes" in "Deutsch" at Desktop in the sales channel "Storefront"
- And the Experience Studio tab stays open unchanged

### ES-PREVIEW-TAB-027: The details of the Overview open the preview in a new tab

Rule: R1

- Given the merchant selected the layout "Summer Sale" in the Overview
- When the merchant opens the preview from the details of "Summer Sale"
- Then a new browser tab opens and shows the preview of "Summer Sale"
- And the Overview stays open and still shows the details of "Summer Sale"

### ES-PREVIEW-TAB-028: A layout that was never saved has no preview tab yet

Rule: R3

- Given the merchant created the layout "Winter Sale" in the Experience Studio and has not saved it
- Then the merchant cannot open the preview of "Winter Sale" in a new tab from its frame
- And the merchant learns that the layout must be saved first
- When the merchant saves "Winter Sale"
- Then the merchant can open its preview in a new tab

### ES-PREVIEW-TAB-029: A preview that cannot be loaded offers to try again

Rule: R13

- Given the preview tab of "Summer Sale" is opened while the connection to the shop is lost
- Then the tab says that the preview could not be loaded, and not that the layout was not found
- When the connection is back and the merchant tries again
- Then the tab shows the preview of "Summer Sale"

### ES-PREVIEW-TAB-030: An unknown viewport falls back to Desktop

Rule: R9

- Given a link to the preview of "Summer Sale" in "Deutsch" in the sales channel "Storefront" with the viewport "Widescreen"
- And the preview tab offers only the viewports Mobile, Tablet and Desktop
- When the merchant opens the link
- Then the preview shows "Summer Sale" at Desktop in "Deutsch" in "Storefront"

## Out of scope

- Previewing unsaved changes or drafts; this comes with the draft system, and then as [Layout overview](layout-overview.md) R11 describes.
- Updating an open preview tab automatically after a save.
- Editing the layout, selecting elements or jumping to an element in the Experience Studio from the preview tab.
- Previewing a whole workspace or several layouts in one tab.
- Opening the preview from places other than a frame's menu, the single editor and the Overview.
- Custom viewport widths, and a fixed desktop width.
- The design of the preview tab, such as the frame around the page and the exact widths of the viewports.
- Access for people without an Administration account, such as a public preview link for external reviewers.
- Navigating from the previewed page to other pages of the Storefront.
- Extension points for apps and plugins in the preview toolbar or the preview tab.

## Open questions

None.
