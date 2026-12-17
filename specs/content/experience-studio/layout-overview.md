---
id: ES-OVERVIEW
title: Layout overview
status: agreed
links:
  - https://github.com/shopware/shopware/issues/23856
  - https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md
  - https://github.com/shopware/shopware/pull/20729
  - ../../../src/Core/Framework/ContentSystem/Adapter/docs/entity-rendering.md
  - layout-management.md
  - layout-workspaces.md
---

# Layout overview

## Goal

A shop has dozens of product templates, category templates and pages.
Merchants need to see all of them in one place.
For each of them, merchants need to know what it is, how many products or categories are assigned to it, and if it is a default.
Merchants also need to know if it has changes that are not published, and if something uses it.
Then merchants can find a layout without its name, remove layouts that nothing uses, and know the effect of a change before they make it.

[Layout management](layout-management.md) describes how merchants create, change and delete layouts.
[Layout workspaces](layout-workspaces.md) describes changes that go live together.

## Terms

- **Overview**: the list of all layouts in the Experience Studio.
- **Item**: one layout in the Overview.
- **Kind**: what an item is for.
  A **Product template** is a layout for products.
  A **Category template** is a layout for categories.
  A **Page** is a layout for landing pages.
  A layout that is for none of these has no kind.
- **Default**: the template for all products, or all categories, that have no template of their own.
  Each kind of template has one default for all sales channels.
  A sales channel can have its own default, and this default replaces the other one in that sales channel.
- **Draft**: a working version of an item.
  An item can have more than one draft.
  All users share the drafts.
  Changes stay in a draft until a user publishes them.
  An item that was never published has only drafts.
- **Status**: **Published**, **Unpublished changes** or **Draft**, as R3 defines them.
- **Last edit**: the time when a user last changed an item, in one of its drafts or in its published version.
- **Usage**: the number of products or categories that are assigned to a template, for all sales channels or for one sales channel.
- **Unused**: a template without assignments that is not the default in any sales channel, or a page that no active landing page shows.
  Unused tells nothing about the status of an item.
- **View**: a part of the list with a name, for example All, Pages or Unused.
  A saved view and the items of one label are views too.

## Business rules

- **R1** Each layout is one item in the Overview.
  An item for products, categories or landing pages has one kind: Product template, Category template or Page.
  A layout that is for something else is an item without a kind, for example a layout that an extension created.
  Such an item is only in the view All.
  It shows no usage, and Unused does not list it.
  The Overview opens with all items.
  Why: The merchant must find each layout in the Overview, also a layout that the Overview cannot name.
- **R2** The Overview has the views **All** and **Unused**, and one view for each kind.
  The Overview shows Unused only when at least one item is unused.
  More than one landing page can show the same page.
  Unused lists such a page only when none of these landing pages is active.
  Unused also lists a page that no landing page shows.
  Unused lists an item that was never published in the same way as each other item.
  Each view shows the number of its items.
  When the merchant selects a view, the Overview clears the search and the selection.
  When the merchant goes back in the browser, the Overview shows the previous view with its search, filters, sort order and selection.
  When the selected item is not in the list any more, the Overview shows the list without a selection.
  A different view, a change of a filter and a change of the sort order each add a step to the browser history.
  A change of the search or of the selection adds no step.
  So the back button first reverses the last change of a filter or of the sort order.
  A reload of the page keeps the view, the search, the filters and the sort order.
  Why: Merchants change the view to look for something, and they must not lose a list that they filtered.
- **R3** Each item shows one status:
  - **Published**: the item has no changes that are not published.
  - **Unpublished changes**: at least one draft of the item has changes that are not published.
  - **Draft**: the item was never published.

  A draft without changes does not change the status Published.
  When an item has more than one draft, each draft counts.
  All users share the drafts of an item, so all users see the same status.
  The status does not tell if something uses the item.
  The usage and the Unused view tell that.
  Why: Shoppers get the published version until the changes are published, and the merchant must see that.
- **R4** Each template that is not a default shows its usage.
  The usage counts the products or categories that are assigned to the template, for all sales channels or for one sales channel.
  The usage does not count the products or categories that use the default because they have no template of their own.
  So a default shows that it is the default instead of a usage, and a default is never unused.
  The details of a default still show the products or categories that are assigned to it.
  The usage includes inactive products and categories.
  A user who cannot view products or categories still sees the usage, but not which products or categories it counts.
  A product can be assigned to different templates in different sales channels.
  Then the usage of each of these templates includes the product once.
  So the usages of all templates together can be more than the number of products.
  A merchant can assign products to a template that was never published, as [Layout management](layout-management.md) describes.
  The usage of this template includes these products, so the template is not unused.
  Until a user publishes it, the usage of the template that the products were assigned to before also includes them.
  The usage is the number at the time when the Overview loads.
  After the merchant assigns products, changes the default or deletes a template, the Overview shows the new usage and the new default.
  When a template is unused, the Overview says that the template is not used, but does not show a warning.
  A page shows no usage.
  Why: A default can be the template of millions of products, and the Overview cannot count them each time it loads.
  A usage of 0 products would tell the merchant that nothing uses the default.
  The merchant cannot delete a default, so a default does not need a usage to be safe from a wrong delete.
  A template that only one sales channel uses is still in use, and the merchant must not delete it by mistake.
  The same is true for a template of products that are not active yet.
  The merchant uses the usage to decide what to delete, so an old number can cause a wrong delete.
  The usage is a number, so it does not show the products or categories to a user who cannot view them, and Unused needs it.
- **R5** The search looks for the search text in the names of the items in the current view.
  When the search finds nothing, the Overview offers to search all items.
  The search text stays the same.
- **R6** The merchant can see the items as a grid or as a table.
  The grid and the table show the same items, the same selection and the same actions.
  The Overview keeps this choice when the merchant selects a different view.
  The Overview keeps this choice for each user, also after a reload and at the next visit.
  The back button of the browser does not change this choice.
  A saved view does not store this choice.
- **R7** The Overview gives this information about each item, and the merchant does not have to open the editor:
  the name, the kind, the status, the usage, the time of the last edit, the time of creation, and if the item is the default.
  When a template is the default only in some sales channels, the Overview names these sales channels.
  For a template, the Overview also shows the products or categories that are assigned to it.
  The last edit includes changes that are not published, in each draft of the item.
  When a user publishes an item, the last edit does not change.
  Why: An item with unpublished changes must not look like an item that nobody works on.
- **R8** The merchant can sort the items by name, kind, status, last edit or usage.
  The merchant can reverse the sort order.
  At first, each view shows the latest edit at the top.
  Unused is different: at first, it shows the oldest edit at the top.
- **R9** When the merchant selects an item, the Overview shows the details of the item in a panel at the side of the list.
  The panel floats over the list, and the list keeps its width, so no item moves.
  Why: A list that changes its width each time the merchant selects an item or closes the details feels restless.
  The list stays visible.
  When the merchant selects a different item, the details show that item.
  The merchant can do all actions with only the keyboard.
- **R10** The merchant can open an item in the editor from the Overview.
  The editor then shows only this item, and not the canvas of a workspace.
  This does not change a workspace.
  The list of a workspace is different: from there, the editor opens the canvas of the workspace, as [Layout workspaces](layout-workspaces.md) describes.
  The same is true for a workspace note, and for an item that is new in a workspace.
  When the merchant leaves the editor, the Overview is the same as before.
  It has the same view, search, filters, sort order, selection, and grid or table.
- **R11** The merchant can open the storefront preview of an item from the Overview.
  When a template is in more than one sales channel, the merchant first selects the sales channel.
  The preview of a template shows a product or category that uses the template in this sales channel.
  When more than one uses it, the preview shows the one whose name is first in the alphabet.
  When nothing uses the template, the preview shows the first product or category of the sales channel.
  The preview tells which product or category it shows, and the merchant can select a different one.
  When the shop has no product or no category for the preview, the Overview says so.
  The preview shows the newest state of the item: the draft that a user changed last.
  When no draft has changes, the preview shows the published version.
  The preview tells the merchant when it shows changes that are not published.
  For a page, the merchant selects one of the landing pages that show it, and one of the sales channels of this landing page.
  The Overview asks only when there is more than one choice.
  The choices include inactive landing pages, and the Overview tells that they are inactive.
  When no landing page shows the page, the merchant selects one of all sales channels.
  Why: Merchants check a page before it goes live, and before they delete it.
  A template opens with the same product each time, and with a product that shoppers get with this template.
- **R12** The merchant can filter the items by kind, by status and by label.
  Two more filters show only the items that were edited in the last 7 days, and only the unused items.
  When the merchant selects two values of one filter, the list shows the items that match one of the values.
  When the merchant uses two different filters, the list shows only the items that match both filters.
  The merchant can remove each value separately.
- **R13** A view stores filters, a sort order and columns.
  When the merchant changes one of them, the Overview offers to reset the change or to save it as a new view.
- **R14** The merchant selects the columns that the table shows.
  The merchant cannot remove the name column.
- **R15** A saved view has a name, and it stores the filters, the sort order and the columns.
  A saved view is personal or shared.
  Only the user who created a personal view sees it.
  All users see a shared view.
  Only the user who created a saved view can rename, share or delete it.
  Only a user who can change items can share a view: a user with only the view permission saves personal views.
- **R16** When at least one label exists, the Overview lists all labels.
  Each label shows the number of items that have it.
  When the merchant selects a label, the list shows the items that have this label.

## Examples

### ES-OVERVIEW-001: Each layout is one item with one kind

Rules: R1, R2

- Given the layouts "Product Detail" for products, "Category" for categories and "Summer sale" for landing pages
- When a merchant opens the Overview
- Then the view **All** shows the number 3 and lists all three items
- And the views **Product templates**, **Category templates** and **Pages** each list one item
- And each item shows its kind: Product template, Category template or Page

### ES-OVERVIEW-036: A layout without a kind is only in All

Rules: R1, R2

- Given the layouts "Product Detail" for products, "Category" for categories and "Summer sale" for landing pages
- And an extension created the layout "Blog post", which is not for products, categories or landing pages
- When the merchant opens the Overview
- Then the view All shows the number 4 and lists "Blog post"
- And "Blog post" shows no kind and no usage
- And the views Product templates, Category templates and Pages each list one item
- And Unused does not list "Blog post"

### ES-OVERVIEW-002: The Overview shows Unused only when an item is unused

Rule: R2

- Given something uses each template, and an active landing page shows each page
- When the merchant opens the Overview
- Then the Overview has the views All, Product templates, Category templates and Pages
- And the Overview does not have the view Unused
- Given nothing uses the product template "Product Detail Old"
- When the merchant opens the Overview
- Then the Overview has the view **Unused** with the number 1
- And Unused lists "Product Detail Old"

### ES-OVERVIEW-003: A different view clears the search and the selection

Rule: R2

- Given the merchant searched for "sale" in All and selected "Summer sale"
- When the merchant selects **Pages**
- Then the list shows all pages
- And the search is empty, and the Overview shows no details

### ES-OVERVIEW-026: The browser's back button shows the filtered view again

Rules: R2, R12

- Given the page "Summer sale" has the status Published
- And the page "Black Week Sale" has the status Unpublished changes
- And the merchant opened Pages, searched for "sale" and filtered by the status Published
- And the merchant sorted by name and selected "Summer sale"
- And the list shows only "Summer sale"
- When the merchant selects **Product templates**
- Then the list shows all product templates, the search is empty and no filter is set
- When the merchant goes back in the browser
- Then the Overview shows Pages with the search "sale" and the filter for the status Published
- And the list shows only "Summer sale", sorted by name
- And "Summer sale" is selected, and the Overview shows its details

### ES-OVERVIEW-038: The browser's back button shows no selection when the item is gone

Rule: R2

- Given the merchant selected the page "Old campaign" in Pages
- And the merchant selected the view Product templates
- When a different user deletes "Old campaign"
- And the merchant goes back in the browser
- Then the Overview shows Pages without "Old campaign"
- And no item is selected, and the Overview shows no details

### ES-OVERVIEW-039: The back button first reverses the last filter or sort order

Rules: R2, R8, R12

- Given the merchant opened All and then selected Pages
- And the merchant filtered by the status Published, and then sorted by name
- When the merchant goes back in the browser
- Then Pages has the filter for the status Published, and the latest edit is at the top
- When the merchant goes back again
- Then Pages has no filter
- When the merchant searches for "sale", selects "Summer sale" and goes back
- Then the Overview shows All

### ES-OVERVIEW-040: A reload keeps the view, the search, the filters and the sort order

Rule: R2

- Given the merchant opened Pages, searched for "sale" and filtered by the status Published
- And the merchant sorted by name
- When the merchant reloads the page
- Then the Overview shows Pages with the search "sale" and the filter for the status Published
- And the list is sorted by name

### ES-OVERVIEW-004: The usage does not change the status

Rules: R3, R4

- Given "Product Detail" is the default for products
- And 68 products are assigned to "Product Detail Wide", and nothing uses "Product Detail Old"
- And none of the three templates has unpublished changes
- When the merchant opens Product templates
- Then all three templates show **Published**
- And "Product Detail Old" shows that it is not used, without a warning
- And Unused lists "Product Detail Old"

### ES-OVERVIEW-027: The status tells if an item has unpublished changes

Rule: R3

- Given the draft of the default product template "Product Detail" has changes that are not published
- And "Product Detail Wide" has a draft without changes, and "Category" has no draft
- And the page "Winter sale" was created and never published
- When the merchant opens All
- Then "Product Detail" shows **Unpublished changes**
- And "Product Detail Wide" and "Category" show **Published**
- And "Winter sale" shows **Draft**
- When a user publishes the draft of "Product Detail"
- Then "Product Detail" shows **Published**

### ES-OVERVIEW-043: Each draft of an item counts for the status

Rules: R3, R7

- Given the page "Summer sale" has two drafts, and none of them has changes
- Then "Summer sale" shows **Published**
- When a user changes one of the drafts on 10 December
- Then "Summer sale" shows **Unpublished changes** and the last edit 10 December
- When a user publishes this draft, and then changes the second draft
- Then "Summer sale" shows **Unpublished changes**

### ES-OVERVIEW-028: All users see the same status

Rule: R3

- Given Anna changed the page "Summer sale" and did not publish the change
- When Ben opens the Overview
- Then "Summer sale" shows **Unpublished changes** for Ben

### ES-OVERVIEW-005: A page without an active landing page is unused and keeps its status

Rules: R2, R3, R4

- Given an active landing page shows the page "Summer sale" in the sales channel "Madame Pinsel"
- And an inactive landing page shows the page "Black Week"
- And none of the two pages has unpublished changes
- When the merchant opens Pages
- Then the two pages show **Published** and no usage
- And Unused lists "Black Week" and does not list "Summer sale"

### ES-OVERVIEW-006: The default shows that it is the default instead of a usage

Rule: R4

- Given a shop with 255 products, and "Product Detail" is the default for products
- And 68 products are assigned to "Product Detail Wide", and 7 products are assigned to "Product Detail"
- And 180 products have no template of their own
- When the merchant opens Product templates
- Then "Product Detail" shows that it is the default instead of a usage
- And "Product Detail Wide" shows the usage 68 products
- When the merchant selects "Product Detail"
- Then the details show the 7 assigned products

### ES-OVERVIEW-031: A product counts for each template that it is assigned to, and a default is not unused

Rules: R2, R4, R7

- Given a shop with 10 products and the sales channels "Madame Pinsel" and "Madame Pinsel B2B"
- And "Product Detail" is the default for products
- And "Product Detail B2B" is the default for products only in "Madame Pinsel B2B"
- And the product "Easel" is assigned to "Product Detail Wide"
- And "Easel" is assigned to "Product Detail Compact" only in "Madame Pinsel B2B"
- And the other 9 products have no template of their own
- When the merchant opens Product templates
- Then "Product Detail Wide" and "Product Detail Compact" each show the usage 1 product
- And "Product Detail" shows that it is the default instead of a usage
- And "Product Detail B2B" shows that it is the default in "Madame Pinsel B2B" instead of a usage
- And the Overview does not have the view Unused

### ES-OVERVIEW-032: The usage includes inactive products

Rules: R2, R4

- Given 12 products are assigned to the product template "Christmas Special"
- And all 12 products are inactive
- When the merchant opens Product templates
- Then "Christmas Special" shows the usage 12 products
- And Unused does not list "Christmas Special"

### ES-OVERVIEW-033: The usage is current when the Overview loads

Rules: R2, R4

- Given nothing uses the product template "Product Detail Old", and Unused lists it
- When a user assigns the product "Easel" to "Product Detail Old" in the product settings
- And the merchant opens the Overview again
- Then "Product Detail Old" shows the usage 1 product
- And Unused does not list "Product Detail Old"

### ES-OVERVIEW-045: Two templates count a product until the new template is published

Rules: R2, R4

- Given 68 products are assigned to "Product Detail Wide"
- And the merchant created the product template "Christmas Special" and never published it
- When the merchant assigns 2 of the 68 products to "Christmas Special"
- Then "Christmas Special" shows **Draft** and the usage 2 products
- And "Product Detail Wide" shows the usage 68 products
- And Unused does not list "Christmas Special"
- When a user publishes "Christmas Special"
- Then "Christmas Special" shows the usage 2 products
- And "Product Detail Wide" shows the usage 66 products

### ES-OVERVIEW-007: The search looks in the current view and offers to search all items

Rule: R5

- Given the pages "Summer sale" and "Inspiration" and the category template "Sale category"
- When the merchant opens Pages and searches for "sale"
- Then the list shows only "Summer sale"
- When the merchant searches for "category" in Pages
- Then the list is empty, and the Overview offers to search all items
- When the merchant accepts
- Then the Overview shows All, and the search text is "category"
- And the list shows "Sale category"

### ES-OVERVIEW-008: The grid and the table have the same selection, and the choice stays

Rule: R6

- Given the merchant selected "Summer sale" in the grid of All
- When the merchant changes to the table
- Then "Summer sale" is selected, and the Overview shows its details
- When the merchant selects the view Pages
- Then the Overview shows Pages as a table

### ES-OVERVIEW-044: Each user keeps the choice between grid and table

Rule: R6

- Given Anna and Ben see the Overview as a grid
- When Anna changes to the table and reloads the page
- Then Anna sees the Overview as a table
- When Anna opens the Overview again on the next day
- Then Anna sees the Overview as a table
- And Ben sees the Overview as a grid

### ES-OVERVIEW-011: A view starts with the latest edit, and Unused with the oldest edit

Rule: R8

- Given 187 products use "Product Detail", 68 products use "Product Detail Wide" and nothing uses "Product Detail Old"
- When the merchant opens Product templates
- Then the template with the latest edit is at the top
- When the merchant sorts by usage, with the highest usage at the top
- Then the order is "Product Detail", "Product Detail Wide", "Product Detail Old"
- When the merchant reverses the sort order
- Then the order is "Product Detail Old", "Product Detail Wide", "Product Detail"
- Given the last edit of "Product Detail Old" was on 12 March
- And the last edit of the page "Black Week", which no active landing page shows, was yesterday
- When the merchant opens Unused
- Then "Product Detail Old" is above "Black Week"

### ES-OVERVIEW-042: The last edit includes changes that are not published

Rules: R7, R8

- Given a user last changed and published the page "Summer sale" on 1 December
- And a user last changed and published the page "Inspiration" on 5 December
- When Anna changes "Summer sale" on 10 December and does not publish the change
- Then "Summer sale" shows **Unpublished changes** and the last edit 10 December, for all users
- And Pages lists "Summer sale" above "Inspiration"
- When Anna publishes "Summer sale" on 11 December
- Then "Summer sale" shows **Published** and the last edit 10 December

### ES-OVERVIEW-029: The details give the information about an item

Rules: R7, R9

- Given the product template "Product Detail Wide" is not the default
- And 68 products are assigned to it, and its last edit was 3 days ago
- When the merchant selects it in Product templates
- Then the details show its name, the kind Product template and the status **Published**
- And the details show that it is not the default, and the 68 assigned products
- And the details show that the last edit was 3 days ago, and the time of creation
- And the list of product templates stays visible
- When the merchant selects "Product Detail"
- Then the details show "Product Detail"

### ES-OVERVIEW-030: The merchant can use only the keyboard

Rules: R9, R10

- Given the list shows "Summer sale" above "Inspiration"
- And the Overview shows the details of "Summer sale"
- When the merchant goes to the next item with the keyboard
- Then "Inspiration" is selected, and the details show "Inspiration"
- When the merchant opens the item in the editor with the keyboard
- Then the editor opens "Inspiration"

### ES-OVERVIEW-013: After the editor, the Overview is the same as before

Rule: R10

- Given the merchant opened Pages as a table, searched for "sale" and selected "Summer sale"
- When the merchant opens "Summer sale" in the editor
- Then the editor shows only "Summer sale", and not the canvas of a workspace
- When the merchant leaves the editor
- Then the Overview shows Pages as a table, with the search "sale"
- And "Summer sale" is selected

### ES-OVERVIEW-015: The preview asks for the sales channel only when there is more than one

Rule: R11

- Given one landing page shows the page "Summer sale" in the sales channels "Madame Pinsel DE" and "Madame Pinsel AT"
- And one landing page shows the page "Inspiration" only in "Madame Pinsel DE"
- When the merchant opens the preview of "Summer sale"
- Then the Overview asks the merchant to select a sales channel
- When the merchant selects "Madame Pinsel AT"
- Then the preview of "Summer sale" in "Madame Pinsel AT" opens
- When the merchant opens the preview of "Inspiration"
- Then the preview in "Madame Pinsel DE" opens, and the Overview does not ask

### ES-OVERVIEW-034: A page is unused only when none of its landing pages is active

Rule: R2

- Given the landing pages "Black Week DE" and "Black Week AT" show the page "Black Week"
- And "Black Week DE" is active, and "Black Week AT" is inactive
- And no landing page shows the page "Old campaign"
- When the merchant opens the Overview
- Then Unused lists "Old campaign" and does not list "Black Week"
- When a user sets "Black Week DE" to inactive, and the merchant opens the Overview again
- Then Unused lists "Black Week" and "Old campaign"

### ES-OVERVIEW-035: The preview of a page offers each landing page that shows it

Rule: R11

- Given a shop with the sales channels "Madame Pinsel DE" and "Madame Pinsel AT"
- And the active landing page "Black Week" shows the page "Black Week" in "Madame Pinsel DE"
- And the inactive landing page "Black Week Outlet" shows the same page in "Madame Pinsel DE"
- When the merchant opens the preview of the page "Black Week"
- Then the Overview asks the merchant to select "Black Week" or "Black Week Outlet"
- And the Overview tells that "Black Week Outlet" is inactive
- When the merchant selects "Black Week Outlet"
- Then the preview opens with the landing page "Black Week Outlet" in "Madame Pinsel DE"
- Given no landing page shows the page "Old campaign"
- When the merchant opens the preview of "Old campaign"
- Then the Overview asks the merchant to select "Madame Pinsel DE" or "Madame Pinsel AT"

### ES-OVERVIEW-046: The preview shows the newest state of an item

Rule: R11

- Given the published version of the page "Summer sale" has the headline "Summer"
- And Anna changed the headline to "Late summer" on 9 December and did not publish the change
- And the workspace "Hero ideas" has a draft of "Summer sale", and Ben changed its headline to "Last chance" on 10 December
- When the merchant opens the preview of "Summer sale"
- Then the preview shows the headline "Last chance", and tells that it shows unpublished changes
- And shoppers see the headline "Summer"
- Given the page "Inspiration" has no unpublished changes
- When the merchant opens the preview of "Inspiration"
- Then the preview shows the published version of "Inspiration"

### ES-OVERVIEW-037: The preview of a template shows the first product that uses it

Rule: R11

- Given a shop with one sales channel, and "Product Detail" is the default for products
- And the products "Easel" and "Canvas" are assigned to "Product Detail Wide"
- And the product "Brush" has no template of its own, and nothing uses "Product Detail Old"
- When the merchant opens the preview of "Product Detail Wide"
- Then the preview shows "Product Detail Wide" with the product "Canvas", and it names "Canvas"
- When the merchant selects "Easel" in the preview
- Then the preview shows "Product Detail Wide" with "Easel"
- When the merchant opens the preview of "Product Detail Old"
- Then the preview shows "Product Detail Old" with the product "Brush"
- Given a shop without categories
- When the merchant opens the preview of the category template "Category"
- Then the Overview says that there is no category for the preview

### ES-OVERVIEW-041: Unused lists an item that was never published

Rules: R2, R3

- Given the merchant created the page "Winter sale" and the product template "Product Detail New"
- And the merchant never published them
- And the landing page of "Winter sale" is inactive, and nothing uses "Product Detail New"
- When the merchant opens the Overview
- Then "Winter sale" and "Product Detail New" show **Draft**
- And Unused lists "Winter sale" and "Product Detail New"

### ES-OVERVIEW-016: Two values of one filter show more items, two filters show fewer

Rules: R12, R13

- Given the pages "Summer sale" and "Inspiration" and the product template "Product Detail" have the status Published
- And the page "Black Week" has the status Unpublished changes
- When the merchant opens All and filters by the kinds Page and Product template
- Then the list shows all four items
- And the Overview offers to reset the filters and to save them as a view
- When the merchant adds the filter for the status Published
- Then the list shows "Summer sale", "Inspiration" and "Product Detail"
- When the merchant removes the value Page
- Then the list shows only "Product Detail"
- When the merchant resets the filters
- Then no filter is set, and the Overview offers neither to reset nor to save

### ES-OVERVIEW-017: The merchant selects the columns of the table

Rule: R14

- Given the merchant opened All as a table, and the table does not show the time of creation
- When the merchant adds the column for the time of creation
- Then the table shows the time of creation of each item
- And the merchant cannot remove the name column

### ES-OVERVIEW-018: A personal saved view stores filters, sort order and columns

Rules: R6, R13, R15

- Given the merchant opened All as a table and filtered by the kind Page and by unused items
- And the merchant sorted by name and added the column for the time of creation
- When the merchant saves this as the personal view "Offline pages"
- Then the Overview has the view "Offline pages", and does not offer to save
- When the merchant selects All, changes to the grid and selects "Offline pages"
- Then the list has the same filters and the same sort order, and it is a grid
- When the merchant changes to the table
- Then the table shows the column for the time of creation
- And other users do not see "Offline pages"

### ES-OVERVIEW-019: Only the user who created a shared view can change it

Rule: R15

- Given Anna saved the shared view "Autumn campaign"
- When Ben opens the Overview
- Then the Overview has the view "Autumn campaign" for Ben
- And Ben cannot rename, share or delete it
- And Anna can rename, share and delete it

### ES-OVERVIEW-047: A user with only the view permission saves only personal views

Rule: R15

- Given Ben has only the permission to view the Overview
- When Ben saves the view "My pages"
- Then the Overview does not offer Ben to share "My pages"
- And only Ben sees "My pages"

### ES-OVERVIEW-048: A user who cannot view products still sees the usage

Rule: R4

- Given 68 products are assigned to the product template "Product Detail Wide"
- And Ben can view the Overview, but not products
- When Ben opens Product templates
- Then the Overview shows the usage 68 for "Product Detail Wide"
- And the details of "Product Detail Wide" do not list the products

### ES-OVERVIEW-020: The Overview lists the labels when a label exists

Rule: R16

- Given no label exists
- Then the Overview lists no labels
- Given 6 items have the label "Legal", and 4 items have the label "Autumn 2026"
- When the merchant opens the Overview
- Then the Overview lists "Legal" with the number 6 and "Autumn 2026" with the number 4
- When the merchant selects "Legal"
- Then the list shows the 6 items that have this label

## Out of scope

- The design of the Overview: the layout, the order of columns, colours, icons, wording, date formats and keyboard shortcuts.
  The [UX spec](https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md) defines them.
- How merchants create, rename, copy and delete items, and how they set defaults, assignments and labels.
  [Layout management](layout-management.md) describes this.
- Workspaces, and how the Overview shows that an item has a draft in a workspace.
  [Layout workspaces](layout-workspaces.md) describes this.
- A separate status for a template that nothing uses, or for a page that no active landing page shows.
  The usage and the Unused view tell that.
- The number of products or categories that use the default because they have no template of their own.
  A default can be the template of millions of products, as R4 says.
- The URL of an item in the list and in the details.
  The URL is different for each language, and the Overview has no language selection.
  The merchant enters a URL only for a new page, as [Layout management](layout-management.md) describes.
- How merchants publish one item, and who edited an item.
  The UX spec plans this for a later stage.
  [Layout workspaces](layout-workspaces.md) describes the publish of a workspace.
- The sales channels, the audience and the translation status of each item in the list and in the details.
  The UX spec plans this for a later stage.
- The landing pages of a page in the details.
  This can come at a later stage.
- Pictures of the pages.
  The UX spec plans them for a later stage.
- The layouts of Shopping Experiences.
  They stay in their own module, and the Overview does not list them.
- The home page and the system pages search, cart, checkout and account.
  They are not layouts yet.
- A kind and a view for layouts that are not for products, categories or landing pages.
  The UX spec has no such kind yet, and it can come at a later stage.
- Header and footer layouts.
- The editor for a single item.
  A separate ticket plans it.
  A workspace opens with the canvas, as [Layout workspaces](layout-workspaces.md) describes.
- The other parts of the Experience Studio.

## Open questions

None.
