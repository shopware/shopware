---
id: ES-MANAGE
title: Layout management
status: agreed
links:
  - https://github.com/shopware/shopware/issues/23856
  - https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md
  - https://github.com/shopware/shopware/pull/20729
  - ../../../src/Core/Framework/ContentSystem/Adapter/docs/entity-rendering.md
  - layout-overview.md
  - layout-workspaces.md
---

# Layout management

## Goal

Merchants need to keep their templates and pages in order.
They create, rename, copy and delete them.
They select the default template, and they select the products or categories that use a template.
They also take pages offline and add labels.
Merchants need to do these tasks in the Overview, without the editor.
Before a merchant confirms a change, the merchant needs to know which products, categories or pages it changes.

[Layout overview](layout-overview.md) describes how merchants find and open items.
It also defines the terms that this spec uses.

## Terms

- **Assign**: to select a product or a category that uses a template.
- **Label**: a name and a colour that merchants add to items.
  Labels are only for items, and they are not the tags of products, customers or orders.
- **Offline**: none of the landing pages of a page is active.
  A page is **online** when at least one of its landing pages is active.
  Offline and online tell nothing about the status of the page.
- **Publish**: to make the changes of a draft the published version of an item.
  Publish tells nothing about the landing pages of a page.

## Business rules

- **R1** Each item has the same actions in the grid, in the table and in its details.
  The Overview does not show an action that is not possible for an item.
  Delete is the exception: the Overview shows it, but the merchant cannot use it, and the Overview gives the reason.
  Why: Merchants learn one set of actions, and they must know why they cannot delete an item.
- **R2** The merchant creates an item of the kind of the current view: a page, a product template or a category template.
  In each other view, the merchant first selects the kind: in All, in Unused, in a saved view and in the view of a label.
  The new item gets nothing from the view, for example no label.
  The list of a workspace is different: the new item is in this workspace, as [Layout workspaces](layout-workspaces.md) describes.
  For a template, the Overview asks only for the name.
  For a page, the Overview also asks for the URL and the sales channels.
  The merchant enters one URL, and it is the URL in the default language of the shop.
  Spaces at the start and at the end of the URL are not part of the URL.
  Each other language uses this URL until a user sets a different one in the settings for landing pages.
  The Overview then opens the new item in the editor.
  The new item is a draft, and it shows the status **Draft** until a user publishes it.
  With a new page, the Overview also creates a landing page that shows the page.
  This landing page has the name, the URL and the sales channels that the merchant entered.
  It is inactive, so the page is offline until the merchant puts it online.
  Why: Shoppers open a page through its landing page, so a page without a landing page can never go online.
- **R3** The merchant can rename each item in the Overview, also a default template.
  A default template stays the default after the merchant renames it.
  A rename changes only the name of the item.
  The landing pages of a page keep their names and their URLs.
  Why: A default template is a template that a merchant created and named, and each template can become the default.
- **R4** The merchant can copy an item.
  The copy is a new item, so it shows the status **Draft** until a user publishes it.
  The copy has the content of the published version of the original item.
  It does not have the unpublished changes, and the Overview tells the merchant so when the original item has such changes.
  When the original item was never published, the copy has the content of its draft.
  The name of the copy is the name of the original item with "(Copy)" at the end.
  When an item with this name exists already, the Overview adds a number, for example "(Copy 2)".
  Nothing uses the copy: it is not the default, and it has no assignments.
  A copy of a page has no landing page.
  A copy from the list of a workspace is in this workspace, and each other copy is in no workspace.
  [Layout workspaces](layout-workspaces.md) describes this.
- **R5** The merchant can make a template the default for its kind.
  The template then is the default for all sales channels.
  A sales channel that has its own default keeps it.
  The Overview first tells that each product or category without a template of its own changes to this template.
  The Overview does not count them, because a large shop can have millions of them.
  The Overview names each sales channel that keeps its own default.
  The merchant confirms or cancels.
  After the merchant confirms, the previous default is not the default.
  The merchant cannot remove the default, only replace it with a different template, and the Overview says so.
  The merchant cannot make a template that was never published the default.
  The Overview shows the setting as locked, and tells the merchant to publish the template first.
  Why: The default is for each product without a template of its own, so shoppers need its published version at once.
- **R6** The details of a template list the products or categories that are assigned to it.
  The merchant changes the assignments in the details.
  When the merchant assigns a product or category of a different template, it changes to this template.
  An assignment is for all sales channels.
  When a product or category has a different template in one sales channel, it keeps that template there, and the details say so.
  The merchant can also assign products or categories to a template that was never published.
  Until a user publishes this template, the storefront shows these products or categories as before.
  When a user publishes the template, they change to it.
  The details tell the merchant that the assignments start when the template is published.
  Until then, the details of the previous template still list these products or categories.
  They tell to which template each of them changes.
  Why: Merchants prepare a template for a campaign, assign its products, and publish it when the campaign starts.
- **R7** Before the Overview deletes an item, it asks the merchant to confirm.
  It tells the merchant that the delete removes the item from all sales channels.
  When the item has unpublished changes, the Overview also tells that the delete removes these changes.
  When workspaces have a draft of the item, the Overview names them, as [Layout workspaces](layout-workspaces.md) describes.
  Why: All users share the drafts, so the merchant can delete changes that a different user made.
- **R8** When products, categories or landing pages are assigned to the item, the Overview tells how many.
  The number includes products and categories that use a template in only one sales channel, and the delete removes these assignments too.
  The merchant then confirms or cancels.
  When the merchant confirms, the Overview deletes the item and its assignments.
  When a default template exists for their kind, the products and categories then use it.
  When no default template exists, the Overview tells the merchant before the delete.
  It tells that the products or categories then use no template, and that the storefront shows them as before they got a template.
  The merchant can still delete the template.
  When the merchant cancels, the item and its assignments stay.
  When landing pages show a page, the Overview tells the merchant how many landing pages show it.
  The merchant can delete the page together with these landing pages, or cancel.
  The merchant cannot delete the page and keep its landing pages.
  A landing page that also shows a different page stays, for all sales channels or in a single sales channel.
  The delete removes the page from it.
  The sales channels that showed the page then show the different page for all sales channels, or no page when the landing page has none for all sales channels.
  A landing page that has a Shopping Experiences layout stays too.
  The delete removes the page from it, and it then shows its Shopping Experiences layout.
  The Overview tells the merchant how many landing pages the delete deletes, and how many stay and show something else.
  Why: The delete changes what shoppers see on each page that used the item, so the merchant must know how many pages change.
  A landing page without its page has nothing to show to shoppers.
  A landing page that still has a different page, or a Shopping Experiences layout, has something to show, and the merchant did not ask to delete it.
- **R9** The merchant cannot delete a default template.
  The Overview tells the merchant to make a different template the default first.
  This is also true for a template that is the default in only one sales channel, and the Overview names the sales channel.
  Why: Each product or category without a template of its own needs the default.
- **R10** The merchant can take a page offline and put it online again.
  Take offline sets all active landing pages of the page to inactive.
  Put online sets all landing pages of the page to active.
  The settings of the landing pages show the same.
  When one landing page shows the page, the change applies immediately, and the Overview does not ask the merchant to confirm.
  When more than one landing page shows the page, the Overview first tells which landing pages change.
  The merchant then confirms or cancels.
  Take offline and put online change only the landing pages.
  They do not publish a draft, and they do not change the status of the page.
  A user can publish a page that is offline, and the merchant can put a page online that was never published.
  Shoppers can open a page only when it has a published version and is online.
  The merchant cannot take a template offline.
  A page without a landing page has no action to put it online, and the Overview tells that the page has no landing page.
  Why: The merchant sees one page, but the action changes more than one landing page.
- **R11** After each action, the Overview tells the merchant the result.
  When an action fails, the Overview tells which action failed and for which item, and it gives the reason when it knows the reason.
  An action that fails changes nothing: the item, its assignments and its landing pages are the same as before.
  An action that changes more than one thing does all of its changes or none of them.
  The label for more than one item is the exception: the Overview tells how many items got the label and how many did not.
  When a different user changed or deleted the item in the meantime, the Overview says so and shows the current list.
  Why: After a failed action, the merchant must know the state of the shop, and a page without its landing pages must not stay.
- **R12** The Overview does not show an action when the merchant does not have the permission for it.
  When the merchant does not have the permission to change a setting, the Overview shows the setting as locked and gives the reason.
  The roles of the Experience Studio allow these actions:
  - **Viewer**: see the Overview and the details, open an item in the editor, and preview.
  - **Editor**: rename, change labels, assign products and categories, take a page offline and put it online.
  - **Creator**: create and copy an item.
  - **Deleter**: delete an item.

  These roles are enough for the landing page of a page: a creator creates a page with its landing page, and a deleter deletes a page with this landing page.
  To delete a page together with a landing page that the Overview did not create with it, a user also needs the permission to delete landing pages.
  The roles of the Experience Studio do not allow to create or delete any other landing page.
  A deleter deletes an item with its assignments, but only an editor changes the assignments of the other items.
  To make a template the default, a user needs the editor role and the permission for the system settings.
  Why: A new default changes each product or category without a template of its own.
  The landing pages of the shop are not part of the Experience Studio, so its roles must not allow to create or delete them.
  An assignment decides what shoppers see on a product, category or landing page, so only the role that assigns may change it.
  An editor can let any landing page show only a page of the editor's choice, so the delete of a page must not decide by the assignments alone which landing pages a deleter may delete.
- **R13** A label has a name and a colour.
  All users of the shop share the same labels.
  The labels are only for items of the Overview.
  They are not the tags that products, customers and orders have.
  Why: When the merchant deletes a label in the Overview, no product, customer or order must lose a tag.
  An item can have more than one label.
  The merchant can create a label while adding a label to an item.
- **R14** The merchant can create, change and delete labels in the Overview.
  When the merchant deletes a label, the Overview removes it from all items and from all saved views.
- **R15** The merchant can select more than one item and add a label to all selected items.
  When the merchant selects a different view, the Overview clears the selection.
  The merchant can select only a limited number of items at once.
  When the merchant reaches the limit, the Overview tells the merchant how many items can be selected, and does not select more.
  The merchant can also add the selected items to a workspace, as [Layout workspaces](layout-workspaces.md) describes.
  The merchant cannot delete or publish the selected items in one action.
  The publish of a workspace publishes more than one item, as [Layout workspaces](layout-workspaces.md) describes.
  Why: The merchant learns about the limit while selecting, and does not lose the selection to an action that fails.
- **R16** The name of an item has at least one character that is not a space, and a name has a maximum length.
  Spaces at the start and at the end of a name are not part of the name.
  Two items cannot have the same name, and upper and lower case do not make two names different.
  When the merchant creates or renames an item with a name that breaks these rules, the Overview does not accept it and gives the reason.
  When the name is too long, the reason names the maximum length.
  Why: Merchants tell items apart by their names, for example when they select a template for a product.
  A merchant who pastes a name often pastes a space with it, and two names that differ only in such a space look the same in the list.

## Examples

### ES-MANAGE-001: An item has the same actions in the grid, the table and the details

Rule: R1

- Given the product template "Product Detail Wide" is not the default
- When the merchant opens its actions in the grid, in the table or in its details
- Then each of the three places has the actions edit design, preview, rename and copy
- And each has the actions assign products, use as default for products, and delete

### ES-MANAGE-002: A page has the action take offline, but no template actions

Rules: R1, R10

- Given the page "Summer sale" is online
- When the merchant opens its actions
- Then the actions are edit design, preview, rename, copy, take offline and delete
- And the actions do not include assign and use as default

### ES-MANAGE-003: A new page opens in the editor as a draft

Rule: R2

- Given the merchant opened Pages
- When the merchant creates a page with the name "Winter sale", the URL "winter-sale" and the sales channel "Madame Pinsel DE"
- Then the editor opens "Winter sale"
- When the merchant goes back to the Overview
- Then Pages lists "Winter sale" with the status **Draft**

### ES-MANAGE-043: A new page gets its landing page

Rules: R2, R10

- Given the merchant opened Pages
- When the merchant creates a page with the name "Winter sale", the URL "winter-sale" and the sales channel "Madame Pinsel DE"
- Then the settings for landing pages show the landing page "Winter sale"
- And this landing page has the URL "winter-sale" and the sales channel "Madame Pinsel DE", and it is inactive
- And the URL is "winter-sale" in each language of "Madame Pinsel DE"
- And this landing page shows the page "Winter sale"
- And shoppers cannot open "Winter sale"
- And the actions of the page "Winter sale" include put online

### ES-MANAGE-004: In All, the merchant selects the kind of a new item

Rule: R2

- Given the merchant opened All
- When the merchant creates an item
- Then the Overview asks for the kind: product template, category template or page
- When the merchant selects category template and enters the name "Sale category"
- Then the editor opens the category template "Sale category"

### ES-MANAGE-032: In the view of a label, the merchant selects the kind of a new item

Rules: R2, R11

- Given the merchant opened the view of the label "Legal"
- When the merchant creates an item
- Then the Overview asks for the kind: product template, category template or page
- When the merchant selects page, and enters the name "Imprint", a URL and a sales channel
- Then the editor opens the page "Imprint"
- When the merchant goes back to the Overview
- Then the page "Imprint" does not have the label "Legal", and the view of "Legal" does not list it
- And the Overview tells the merchant that it created "Imprint"

### ES-MANAGE-025: The Overview lists a renamed item with its new name

Rule: R3

- Given the page "Summer sale"
- When the merchant starts to rename it
- Then the Overview shows the current name "Summer sale" for the merchant to change
- When the merchant changes the name to "Summer sale 2027" and confirms
- Then the Overview lists the item as "Summer sale 2027"

### ES-MANAGE-045: A rename of a page does not change its landing page

Rule: R3

- Given the landing page "Summer sale" with the URL "summer-sale" shows the page "Summer sale"
- When the merchant renames the page to "Summer sale 2027"
- Then the Overview lists the page as "Summer sale 2027"
- And the settings for landing pages show the landing page "Summer sale" with the URL "summer-sale"
- And shoppers open the page with the same URL as before

### ES-MANAGE-006: The merchant can rename a default template

Rule: R3

- Given "Product Detail" is the default for products, and 180 products have no template of their own
- When the merchant renames it to "Product Detail Standard"
- Then the Overview lists the item as "Product Detail Standard"
- And "Product Detail Standard" is the default for products
- And the storefront shows the 180 products with "Product Detail Standard"

### ES-MANAGE-007: Nothing uses a copy of the default template

Rules: R4, R11

- Given "Product Detail" is the default for products, and 7 products are assigned to it
- When the merchant copies it
- Then Product templates lists the copy "Product Detail (Copy)"
- And the copy shows the status **Draft**
- And the copy is not the default, and it shows that it is not used
- And the Overview tells the merchant that it added the copy
- And "Product Detail" is the default and has its 7 assigned products

### ES-MANAGE-031: A copy has the published version of the original item

Rule: R4

- Given the published version of the page "Summer sale" has the headline "Summer"
- And a user changed the headline to "Late summer" and did not publish the change
- When the merchant copies "Summer sale"
- Then the copy shows the status **Draft**, and its headline is "Summer"
- And the Overview tells the merchant that the copy does not have the unpublished changes
- And "Summer sale" keeps its unpublished changes
- Given the merchant never published the page "Winter sale", and its headline is "Winter"
- When the merchant copies "Winter sale"
- Then the headline of the copy is "Winter"

### ES-MANAGE-033: A second copy gets a number, and two items cannot have the same name

Rules: R3, R4, R16

- Given the pages "Summer sale" and "Summer sale (Copy)"
- When the merchant copies "Summer sale"
- Then Pages lists the copy "Summer sale (Copy 2)"
- When the merchant renames "Summer sale (Copy 2)" to "summer sale"
- Then the Overview does not accept the name, and tells the merchant that an item with this name exists
- And Pages lists "Summer sale (Copy 2)"
- When the merchant creates a page with the name "Summer Sale"
- Then the Overview does not create a page, and tells the merchant that an item with this name exists

### ES-MANAGE-034: The Overview does not accept an empty name

Rules: R2, R3, R16

- Given the page "Summer sale"
- When the merchant renames it and enters only spaces
- Then the Overview does not accept the name, and tells the merchant that an item needs a name
- And the Overview lists the item as "Summer sale"
- When the merchant creates a page and enters no name
- Then the Overview does not create a page

### ES-MANAGE-047: Spaces around a name or a URL are not part of it

Rules: R2, R3, R16

- Given the page "Summer sale"
- When the merchant creates a page with the name " Summer sale "
- Then the Overview does not create a page, and tells the merchant that an item with this name exists
- When the merchant creates a page with the name " Autumn sale " and the URL " autumn-sale "
- Then Pages lists "Autumn sale"
- And its landing page has the URL "autumn-sale"
- When the merchant renames "Autumn sale" to "Autumn sale 2026 "
- Then Pages lists "Autumn sale 2026"

### ES-MANAGE-044: A copy of a page has no landing page

Rules: R4, R10

- Given an active landing page shows the page "Summer sale"
- When the merchant copies "Summer sale"
- Then no landing page shows "Summer sale (Copy)", and Unused lists it
- And the actions of "Summer sale (Copy)" do not include put online
- And the Overview tells that "Summer sale (Copy)" has no landing page
- And shoppers can open "Summer sale" as before

### ES-MANAGE-008: A new default tells which products change

Rule: R5

- Given "Product Detail" is the default for products, and 180 products have no template of their own
- When the merchant makes "Product Detail Wide" the default for products
- Then the Overview tells the merchant that each product without a template of its own changes to "Product Detail Wide"
- And the Overview does not show a number of products
- And the Overview asks the merchant to confirm
- When the merchant confirms
- Then "Product Detail Wide" is the default, and "Product Detail" is not
- When the merchant cancels instead
- Then "Product Detail" stays the default

### ES-MANAGE-009: The merchant can only replace the default

Rule: R5

- Given "Product Detail" is the default for products
- When the merchant opens its details
- Then the merchant cannot remove the default from "Product Detail"
- And the Overview tells the merchant to make a different template the default
- And the actions of "Product Detail" do not include use as default for products

### ES-MANAGE-030: A never-published template cannot become the default

Rule: R5

- Given the merchant created the product template "Christmas Special" and never published it
- When the merchant opens its details
- Then the details show the default setting as locked
- And the Overview tells the merchant to publish the template first
- When a user publishes "Christmas Special"
- Then the merchant can make "Christmas Special" the default for products

### ES-MANAGE-040: A new default does not change a sales channel that has its own default

Rule: R5

- Given a shop with 10 products and the sales channels "Madame Pinsel" and "Madame Pinsel B2B"
- And no product has a template of its own
- And "Product Detail" is the default for products
- And "Product Detail B2B" is the default for products only in "Madame Pinsel B2B"
- When the merchant makes "Product Detail Wide" the default for products
- Then the Overview tells the merchant that each product without a template of its own changes to "Product Detail Wide"
- And the Overview tells that "Madame Pinsel B2B" keeps "Product Detail B2B"
- When the merchant confirms
- Then "Madame Pinsel" shows the 10 products with "Product Detail Wide"
- And "Madame Pinsel B2B" shows the 10 products with "Product Detail B2B"
- And "Product Detail B2B" is the default in "Madame Pinsel B2B"

### ES-MANAGE-041: An assignment does not change the template of a single sales channel

Rules: R6, R8

- Given the product "Easel" is assigned to "Product Detail Compact" only in "Madame Pinsel B2B"
- When the merchant assigns "Easel" to "Product Detail Wide"
- Then "Madame Pinsel" shows "Easel" with "Product Detail Wide"
- And "Madame Pinsel B2B" shows "Easel" with "Product Detail Compact"
- And the details of "Product Detail Wide" tell that "Easel" has a different template in "Madame Pinsel B2B"
- When the merchant deletes "Product Detail Compact"
- Then the Overview tells the merchant that 1 product is assigned to it
- When the merchant confirms
- Then "Madame Pinsel B2B" shows "Easel" with "Product Detail Wide"

### ES-MANAGE-010: An assigned product changes from its previous template

Rule: R6

- Given the product "Ida Wallpaper" is assigned to "Product Detail Wide"
- And the product "Pinsel Pro Brush" is assigned to "Product Detail Old"
- When the merchant opens the details of "Product Detail Wide"
- Then the details list the product "Ida Wallpaper"
- When the merchant also assigns "Pinsel Pro Brush"
- Then "Product Detail Wide" shows the usage 2 products
- And "Product Detail Old" shows that it is not used

### ES-MANAGE-029: The assignments of a never-published template start with the publish

Rule: R6

- Given the merchant created the product template "Christmas Special" and never published it
- And the product "Advent Calendar" is assigned to "Product Detail Wide"
- And the product "Gift Box" has no template of its own, and "Product Detail" is the default for products
- When the merchant assigns "Advent Calendar" and "Gift Box" to "Christmas Special"
- Then the details of "Christmas Special" list the two products
- And the details tell that the assignments start when the template is published
- And the storefront shows "Advent Calendar" with "Product Detail Wide" and "Gift Box" with "Product Detail"
- And the details of "Product Detail Wide" list "Advent Calendar", and tell that it changes to "Christmas Special"
- When a user publishes "Christmas Special"
- Then the storefront shows "Advent Calendar" and "Gift Box" with "Christmas Special"

### ES-MANAGE-011: The merchant deletes an unused page

Rule: R7

- Given no landing page shows the page "Black Week"
- When the merchant deletes it
- Then the Overview asks the merchant to confirm the delete of "Black Week"
- And the Overview tells the merchant that the delete removes it from all sales channels
- When the merchant confirms
- Then the Overview does not list "Black Week"

### ES-MANAGE-039: The delete tells when the item has unpublished changes

Rule: R7

- Given no landing page shows the pages "Black Week" and "Old campaign"
- And Ben changed "Black Week" and did not publish the change
- And "Old campaign" has no unpublished changes
- When Anna deletes "Black Week"
- Then the Overview tells Anna that the delete also removes the unpublished changes of "Black Week"
- When Anna deletes "Old campaign"
- Then the Overview asks Anna to confirm, and tells nothing about unpublished changes

### ES-MANAGE-012: The delete of a used template removes its assignments

Rule: R8

- Given 68 products are assigned to "Product Detail Wide", and "Product Detail" is the default for products
- When the merchant deletes "Product Detail Wide"
- Then the Overview tells the merchant that 68 products are assigned to it
- When the merchant confirms
- Then the Overview does not list "Product Detail Wide"
- And the storefront shows the 68 products with "Product Detail"
- And "Product Detail" shows that it is the default, and the products assigned to it stay the same

### ES-MANAGE-013: When the merchant cancels the delete, the template and its assignments stay

Rule: R8

- Given 68 products are assigned to "Product Detail Wide"
- When the merchant deletes it, and then cancels
- Then the Overview lists "Product Detail Wide" with the usage 68 products

### ES-MANAGE-026: The delete of a template tells when no default exists

Rule: R8

- Given no default exists for products
- And 12 products are assigned to the product template "Product Detail Wide"
- When the merchant deletes "Product Detail Wide"
- Then the Overview tells the merchant that 12 products are assigned to it
- And the Overview tells that these products then use no template
- And the Overview tells that the storefront shows them as before they got a template
- When the merchant confirms
- Then the Overview does not list "Product Detail Wide"
- And the storefront shows the 12 products as before they got a template

### ES-MANAGE-027: The delete of a used page also deletes its landing pages

Rule: R8

- Given the landing pages "Summer sale DE" and "Summer sale AT" show the page "Summer sale"
- When the merchant deletes "Summer sale"
- Then the Overview tells the merchant that 2 landing pages show "Summer sale"
- And the Overview offers to delete the page together with the 2 landing pages, or to cancel
- And the Overview does not offer to delete only the page
- When the merchant cancels
- Then the Overview lists "Summer sale", and the 2 landing pages stay
- When the merchant deletes "Summer sale" again and confirms
- Then the Overview does not list "Summer sale"
- And the landing pages "Summer sale DE" and "Summer sale AT" do not exist

### ES-MANAGE-048: A landing page that shows a different page for all sales channels stays

Rule: R8

- Given the landing page "Summer sale" shows the page "Summer sale" for all sales channels, and the page "Austria special" in the sales channel "Austria"
- And the landing page "Austria offers" shows only the page "Austria special"
- When the merchant deletes "Austria special"
- Then the Overview tells the merchant that the delete deletes 1 landing page
- And the Overview tells the merchant that 1 landing page stays and shows a different page
- When the merchant confirms
- Then the landing page "Austria offers" does not exist
- And the landing page "Summer sale" shows the page "Summer sale" in all sales channels, also in "Austria"

### ES-MANAGE-053: A landing page that shows a different page in a single sales channel stays

Rule: R8

- Given the landing page "Summer sale" shows the page "Summer DE" in the sales channel "Madame Pinsel DE", and the page "Summer AT" in the sales channel "Austria"
- And "Summer sale" shows no page for all sales channels, and it has no Shopping Experiences layout
- When the merchant deletes "Summer DE"
- Then the Overview offers to delete only the page, or to cancel
- And the Overview tells the merchant that 1 landing page stays and shows a different page
- When the merchant confirms
- Then the landing page "Summer sale" shows the page "Summer AT" in "Austria"
- And "Summer sale" shows no page in "Madame Pinsel DE"

### ES-MANAGE-050: A landing page with a Shopping Experiences layout stays

Rule: R8

- Given the landing page "Spring campaign" has the Shopping Experiences layout "Spring layout"
- And "Spring campaign" shows the page "Spring special" for all sales channels
- When the merchant deletes "Spring special"
- Then the Overview tells the merchant that 1 landing page stays and shows something else
- When the merchant confirms
- Then the landing page "Spring campaign" exists, and it shows the Shopping Experiences layout "Spring layout"

### ES-MANAGE-014: The merchant cannot delete a default template

Rules: R1, R9

- Given "Product Detail" is the default for products
- When the merchant opens its actions
- Then the actions show delete, but the merchant cannot use it
- And the Overview tells the merchant that a default template cannot be deleted
- And the Overview tells the merchant to make a different template the default first

### ES-MANAGE-042: The merchant cannot delete the default of a single sales channel

Rule: R9

- Given "Product Detail B2B" is the default for products only in "Madame Pinsel B2B"
- When the merchant opens the actions of "Product Detail B2B"
- Then the actions show delete, but the merchant cannot use it
- And the Overview tells the merchant that the template is the default in "Madame Pinsel B2B"

### ES-MANAGE-015: The merchant takes a page offline and puts it online again

Rule: R10

- Given one landing page shows the page "Summer sale", and this landing page is active
- And "Summer sale" has no unpublished changes
- When the merchant takes it offline
- Then the Overview does not ask the merchant to confirm
- And shoppers cannot open "Summer sale", and Unused lists it
- And the settings of the landing page show it as inactive
- And "Summer sale" keeps the status **Published**
- And its actions include put online and do not include take offline
- When the merchant puts it online
- Then shoppers can open "Summer sale" again, and Unused does not list it

### ES-MANAGE-028: Take offline and put online change all landing pages of a page

Rule: R10

- Given the landing pages "Black Week DE", "Black Week AT" and "Black Week Outlet" show the page "Black Week"
- And "Black Week DE" and "Black Week AT" are active, and "Black Week Outlet" is inactive
- When the merchant opens the actions of "Black Week"
- Then the actions include take offline and do not include put online
- When the merchant takes "Black Week" offline
- Then the Overview tells that "Black Week DE" and "Black Week AT" become inactive, and asks the merchant to confirm
- When the merchant cancels
- Then "Black Week DE" and "Black Week AT" are active
- When the merchant takes "Black Week" offline again and confirms
- Then none of the three landing pages is active, and Unused lists "Black Week"
- When the merchant puts "Black Week" online
- Then the Overview tells that all three landing pages become active, and asks the merchant to confirm
- When the merchant confirms
- Then "Black Week DE", "Black Week AT" and "Black Week Outlet" are active

### ES-MANAGE-037: A failed delete changes nothing

Rules: R8, R11

- Given the landing pages "Summer sale DE" and "Summer sale AT" show the page "Summer sale"
- And the delete of "Summer sale AT" is not possible
- When the merchant deletes "Summer sale" together with its landing pages
- Then the Overview tells the merchant that the delete of "Summer sale" failed
- And the Overview lists "Summer sale"
- And the landing pages "Summer sale DE" and "Summer sale AT" exist and show "Summer sale"

### ES-MANAGE-038: The Overview tells when a different user deleted the item

Rules: R11, R15

- Given Anna and Ben opened Pages, and the list shows "Colour family" and "Inspiration"
- When Ben deletes "Inspiration"
- And Anna renames "Inspiration" to "Ideas"
- Then the Overview tells Anna that "Inspiration" does not exist any more
- And the list of Anna does not show "Inspiration"
- Given Anna selected "Colour family" and "Community", and Ben then deleted "Community"
- When Anna adds the label "Legal" to the selection
- Then "Colour family" has the label "Legal"
- And the Overview tells Anna that 1 item got the label and 1 item did not

### ES-MANAGE-046: Publish and put online do not depend on each other

Rule: R10

- Given the merchant never published the pages "Winter sale" and "Spring sale"
- And each page has one landing page, and both landing pages are inactive
- When a user publishes "Winter sale"
- Then "Winter sale" shows **Published**, and its landing page is inactive
- And shoppers cannot open "Winter sale"
- When the merchant puts "Winter sale" online
- Then shoppers can open "Winter sale"
- When the merchant puts "Spring sale" online
- Then the landing page of "Spring sale" is active, and "Spring sale" shows **Draft**
- And shoppers cannot open "Spring sale"
- When a user publishes "Spring sale"
- Then shoppers can open "Spring sale"

### ES-MANAGE-016: A user with only the view permission gets no actions that change an item

Rule: R12

- Given the role of a user allows only to view the Experience Studio
- When the user opens the actions of "Product Detail Wide"
- Then the actions are only edit design and preview
- And the details show the default setting as locked, with the reason

### ES-MANAGE-035: Each role allows its own actions

Rule: R12

- Given Ben has the roles viewer and editor of the Experience Studio, and no permission for the system settings
- When Ben opens the actions of the product template "Product Detail Wide"
- Then the actions include rename and assign products
- And the actions do not include copy, delete and use as default for products
- And the details show the default setting as locked, with the reason
- Given Anna also has the roles creator and deleter, and the permission for the system settings
- When Anna opens the actions of "Product Detail Wide"
- Then the actions also include copy, delete and use as default for products

### ES-MANAGE-051: The roles of the Experience Studio allow only the landing pages of a page

Rules: R2, R8, R12

- Given Ben has all roles of the Experience Studio, and no permission for landing pages
- When Ben creates the page "Winter sale" with the URL "winter-sale"
- Then the inactive landing page "Winter sale" exists and shows the page "Winter sale"
- When Ben deletes the page "Winter sale"
- Then the landing page "Winter sale" does not exist
- And Ben cannot create or delete any other landing page

### ES-MANAGE-052: A deleter deletes a template with its products, but changes no other assignment

Rules: R8, R12

- Given Anna has the roles viewer and deleter of the Experience Studio, and not the role editor
- And the product "Ida Wallpaper" has the template "Product Detail Old", and the product "Pinsel Pro Brush" has the template "Product Detail Wide"
- When Anna deletes "Product Detail Old"
- Then the Overview does not list "Product Detail Old", and "Ida Wallpaper" has no template of its own
- And Anna cannot remove "Product Detail Wide" from "Pinsel Pro Brush"

### ES-MANAGE-054: The roles of the Experience Studio do not delete a landing page that the Overview did not create

Rules: R8, R12

- Given Ben has all roles of the Experience Studio, and no permission for landing pages
- And the landing page "Spring campaign" shows only the page "Spring special", and the Overview did not create "Spring campaign" with "Spring special"
- When Ben deletes "Spring special" and confirms
- Then the Overview tells Ben that the role does not allow to delete everything that the delete removes
- And the page "Spring special" and the landing page "Spring campaign" exist
- When Anna, who also has the permission to delete landing pages, deletes "Spring special" and confirms
- Then the page "Spring special" and the landing page "Spring campaign" do not exist

### ES-MANAGE-017: The merchant creates a label while adding it to an item

Rule: R13

- Given the labels "Autumn 2026" and "Legal" exist, and "Summer sale" has the label "Legal"
- And no label has the name "Summer"
- When the merchant adds a label to "Summer sale", enters "Summer" and creates it
- Then "Summer sale" has the labels "Legal" and "Summer"
- And the Overview lists the label "Summer"
- And a different user can add the label "Summer" to an item

### ES-MANAGE-018: The merchant adds a label to more than one item

Rules: R13, R15

- Given the merchant selected "Colour family" and "Inspiration"
- When the merchant adds the label "Legal" to the selection
- Then the two items have the label "Legal"

### ES-MANAGE-019: The delete of a label removes it from items and saved views

Rule: R14

- Given 4 items have the label "Autumn 2026"
- And the saved view "Autumn campaign" filters by the kind Page and by the label "Autumn 2026"
- When the merchant deletes the label "Autumn 2026"
- Then none of the 4 items has the label "Autumn 2026"
- And "Autumn campaign" filters only by the kind Page

### ES-MANAGE-036: The labels of the Overview are not the tags of products

Rules: R13, R14

- Given 40 products have the product tag "Sale", and no item of the Overview has a label
- When the merchant adds a label to the page "Summer sale"
- Then the Overview does not offer the product tag "Sale"
- When the merchant creates the label "Sale" for "Summer sale" and deletes it later
- Then "Summer sale" has no label
- And the 40 products have the product tag "Sale"

### ES-MANAGE-020: A selection of more than one item stays until the view changes

Rule: R15

- Given All lists "Colour family" and "Product Detail"
- When the merchant selects the two items
- Then the Overview tells the merchant that 2 items are selected
- And the Overview offers to add a label to them, to add them to a workspace, or to clear the selection
- And the Overview does not offer to delete or to publish them
- When the merchant selects the view Pages
- Then no item is selected

### ES-MANAGE-049: The merchant cannot select more items than the limit

Rule: R15

- Given All lists more items than the merchant can select at once
- And the merchant selected as many items as the Overview allows
- When the merchant selects one more item
- Then the Overview does not select it
- And the Overview tells the merchant how many items can be selected
- When the merchant clears the selection of one item and selects the other item again
- Then as many items as the Overview allows are selected, and the other item is one of them

## Out of scope

- The design of the actions: the order of a menu, dialogs and their wording, colours, icons, and the position of messages.
  The [UX spec](https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md) defines them.
- How merchants list, search, sort, filter and open items.
  [Layout overview](layout-overview.md) describes this.
- Workspaces: how merchants manage them, add items to them, and what the delete of an item does to them.
  [Layout workspaces](layout-workspaces.md) describes this.
- How merchants publish one item, send it for review or copy its link.
  The UX spec plans this for a later stage.
- A change of the sales channels of a page after the merchant created it, and the audience of each item.
  The UX spec plans this for a later stage.
- A default or an assignment for only one sales channel.
  The Overview shows them, as [Layout overview](layout-overview.md) describes, but the merchant cannot set them in the Overview.
- A template that the merchant creates from a page, analytics, and Copilot.
  The UX spec plans them for later.
- The assignment of a product template through categories and dynamic product groups.
  The data model does not allow this yet.
- The delete and the publish of a selection of items in one action.
  They can come at a later stage.
  The publish of items together is a task for workspaces, as [Layout workspaces](layout-workspaces.md) describes.
- A way to give a landing page to a page that has none, for example to a copy.
  It can come at a later stage.
- New permissions, for example the permissions Templates and Publish of the UX spec.
  The roles of the Experience Studio get a complete revision at a later stage.
- The home page and the system pages search, cart, checkout and account.
  They are not layouts yet.
  The UX rules that prevent their rename and delete come with them.

## Open questions

None.
