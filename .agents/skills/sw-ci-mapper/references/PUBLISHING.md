# Publishing

The inventory lives in Confluence, as one page tree under a single parent page the owners name.
The audit results have a section of their own in that tree, so that a reader who acts on them does not have to walk through the inventory.
The default result of a run is a draft: the Markdown files and the images of their diagrams, handed to the owners of the pipeline, who push them to Confluence.
Never make a pull request depend on the inventory, and never run the mapping as part of one.

Publish yourself only when the user asks for it and the session can write to Confluence:

1. Show the user the draft and wait for their go-ahead.
2. Check that the session can write to Confluence.
   A connector that only offers read operations cannot publish: say so, hand over the draft, and stop.
   Writing needs two permissions: the session may call the write operations, and the connection to Confluence was granted write access.
   When a write is refused for a missing scope, the user has to connect the connector again and accept the write access, changing the setting of the session is not enough.
   Never delete a page, an attachment or any other content, report what is left over instead.
3. Write only under the root page "CI pipeline documentation".
   The user names the page it sits under: ask for it when it is not given, and never pick a place yourself.
   The root page holds three pages: "About sw-ci-mapper" and the two section pages, "CI pipeline inventory" and "CI pipeline audit".

   ```text
   CI pipeline documentation
   ├── About sw-ci-mapper
   ├── CI pipeline inventory
   │   ├── Overview (shopware/trunk)
   │   │   ├── Actions (shopware/trunk)
   │   │   ├── Jobs (shopware/trunk)
   │   │   └── Workflows (shopware/trunk)
   │   ├── Overview (shopware/6.7.x)
   │   └── Overview (SwagCommercial/trunk)
   └── CI pipeline audit
       ├── Audit results (shopware/trunk)
       ├── Audit results (shopware/6.7.x)
       └── Audit results (SwagCommercial/trunk)
   ```

   One overview page per target, a target being one branch of a repository, with its actions, jobs and workflows pages as sub-pages.
   The audit results page of a target sits directly under "CI pipeline audit", apart from the inventory: the overview links to it.
   "About sw-ci-mapper" is the first page under the root and tells a reader what the agent is, how it works and how to read the audit results.
   It is written by hand, not rendered: keep it, and update it when a change to this skill or to the script makes it wrong.
   Order the targets under each section page by repository, core first, then the downstream repositories in the order core starts them, and within a repository trunk before the maintenance branches.
   Keep the sub-pages of an overview page in alphabetical order.
   Confluence puts a new page last, so move it to its place after creating it.
   There is no page per repository: the order keeps the targets of one repository together.
   The title of a page is the first line of its Markdown file.
   The script builds it from `title` in the notes, which you write as `<owner>/<repository>, <branch>`: the kind of page first, then the repository without its owner and the branch, as in `Jobs (shopware/trunk)`.
   Every page names its target because Confluence allows a title only once per space.
   Update a page that exists, create it otherwise, and keep the titles stable so the next run finds them.
   Never create, move or edit a page outside that tree.
4. Put the commit and the date at the top of each page.
5. Publish each page in three moves, the script writes the body Confluence accepts:
   - Create the page with its title and a one-line body, or find the existing one, and note its content id.
     The page has to exist before its images can be attached.
   - Upload every image of `diagrams/` that belongs to the page as an attachment of that page, and note the file id each upload returns.
   - Write a media file that names, per page, its content id and the file id of each image, then convert:

     ```json
     { "<page>": { "contentId": "<content id>", "files": { "<page>-1.png": "<file id>" } } }
     ```

     ```bash
     node .github/bin/js/ci-inventory.ts <checkout> confluence <media.json> <output directory>
     ```

     It writes the body of each page into `confluence/` in the output directory, in parts: `<page>.part1.html`, `<page>.part2.html` and so on.
     A body is the page without its title, each diagram as its image with the Mermaid source folded underneath.
     A large page does not fit one request, so the command cuts it and prints, per part, how to send it.
     It fails when an image of a page has no file id, so a page cannot be published with a diagram missing.
   - Send the parts in order, each unchanged and in the HTML format.
     Part 1 replaces the body of the page.
     Each later part is an edit of the page that inserts the part after the block whose id the command printed for it, `insertNodeAfter` with that id as `localId` and the part as `value`.
     A part holds no character a JSON string has to escape, pass it as it is.
     Every request needs the snapshot token the previous one returned.
     Read the token of a page you just created again before the first request: an automation of the space may have touched the page in between, and a stale token is refused.
     Stop when a request is refused: the parts after it have no block to follow.

   An attachment follows the access of its page, do not create whiteboards or other separate content for diagrams.
   Read the page back after the update and check that it holds as many images as the Markdown page has diagrams.
   A page without diagram needs no upload: give it an empty `files`.
   An image uploaded under the name of an earlier one replaces it as a new version, so a rerun leaves no stale attachment as long as the diagram count does not shrink.
   To change a small part of a published page, read it in full and use `deleteNode` and `insertNodeAfter` on the ids of its blocks instead of sending the whole body again.
6. Attach the JSON snapshot and the notes file of a target to its page.
   The next review starts from them.
7. Check the restrictions of each page.
   A page must not be readable by more people than the repository it describes.
   Restrict every page of a private target itself, sub-pages and the audit results page included: a restriction on the overview page does not show on the pages below it, and the audit results page is not below it.
   Restrict a page before its content goes on it.
   Which group gets read access is not written in this skill: read the table under "Configuration" on the page "About sw-ci-mapper" before publishing, and use the group it names.
   When the page cannot be read, is archived or names no group, ask the user which group may read the pages, and say why you ask.
   Never fall back to a group from memory, from an earlier run or from the restriction of another page.
   Without an answer, do not publish the private target: hand over the draft and say what is missing.
   For a private repository mapped for the first time, check who has access to it.
   When that clearly determines a smaller group than the configured one, propose that group to the user and wait for their answer before creating a page.
