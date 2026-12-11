---
id: ES-WORKSPACES
title: Layout workspaces
status: exploring
links:
  - https://github.com/shopware/shopware/issues/23856
  - https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md
  - https://github.com/shopware/shopware/pull/20729
  - layout-overview.md
  - layout-management.md
---

# Layout workspaces

## Goal

Merchants prepare changes to more than one template or page for one purpose, for example a campaign.
These changes need to go live together.
While merchants prepare the changes, they need to see which items a workspace changes.
Merchants must always know which version shoppers see, and which changes are not live yet.

[Layout overview](layout-overview.md) describes how merchants find items.
It also defines the terms that this spec uses.
[Layout management](layout-management.md) describes how merchants manage items.

## Terms

- **Workspace**: a canvas of the editor with a name, together with the drafts that users opened in it.
  The drafts of a workspace are drafts of different items, and they go live together.
  An item is in a workspace when the workspace has a draft of it.
  All users see all workspaces.
  A workspace is a way to work and not one set of changes: it stays after a publish, and users go on with it.
- **Own draft**: the draft of an item that is in no workspace.
  An item can have one own draft, and it can have drafts in workspaces at the same time.
- **Workspace note**: a note on an item in the Overview that tells that a workspace has a changed draft of this item.

## Business rules

- **R1** When at least one workspace exists, the Overview lists all workspaces.
  A workspace stays in this list after a publish (R10).
  All users see the same workspaces.
  For each workspace, the Overview shows its description, its drafts and the user who created it.
- **R2** When the merchant selects a workspace, the Overview lists the drafts of this workspace.
  For each item, the list tells what the workspace does: the item is new, the item is changed, or the item has no changes.
  The list also tells if the published version changed after the workspace got its draft.
  The canvas of the workspace shows the same items as this list.
  When the merchant opens an item from this list, the editor opens the canvas of the workspace and shows the draft of the item.
  From all other lists, the editor opens the item outside of a workspace, with its own draft when it has one.
  A new item of a workspace (R9) is different: until a user publishes it, the editor opens it in the canvas of its workspace from each list.
- **R3** In all other lists, the Overview shows the published version of each item that has one.
  When a workspace has a changed draft of an item, the item has a workspace note.
  The workspace note shows the name of the workspace.
  When more than one workspace has a changed draft of the item, the item has one workspace note for each of them.
  When the merchant uses a workspace note, the editor opens the canvas of this workspace and shows the draft of the item.
  A draft without changes gets no workspace note.
  The own draft of an item gets no workspace note, and the status of the item tells that it has changes.
  The merchant does not need a workspace to change an item.
  Why: Merchants must not think that a draft is the version that shoppers see, but they must know that a change will go live.
  A workspace is one way to work, and a small change to one item must be possible without it.
- **R4** The merchant can filter the items by one more condition: the item has a draft in a workspace.
  The table can show the workspace for each item.
- **R5** The merchant can create, open, rename, change, publish and delete a workspace in the Overview.
  The merchant creates a workspace without items, or from a selection of items (R6).
  The Overview asks for the name, and the merchant can add a description.
  After that, the Overview shows the list of the new workspace and does not open the editor.
  The rules for the name of an item in [Layout management](layout-management.md) also apply to the name of a workspace.
  The Overview also lists a workspace that a user created in the editor.
  A user with the editor role can create, change and publish a workspace, and a user with the deleter role can delete it.
  A user with the viewer role sees the workspaces.
- **R6** The merchant can add one or more items to a workspace, or to a new workspace.
  The workspace gets a new draft of each item.
  The new draft starts with the published version of the item.
  When the item was never published, the new draft starts with the content of its own draft.
  The own draft of the item and its drafts in other workspaces do not change.
  When the own draft has changes, the Overview tells the merchant that the new draft starts without them.
  When the workspace has a draft of the item already, the Overview adds nothing and says so.
  The merchant cannot add a new item of a different workspace (R9) until a user publishes it, and the Overview says so.
  Why: A merchant who adds an item to a workspace must not take away the changes of a different workspace.
- **R7** When the merchant deletes a workspace, the Overview deletes its drafts.
  The published versions of the items do not change.
  A new item of the workspace has no published version, so the delete of the workspace also deletes this item.
  For a new page, the delete also deletes its landing page.
  Before the merchant confirms, the Overview tells which new items the delete removes.
  Why: The delete removes what is only in the workspace, and it changes nothing that shoppers see.
- **R8** When the merchant deletes an item, the Overview removes it from all workspaces.
  Before the merchant confirms the delete, the Overview names each workspace that has a draft of the item.
  It tells that the delete also removes the item from these workspaces, with their changes.
  The Overview also names a workspace whose draft has no changes.
  Why: A workspace is the work of a team, and the name tells the merchant whom to ask before the delete.
- **R9** When the merchant has selected a workspace and creates an item, the new item is in this workspace.
  The Overview asks the same as for each new item, as [Layout management](layout-management.md) describes.
  A new page also gets its landing page.
  The new item has one draft, and this draft is in the workspace.
  The editor then opens the canvas of the workspace with the new item.
  In all other lists, the new item shows the status **Draft** and the workspace note of this workspace.
  Until a user publishes the new item, it is only in this workspace.
  A copy is a new item too: when the merchant copies an item in the list of a workspace, the copy is in this workspace.
  When the merchant copies an item in a different list, the copy is in no workspace and has an own draft.
  Why: A campaign needs new items, and a new item must not get a second draft outside of its workspace.
- **R10** The merchant can publish a workspace that has at least one changed draft or new item.
  Before the merchant confirms, the Overview names the items that the publish changes.
  The publish makes each changed draft of the workspace the published version of its item, and it publishes each new item.
  It publishes all of them or none of them.
  An item whose draft has no changes does not change.
  After the publish, the workspace stays, with all its items and their drafts.
  Each draft then has no changes, and a new item is not new any more.
  Users can go on in the workspace.
  When a user changes an item there again, the workspace shows this item as changed, and the merchant can publish again.
  The own draft of an item and its drafts in other workspaces do not change.
  Each draft keeps its last state, also when the published version of its item is newer.
  The publish does not put a page online, as [Layout management](layout-management.md) describes.
  When the published version of an item changed after the workspace got its draft, the publish replaces it: the latest publish wins.
  Before the merchant confirms, the Overview names these items and tells that the publish replaces their published version.
  Why: The changes of a workspace belong to one purpose, so shoppers must never see only a part of them.
  A publish puts the state of the drafts live, and it does not end the work in the workspace.
  The latest publish wins, because a way to bring two changes of one item together comes at a later stage.

## Examples

### ES-WORKSPACES-001: The Overview lists all workspaces

Rule: R1

- Given Anna created the workspace "Wallpaper collab launch"
- And Ben created the workspaces "Spring collection 2027" and "Hero ideas"
- And a user published the workspace "Autumn 2026", and it has no changes now
- When Anna opens the Overview
- Then the Overview lists "Wallpaper collab launch", "Spring collection 2027", "Hero ideas" and "Autumn 2026"
- And Ben sees the same list
- And "Wallpaper collab launch" shows its description, its drafts and Anna as its creator

### ES-WORKSPACES-002: The list of a workspace tells what the workspace does to each item

Rule: R2

- Given Tobias Keller created the workspace "Spring collection 2027"
- And the workspace has a changed draft of "Colour family" and a draft of "Inspiration" without changes
- And the workspace has the new page "Spring lookbook"
- And the workspace got a draft of "Product Detail" on 1 December and changed it
- And the published version of "Product Detail" changed on 3 December
- When the merchant selects "Spring collection 2027"
- Then the list shows these 4 items, and Tobias Keller as the creator of the workspace
- And the list shows "Colour family" as changed, and "Inspiration" with no changes
- And the list shows "Spring lookbook" as a new page
- And the list shows "Product Detail" as changed, and tells that its published version changed later

### ES-WORKSPACES-010: The list of a workspace and its canvas show the same items

Rules: R2, R5

- Given a user opened drafts of "Colour family" and "Inspiration" in the workspace "Spring collection 2027"
- When the merchant selects "Spring collection 2027" in the Overview
- Then the list shows "Colour family" and "Inspiration"
- When the merchant opens the workspace
- Then the editor shows the canvas of "Spring collection 2027" with the drafts of "Colour family" and "Inspiration"

### ES-WORKSPACES-003: The editor opens the draft only from the list of the workspace

Rule: R2

- Given "Spring collection 2027" has a changed draft of "Product Detail"
- When the merchant opens "Product Detail" from the list of "Spring collection 2027"
- Then the editor opens the canvas of "Spring collection 2027" and shows the draft of "Product Detail"
- When the merchant opens "Product Detail" from All
- Then the editor opens "Product Detail" outside of a workspace, without the changes of "Spring collection 2027"

### ES-WORKSPACES-004: An item with a changed draft in a workspace has a workspace note

Rule: R3

- Given the workspace "Service pages" has a changed draft of "Shipping"
- And the workspace "Hero ideas" has a changed draft of "Community"
- And "Service pages" has a draft of "Inspiration" without changes
- When the merchant opens All
- Then the workspace note of "Shipping" tells that "Service pages" has a draft
- And the workspace note of "Community" tells that "Hero ideas" has a draft
- And the two items show **Unpublished changes**, their published name and their usage
- And "Inspiration" has no workspace note
- When the merchant selects "Community" and uses the workspace note in its details
- Then the editor opens the canvas of "Hero ideas" and shows the draft of "Community"
- Given the workspace "Spring collection 2027" also has a changed draft of "Community"
- When the merchant opens All
- Then "Community" has one workspace note for "Hero ideas" and one for "Spring collection 2027"

### ES-WORKSPACES-011: A change outside of a workspace goes into the own draft of the item

Rules: R2, R3

- Given the page "Summer sale" shows **Published**, and no workspace has a draft of it
- When the merchant opens "Summer sale" from All and changes its headline to "Late summer"
- Then "Summer sale" shows **Unpublished changes** and has no workspace note
- And shoppers see "Summer sale" with its previous headline
- When a different user opens "Summer sale" from All
- Then the editor shows the headline "Late summer"
- Given the workspace "Hero ideas" also has a changed draft of "Summer sale"
- When the merchant opens All
- Then "Summer sale" shows **Unpublished changes** and the workspace note of "Hero ideas"

### ES-WORKSPACES-005: The merchant filters the items by their drafts in workspaces

Rule: R4

- Given the workspace "Service pages" has a draft of "Shipping"
- And the workspace "Hero ideas" has a draft of "Community"
- And no workspace has a draft of "Summer sale"
- When the merchant opens All as a table and filters by a draft in a workspace
- Then the list shows "Shipping" and "Community", and does not show "Summer sale"
- And the table can show "Service pages" for "Shipping"

### ES-WORKSPACES-006: The merchant manages a workspace in the Overview

Rule: R5

- Given the workspace "Hero ideas" has a changed draft of the page "Community"
- When the merchant opens its actions in the Overview
- Then the actions are open, change details, publish and delete
- When the merchant renames the workspace to "Hero ideas 2027"
- Then the Overview lists "Hero ideas 2027"

### ES-WORKSPACES-014: The merchant creates a workspace without items or from a selection

Rules: R1, R5, R6

- Given the merchant has the editor role
- When the merchant creates a workspace with the name "Easter 2027" and the description "Easter campaign"
- Then the Overview lists "Easter 2027" and shows its list, which has no items
- And the editor does not open
- When the merchant selects "Colour family" and "Inspiration" in All and adds them to a new workspace with the name "Service pages"
- Then the Overview shows the list of "Service pages" with the two items, with no changes
- When the merchant creates a workspace and enters no name
- Then the Overview does not create a workspace
- Given a user created the workspace "Canvas test" in the editor
- When the merchant opens the Overview
- Then the Overview lists "Canvas test"

### ES-WORKSPACES-007: The merchant adds items to a workspace

Rule: R6

- Given the workspaces "Spring collection 2027" and "Wallpaper collab launch"
- When the merchant selects "Colour family" and "Inspiration" and adds them to a workspace
- Then the Overview offers "Spring collection 2027", "Wallpaper collab launch" and a new workspace
- When the merchant selects "Spring collection 2027"
- Then the list of "Spring collection 2027" shows the two items with no changes

### ES-WORKSPACES-012: A workspace gets a new draft, and the other drafts stay

Rule: R6

- Given the published version of the page "Community" has the headline "Community"
- And the own draft of "Community" has the headline "Our community"
- And the workspace "Hero ideas" has a draft of "Community" with the headline "Join us"
- When the merchant adds "Community" to the workspace "Spring collection 2027"
- Then the draft of "Community" in "Spring collection 2027" has the headline "Community"
- And the Overview tells the merchant that this draft starts without the unpublished changes of "Community"
- And the own draft has the headline "Our community", and the draft in "Hero ideas" has the headline "Join us"
- When the merchant adds "Community" to "Spring collection 2027" again
- Then the Overview tells the merchant that the workspace has a draft of "Community" already

### ES-WORKSPACES-013: A new item in a workspace has its only draft there

Rules: R2, R9

- Given the merchant selected the workspace "Spring collection 2027"
- When the merchant creates a page with the name "Spring lookbook", the URL "spring-lookbook" and the storefront "Madame Pinsel DE"
- Then the editor opens the canvas of "Spring collection 2027" with "Spring lookbook"
- When the merchant goes back to the Overview
- Then the list of "Spring collection 2027" shows "Spring lookbook" as a new page
- And Pages lists "Spring lookbook" with the status **Draft** and the workspace note of "Spring collection 2027"
- And shoppers cannot open "Spring lookbook"

### ES-WORKSPACES-016: A new item is only in its workspace until a user publishes it

Rules: R2, R6, R9

- Given the merchant created the page "Spring lookbook" in the workspace "Spring collection 2027"
- And no user published "Spring lookbook"
- When the merchant opens "Spring lookbook" from Pages
- Then the editor opens the canvas of "Spring collection 2027" and shows the draft of "Spring lookbook"
- When the merchant adds "Spring lookbook" to the workspace "Hero ideas"
- Then the Overview tells the merchant that "Spring lookbook" must be published first
- And the list of "Hero ideas" does not show "Spring lookbook"

### ES-WORKSPACES-020: A copy is in the workspace where the merchant copies

Rules: R2, R9

- Given the merchant created the page "Spring lookbook" in the workspace "Spring collection 2027"
- And no user published "Spring lookbook"
- When the merchant copies "Spring lookbook" in the list of "Spring collection 2027"
- Then the list of "Spring collection 2027" shows "Spring lookbook (Copy)" as a new page
- And Pages lists "Spring lookbook (Copy)" with the status **Draft** and the workspace note of "Spring collection 2027"
- When the merchant copies "Spring lookbook" in Pages
- Then Pages lists "Spring lookbook (Copy 2)" with the status **Draft** and no workspace note
- And the list of "Spring collection 2027" does not show "Spring lookbook (Copy 2)"
- When the merchant opens "Spring lookbook (Copy 2)" from Pages
- Then the editor opens it outside of a workspace, with the content of "Spring lookbook"

### ES-WORKSPACES-017: The publish of a workspace publishes its changes together

Rules: R1, R6, R10

- Given the workspace "Spring collection 2027" has a changed draft of "Colour family" and a draft of "Inspiration" without changes
- And the workspace has the new page "Spring lookbook", and its landing page is inactive
- And the workspace "Hero ideas" has a changed draft of "Colour family"
- When the merchant publishes "Spring collection 2027"
- Then the Overview names "Colour family" and "Spring lookbook", and asks the merchant to confirm
- When the merchant confirms
- Then shoppers see "Colour family" with the changes of "Spring collection 2027"
- And "Spring lookbook" shows **Published**, and its landing page is inactive
- And "Inspiration" does not change
- And the Overview lists "Spring collection 2027", and its list shows the three items with no changes
- And "Colour family" shows **Unpublished changes** and the workspace note of "Hero ideas"
- When a user changes "Colour family" in "Spring collection 2027" again
- Then the list of "Spring collection 2027" shows "Colour family" as changed
- And "Colour family" has one workspace note for "Hero ideas" and one for "Spring collection 2027"
- And shoppers see "Colour family" as the first publish made it
- When the merchant adds "Spring lookbook" to the workspace "Hero ideas"
- Then the list of "Hero ideas" shows "Spring lookbook" with no changes

### ES-WORKSPACES-018: The latest publish wins

Rules: R2, R10

- Given the workspace "Spring collection 2027" got a draft of "Product Detail" on 1 December
- And a user changed the headline in this draft to "Spring"
- And the workspace "Hero ideas" has a draft of "Product Detail" with the headline "Heroes"
- And a user published "Hero ideas" on 3 December
- When the merchant publishes "Spring collection 2027" on 5 December
- Then the Overview names "Product Detail" and tells that the publish replaces its published version of 3 December
- When the merchant confirms
- Then shoppers see "Product Detail" with the headline "Spring"
- And the list of "Hero ideas" tells that the published version of "Product Detail" changed later
- When a user opens "Product Detail" from the list of "Hero ideas"
- Then the editor shows the draft with the headline "Heroes"
- When the user changes the text of a button in this draft, and the merchant publishes "Hero ideas"
- Then shoppers see "Product Detail" with the headline "Heroes"

### ES-WORKSPACES-019: A workspace without changes cannot be published

Rule: R10

- Given the workspace "Service pages" has drafts of "Shipping" and "Inspiration" without changes
- When the merchant opens the actions of "Service pages"
- Then the actions do not offer the publish
- When a user changes the draft of "Shipping" in "Service pages"
- Then the actions offer the publish

### ES-WORKSPACES-008: The delete of a workspace does not change the published versions

Rule: R7

- Given the workspace "Hero ideas" has a changed draft of the page "Community"
- When the merchant deletes "Hero ideas"
- Then the Overview does not list "Hero ideas"
- And "Community" shows **Published** and has no workspace note
- And shoppers see the same "Community" as before

### ES-WORKSPACES-015: The delete of a workspace also deletes its new items

Rules: R7, R9

- Given the merchant created the page "Spring lookbook" in the workspace "Spring collection 2027"
- And the workspace has a changed draft of the page "Colour family", which shows **Unpublished changes**
- When the merchant deletes "Spring collection 2027"
- Then the Overview tells the merchant that the delete also removes the new page "Spring lookbook"
- When the merchant confirms
- Then the Overview does not list "Spring collection 2027" and "Spring lookbook"
- And the landing page of "Spring lookbook" does not exist
- And "Colour family" shows **Published**, and shoppers see it as before

### ES-WORKSPACES-009: The delete of an item removes it from its workspaces

Rule: R8

- Given "Spring collection 2027" has a changed draft of "Inspiration"
- And "Hero ideas" has a draft of "Inspiration" without changes
- When the merchant deletes "Inspiration"
- Then the Overview names "Spring collection 2027" and "Hero ideas"
- And the Overview tells that the delete also removes "Inspiration" from these workspaces
- When the merchant confirms
- Then the lists of "Spring collection 2027" and "Hero ideas" do not show "Inspiration"
- Given no workspace has a draft of "Old campaign"
- When the merchant deletes "Old campaign"
- Then the Overview tells nothing about workspaces

## Out of scope

- The design of workspaces in the Overview: icons, wording, and the position of workspace notes and columns.
  The [UX spec](https://github.com/shopware/ux-prototypes/blob/main/products/shopware-administration/discovery/experience-studio/specs/overview.md) defines them.
- How merchants work in a workspace in the editor.
- A way to bring together two changes of one item from different drafts.
  The latest publish wins (R10).
- How merchants review a workspace before the publish.
  The UX spec plans this for a later stage.
- Workspaces that go live on a date.
  This is a separate feature with its own discovery.
- Workspaces that only some users see.

## Open questions

None.
