# Visual editor

## Choose a starting point

Use **Quick Start** for a coordinated group of messages or **New design** for one event. Open a collection and choose a preview. **Design with AI** appears for one complete message when assistance is available. You can cancel the suggestion and continue with the selected starter. Review [the generation steps](Handbook.md#generate-a-design-or-translate-copy) before uploading an image.

Before publishing, open **Health check** and expand any spam-risk findings. Follow the suggested fixes and check the sample again. Only moderate and high findings are repeated in the single-design publication dialog. The check is advisory.

## Find a draft

Press **/** to focus search. Names, events and numeric IDs match as you type. Press **Enter** or choose **Include email text** to also search saved subjects, inbox previews, authored HTML text, block copy, edited event phrases and custom sales labels. The server returns matching IDs. It searches saved drafts, including their visual blocks, and skips Trash, attachments and rendered customer data. Live Magento event wording and external provider results are outside this search. Clear the query or change it to return to instant matching.

Use the star beside a design to add or remove a favorite. **Favorites** restricts the current results. Combine these with store and status filters. Choose **Save filters**, give the selection a short name and retrieve it from **Saved filters**. Up to 12 views, their search terms, favorite IDs and the last editor level are kept per administrator in this browser. Avoid saving confidential search terms. **Remove saved filters** removes the selected named view after confirmation. **Clear filters** resets the current view.

Each page contains up to 20 results. The header checkbox selects only this page. You can select up to 60 designs across pages. When a filter hides selected designs, bulk actions pause. Choose **Keep matching only** to discard hidden selections or **Show all designs** to review them. **Clear selection** deselects every design. Reload the library to see other editors' changes.

The library fetches small covers after you stop filtering. A missing cover does not prevent opening a draft. Saving one design updates it in the local list and loads its revision history in one request. If another editor saved first, reload and review their change before trying again.

## Merchant usability check

Use an isolated store with fictional receipts, two store views, at least 65 designs and two test roles. Leave delivery disabled. Ask each participant to work without hints, then repeat the same tasks after a short break.

| Task | Completion evidence |
| --- | --- |
| Try an order confirmation and leave without saving | The editor opens from an empty library. No server draft or assignment appears. |
| Create guest and customer order drafts with the same branding | Return from review, switch styles and confirm that the selected events and edited names survive. Save both drafts and keep the current store assignments. |
| Find a scheduled guest receipt for a named store, preview it and return | The correct store, event and schedule remain visible. No draft changes. |
| Select two pages of drafts, narrow the status and inspect the count | Check the number outside the filters and choose Keep matching only. Cancel the bulk action without publishing. |
| Change a heading, apply it, immediately undo, then type again and save | On reopen the intended text appears once in the saved revision. |
| Find a known phrase inside an email and save a filtered view | The intended draft appears. Reopen the view, star the design and find it again after reloading. |
| Ask a colleague to review a paragraph | Search by name and select the intended person. The comment and paragraph reference remain in place. |
| Schedule an approved revision on the test store | Explain the local time, UTC time and scope before scheduling. Cancel the test schedule. |
| Import an archive with one mismatched file reference | The editor can explain the warning and compare the file count with the original before any assignment. |
| Recover after another editor saves the same draft | The first revision stays intact and both participants can identify the conflict and resolve it. |

Record elapsed time, success without help, wrong-store selections, accidental changes, backtracking and any step the participant cannot explain. Use the same starting data, task order and device sizes when comparing builds. Report observed errors separately from subjective ratings. Automated browser checks cover interactions only. A merchant study requires participants and has no recorded results in this release.

## Find an action

The designs page keeps Quick Start, new designs, coverage and shared assets in view. **More tools** includes import, migration and store setup. In the editor, **More tools** contains content, personalization, testing and help. Type part of the tool name or section. Use the arrow keys to navigate, Enter to activate a single result and Escape to dismiss the list. Availability depends on your role, the design and the editing level. Choose Advanced for full-document HTML or pixel comparison.

The block list remembers the groups you opened as you edit. Searching temporarily expands matching groups. Clear the query to restore your previous groups.

## Return to the library

Click **← Designs**. For unsaved edits, choose **Save and return** to store the draft and go back in one step. **Keep editing** or Escape returns to the editor. **Leave without saving** skips the server save. A local recovery copy can remain in this browser. Saving a scheduled design cancels its pending publication. Check the warning before saving.

The browser stores one applied draft per administrator. Merely opening an order example keeps the previous recovery copy. Saving a draft or undoing its last change clears only the copy belonging to that editing session. Save each draft before switching between unsaved designs in different tabs.

## Inline editing

Apply formatted text before closing the page. During validation the current text is read-only. You can still choose **Undo** to revert the edit once validation finishes. **Redo** restores it. If validation fails, correct the same field or press Escape to cancel. Wait for the new preview before using its block controls.

Select a text block on the synthetic desktop or mobile canvas to start editing. Select text and use the toolbar for bold, italic, underline, strikethrough, color, font or size. Paragraph and callout fields also support paragraph alignment, bulleted and numbered lists, and inline images. Use the variable menu to insert a placeholder for the current event. The separate block inspector controls block alignment, padding and colors.

Use **Apply** or **Ctrl+Enter** to apply an edit. Use **Escape** to cancel it. A click outside the editing controls applies ordinary text edits. Paste from Word or Google Docs inserts plain text. **Clear formatting** removes formatting from the selection. With the cursor alone it clears the entire field. Native event wording remains editable as plain text.

## Links, images and source

Links support HTTPS, mailto, telephone and built-in store or account destinations. Use the tracking button preset for shipping tracking. For images, choose an HTTPS image, a store media path such as `@media/wysiwyg/email/banner.png`, or `@logo`. An admin with upload access can insert an uploaded image from the toolbar. Describe informational images in the alternative text field. An image block can have a separate dark mode image. Clients that support the dark mode media query can display that image.

**HTML source** shows the markup for the current field. Use balanced tags and quoted attributes. Basic inline tags include `strong`, `em`, `u`, `s`, `span` and `br`. Flow fields also accept `p`, `div`, `blockquote`, `ol`, `ul`, `li` and `img`. Add links with `a href="…"` where the field supports inline links. Buttons and navigation labels already use the block's link. Use `style` for six-digit text colors, one of the editor's fonts, font sizes from 10 to 60 px and paragraph alignment. Use the rich editor's variable menu or a supported `[[variable.name]]` placeholder. Source validation rejects scripts, unsupported tags and attributes, HTML comments and Magento directives. Each field supports up to 4,000 text characters and 16,000 bytes of markup. Drafts that predate rich text retain their plain copy and formatting.

## Layout and presets

Drag a library item to the canvas to insert it where the placement indicator appears. Use the selected row's drag handle to move it. Drop above or below a row or inside an empty column. Select a row to show its move, duplicate and remove controls. The outline also lists nested blocks and supports moving and selecting them. Clicking a library item inserts it after the selected block.

Layouts support two to four columns and three levels of nesting. Adjust column widths in the block inspector. Widths add up to 100%, and each column has at least 15%. Columns stack in clients that support the mobile stylesheet. The 60-block design limit includes nested content. Keep the event details block at the top level. Use **Convert to a column layout** to move the text from an older two-column block into editable child blocks.

The palette includes 52 items grouped into content, layout, media, orders, customer care and merchandising. Presets create regular editable blocks. Replace starter copy and destinations before publishing. Enter the SKUs for a product block or recommendation. Add your approved review text, policies, contact details and social destinations. For data from Magento, select Advanced and configure the [commerce blocks](Commerce.md). Keep static marketing copy separate from live offers. Select an image and use **Generate QR code** to create a local PNG from a public HTTPS URL. The same address becomes the image link. The up-sell, cross-sell and related product modes load current catalogue relationships for the listed seed SKUs.

The separate live sales entity preview is read only. Use the screen tests and an actual sample message to verify the layout and images in the intended clients.
