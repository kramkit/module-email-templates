# KramKit Email Studio

Version 2.2.0 · A merchant guide to designing, testing and publishing transactional email in Magento 2.

## Start with one event

Open **Marketing → Communications → KramKit Email Studio**. You can also use **Open KramKit Email Studio** on the Magento Email Templates page.

To try the editor, choose **Try an order email** in an empty library. It opens an editable order confirmation for the first available store. Click the text to change it, switch to **Mobile**, then save a draft or leave without saving. Opening the example leaves live assignments and your existing local recovery copy untouched.

For several designs, choose **Quick Start**. The first step selects order confirmations for registered customers and guests. Choose another preset or open **Choose individual emails** to search and adjust the selection. Check the store and scope. Select **Choose style** and compare the gallery, then pick a Brand Kit or adjust the branding. In **Review drafts**, check the branding for each event and edit its design name. If a name needs correction, the editor takes you to that event. **Back** preserves your choices. **Save drafts** leaves current mail unchanged. If you have publication rights, **Offer assignment after saving** opens a separate confirmation.

For a single event, shared layout or contact notification, choose **New design** and select the store whose theme and locale you want to use. Start with **Selected store view** when you are testing a new identity. **All stores** writes the default configuration, so any explicit website or store-view settings still take precedence. One default design shares the selected store's compiled content across inheriting stores. Choose separate designs when different languages or themes need different copy.

Choose **Essentials**, **Editorial** or **Retail**. Each collection opens with its first style selected. Click any preview to select that design. Search for an event. Select one event to edit immediately, or select several to create drafts in a single action. **Select visible** includes only events matching your current filters. Review the count before continuing.

If assistance is enabled, selecting one complete email also offers **Design with AI**. Describe the result you want or select a redacted screenshot. Check the preview and choose **Apply to draft**. **Undo** restores the starting design. You can try the same workflow later from **More tools → AI design & writing**.

| Event family | Choices on the reference installation |
| --- | --- |
| Sales | New orders, invoices, shipments, credit memos, updates and pickup notifications. Guest and registered-customer variants are separate. |
| Customer account | Welcome and confirmation messages, password recovery, email changes and password changes. |
| Newsletter | Confirmation, subscription and unsubscription notifications. |
| Product alerts | Stock and price notifications. |
| Sharing | Wish lists and product recommendations sent to a friend. |
| Store communication | Contact form notification and the shared Magento header and footer. |
| Cancellation | Guest cancellation confirmation on versions that register this event. |

The full catalog has 38 built-in entries when their Magento modules are enabled. Each event can use any of 18 starting styles. The contact form notification goes to the configured store contact. Developers can register additional storefront templates. Shared layouts affect every native email that includes the corresponding Magento header or footer. Use a footer with a valid theme cell and check at least one full message before rollout. Studio’s complete designs carry their own layout. Newsletter campaigns remain in Magento's newsletter tools.

## Find work and check coverage

Use **Coverage** to inspect one store view at a time. **Branded** means the effective template is managed by Email Studio. **Custom** indicates a different override. **Native** means the event uses its default. Check pending drafts, missing assignments, missing media, changes made in Magento, stale library references, failures and possible translation gaps. An identical draft across locales may be intentional. Open a draft from the report to verify the copy.

Press **/** to find a design by name, event or ID. Press **Enter** to include saved subjects, inbox text and block copy. Filter by store and status. Star a design and select **Favorites** to find it again. Choose **Save filters** to keep a named view. Saved filters include your search term. This browser retains up to 12 views for your admin account. **Clear filters** resets the active search.

**Previous** and **Next** show 20 designs at a time. The header checkbox selects the current page. Selection spans up to 60 designs. If a filter hides selected designs, bulk actions pause. Choose **Keep matching only** to remove hidden selections or **Show all designs** to review them.

Click a design thumbnail for a quick preview. The miniature shows the design's colors and first seven block types. The preview loads the full synthetic message. The status column also shows review state and scheduled time in your browser’s time zone.

## Compose a message

Use **More tools** to find an action by name. The designs page includes import and store setup. Inside a design, the menu offers content, personalization and testing tools. Use the arrow keys to navigate and Escape to close the menu. Some actions depend on your permissions.

Your editing level is remembered on this browser for your admin account. Start in **Basic** for copy, images, branding and common settings. Change to **Advanced** when you need sales configuration, visibility rules, source editing, attachments, variables or detailed tests. Switching levels keeps the draft intact.

The left panel shows the block order. The middle shows the rendered result. The right panel changes the selected block, the theme or the email settings. Drag a block to a new position, or use the up and down arrows. Click a block in **Add a block** to insert it immediately after the selected one. Drag from the palette to insert before a block. Use the star to reuse a copy in another design while this workspace stays open.

In the sample preview, click editable text to change it in place. Variables appear as their original tokens while you type. Click outside the text or press Ctrl/Cmd+Enter to apply. Escape cancels the edit. To change an image, click it and set its source, alternative text, destination and width. Use **Upload replacement** for a new file, then **Apply image**. Selecting a block in the outline scrolls it into view. The private sales preview is read-only.

| Block | How to use it |
| --- | --- |
| Brand | Show a store name or wordmark and a short tagline. |
| Heading | Introduce the event with a short headline. Check whether the native email already has one. |
| Paragraph | Format selections, insert lists, images and variables, or edit the supported HTML fragment. |
| Event details | Preserve Magento's recipient information, order items, action links and original conditions. |
| Button | Choose a destination and use a descriptive action label. |
| Image | Use a store logo, uploaded image or HTTPS image and write useful alternative text. |
| Columns | Nest blocks in two to four lanes. Edit the percentages in the inspector. Widths rebalance to 100%. |
| Callout | Highlight a pickup deadline, return instructions or service information. |
| Navigation | Provide a primary link and an optional link to the customer's account. |
| Products | Enter up to six comma-separated SKUs. Magento resolves visible products in the sending store. |
| Divider | Separate sections with a line. |
| Space | Control vertical rhythm without inserting empty paragraphs. |

Search the 52 palette items for layouts, offers, tracking, customer care and product recommendations. Drag onto an insertion indicator or an empty column. Layouts support up to three nested column levels. Keep **Event details** at the top level. Select an older text-only column pair and choose **Convert to a column layout** for independent child blocks.

Select text on the canvas to apply bold, italic, underline, strikethrough, font, size or color. Paragraphs support alignment, inline images and lists. Pasting from a document editor removes formatting. Use **HTML source** for supported, balanced markup. Apply the edit to validate it. Raw scripts, Magento directives and unsupported attributes are rejected. Use the variable picker to insert a placeholder at the cursor.

Right-click a layer or row to copy, paste, duplicate, move, remove or save a block. Use Ctrl or Command with C and V to copy between designs in the same tab, D to duplicate and the up or down arrow to move. Z undoes an edit and Shift+Z redoes it. Shortcuts for manipulating blocks apply outside text fields.

Use **Insert variable** in a text field or in the **Email** panel. A value such as `[[store.frontend_name]]` is filled at send time. The available variables depend on the event. **Show when populated** hides an optional block if a selected variable is empty. Variables do not belong in image URLs, CSS or link targets.

**Event details** lets you replace uncomplicated static phrases. Blank fields retain the native wording and translation. Parameterized phrases and action links remain under Magento's control. Use **Reset wording** if a theme upgrade changes the original phrases. Keep one event block in messages you assign. A standalone design without one can be published for manual use. Check all required actions before assigning any template manually.

The studio supplies its own email shell and removes the standard header and footer includes from the event body. Add your business address, contact links, required notices and relevant footer details explicitly. Compare the result with your previous emails.

When editing text, press **Ctrl+Enter** to apply the change. **Undo** waits for the current text edit to finish. Use **Escape** to cancel an open edit. Saving starts a fresh undo history. Use the saved revisions to revisit earlier work.

## Personalize a block

Use **More tools → Variables & carriers** to create a global default or a store-specific profile with values, provider fields and fallbacks. A store profile replaces the default profile. An optional event list limits where a variable appears. Search **Variables** for event and global fields. A global placeholder looks like `[[kk_global.support_signature]]`. Verify values after a store migration. Changes to these settings can affect future sends immediately.

Select a content block and choose **Set display rules**. Use AND to require every rule or OR to accept any match. Combine up to four levels and 25 rules or groups. For example, combine a minimum total with a country match, then add a nested OR group for eligible SKUs. Order rules support customer group, SKU, category, country, currency, total, payment method, shipping method, status, coupon, tracking and customer type. Set business customer group IDs for B2B classification. Event details stay visible to preserve essential actions.

Use **Simulate** to try sample values. Choose **Return to the editor** to resume direct editing. A synthetic simulation does not alter a real sales record.

Map a shipping method or carrier to an HTTPS tracking URL with one `{number}` placeholder. Presets cover DHL, UPS, FedEx, DPD, GLS, Royal Mail and Nova Post. Adjust regional addresses. A method match takes priority over a carrier match. Use the tracking button or `@tracking` for the first usable shipment link.

## Customize order and document details

In **Advanced**, add individual summary, billing, shipping, payment, shipping method, item or total blocks. Move a section above or below other content. Each section appears once. Keep Event details in place for remaining customer actions, notes and transaction information. A virtual order omits the physical shipping fields. A shipment has no total block. A theme with incompatible markup can retain the original table in Event details.

Select **Event details → Sales content** on new order, invoice, shipment and credit memo messages. Choose **Stacked** to give each section a separate row. Move sections, change headings, and hide individual details such as payment or delivery. Test the guest and registered versions independently.

Open **Item details** to configure product thumbnails, SKU, quantity, amounts, unit prices, discounts and tax. Shipment messages omit the price controls. Open **Total rows** to change labels and visibility. Amounts come from Magento. Native pricing still applies to bundles calculated by component. Use **Restore Magento sales defaults** to remove overrides. Custom themes with unfamiliar markup can keep their original layout. Verify the result with your theme and tax settings.

## Design for the inbox

The gallery shows six designs at a time. Try the same event in different collections to compare how they organize information.

| Collection | Starting styles |
| --- | --- |
| Essentials | Tide, Folio, Orbit, Fern, Midnight, Clay |
| Editorial | Ledger, Gazette, Monograph, Correspondence, Edition, Pressroom |
| Retail | Market, Isle, Counter, Parcel, Atelier, Showroom |

The **Theme** panel controls accent color, text, secondary text, page and card background, font, reading direction, width and corner radius. Arabic, Hebrew, Persian and Urdu store locales start with right-to-left layout. Merchant-authored content stays in the language you enter. Review each store's wording before use.

Choose a width between 480 and 720 pixels and a radius from 0 to 32 pixels. The layout adapts to narrow viewports. Theme presets change typography, colors and geometry without replacing the current blocks. Clear individual color overrides with the reset arrow to inherit the theme again.

Custom CSS accepts a small set of selectors and values. The following rules change headline color and button weight.

```css
.kk-heading { color: #155B50; letter-spacing: 1px; }
.kk-button { font-weight: 700; border-radius: 8px; }
```

Available selectors include `.kk-heading`, `.kk-text`, `.kk-button`, `.kk-image`, `.kk-divider`, `.kk-columns`, `.kk-brand`, `.kk-note` and `.kk-link`. Use six-digit hex colors, font sizes of 12–72 px, letter spacing of 0–4 px, line heights of 1.2–2.5, standard font weights, normal or italic text, left, center or right alignment, and underline or none. Set a font stack such as `Avenir, Arial, sans-serif`. The mail client selects the first available font. Save a theme as a **Global style** in Advanced settings to reuse colors, fonts, width, radius and approved CSS. Preview a style before linking. Its settings take precedence over kit styling and preserve the draft’s direction. **Unlink global style** keeps local values.

Preview the longest item reference and the largest total you expect to send. On desktop, the last column of the native item table keeps typical prices together. On narrow screens the total may wrap. Check nested images in classic Outlook and test your phone layout with images disabled.

## Work with HTML source

Choose **Advanced → More tools → HTML source** to edit the document from the doctype through the body. Keep one empty `<div data-kk-content="design"></div>` placeholder to include visual blocks. To write the layout around Magento’s event alone, use `<div data-kk-content="event"></div>` instead. Use supported tables, images, lists, headings and inline CSS. Prefix custom classes with `email-`. Insert available variables in text or accessible labels. Raw directives, scripts, external stylesheets and variables in URLs are rejected. Keep the source within 30,000 bytes.

Choose **Preview HTML** before **Apply HTML source**. This changes the draft. To return to the block version, download your HTML and choose **Use visual layout**.

**Apply theme to other drafts** copies the entire theme, including direction and CSS, to selected designs. It creates a new revision for each one. Review and publish separately. Block content and explicit block color overrides stay in place.

## Set up a brand and shared resources

1. On the designs page, choose **More tools → Set up brand**. Enter a recognizable name and category, light and optional dark logo, and useful alternative text.
2. Select the palette, typeface and corner radius. Enter header and footer text, then save. Edit a kit later and select a store view to override the default. **Remove override and inherit default** returns that store to the common version.
3. In a design, choose **Library → Preview kit**. Review the rendered result and choose **Apply to draft**. The kit adds managed slots around the current content. Reapplying a kit replaces matching stock branding and keeps custom blocks. Check any hand-edited logos or titles. Direction stays local to the design. Save before publishing.

The **Asset library** holds reusable blocks, public images, private files, global styles and Brand Kits. Search by name or category. Filter by type, unused entries or duplicates. Usage lists count linked active drafts. An unlinked copy, older revision or previously delivered message can still use the underlying file.

Choose **Save block** to add the selected block with its nested content. Choose **Link** in other designs for shared changes or **Insert copy** for independent content. Add an attachment in the library, then link it to each design and configure its delivery conditions in **Files**. Replacing an individual file from the inspector detaches it from the shared file.

**Replace** updates all linked drafts. Check the usage list first. **Versions** restores an earlier snapshot as a new version. These actions create draft revisions and invalidate any approvals or schedules on the changed designs. They leave live email untouched until publication. Review each affected draft before publishing. Retain the old physical files.

## Images, links and products

- Use `@logo` for the store email logo. Configure it under **Content → Design → Configuration → Transactional Emails**. See [Adobe's email template guide](https://experienceleague.adobe.com/en/docs/commerce-admin/systems/communications/email-templates).
- Use `@media/kramkit/email/example.png` for a file already in the store's media directory. An uploaded file uses its own generated name. The uploader accepts JPEG, PNG or WebP up to 2 MB and 8 megapixels. It re-encodes images and rejects output larger than 4 MB.
- Use `@store` and `@account` for store-specific destinations. You can also use HTTPS, a single mailto address or a telephone number, such as `tel:+12025550145`.
- Product blocks resolve by SKU when Magento prepares a message. Disabled, unavailable and individually invisible products are skipped. The block shows names and available images without embedding customer-specific prices. Check the SKUs for each website.
- Select a product block and choose **Up-sells**, **Cross-sells** or **Related products** to resolve catalogue links from the listed SKUs. Up to six visible products appear. Check that the selected website has the intended relationships.
- Select an image and use **Generate QR code** with a public HTTPS destination. The studio creates the PNG locally and sets its link. Keep confidential links and personal information out of public media.
- In the **Email** panel, turn off **Show item SKUs** to hide the standard SKU paragraph on sales items. Custom item templates with different markup need separate verification.

Set **Email → Campaign name** to tag eligible HTTPS and `@store` destinations on buttons, linked images and the first navigation link. Use up to 80 letters, digits, periods, hyphens or underscores. The generated query includes `utm_source=store`, `utm_medium=email` and your campaign. Existing UTM links, account shortcuts, native event actions, email addresses and telephone numbers stay unchanged. Clear the field to remove automatic tagging.

## Add live offers and product information

Choose **Advanced** and open a Products block. **Choose products** searches by name or SKU. Pick up to six products. For order-driven related products, up-sells or cross-sells, the starting products come from the order. The results omit purchased items and products that cannot be shown. Smart conditions also have product, category and group pickers. These controls follow the relevant Magento access permissions.

For a **Coupon offer**, select a cart price rule with a manually configured coupon. The store, customer group, expiry and usage limits control display. Preview codes are fictional. Checkout still evaluates the cart. This block does not issue unique codes. **Order timeline** shows customer-visible history. **Review request** links to eligible product review forms. **Review excerpt** uses approved store reviews. Empty dynamic content is omitted from delivered mail.

## Preview and test

**Desktop** shows the available canvas width. **Mobile** uses a 375-pixel viewport when space permits. **Text** shows a reading-order approximation with link destinations. Expand the preview for more room and press Escape to return. Email clients vary in their support for fonts, backgrounds and responsive CSS. Review important messages in actual target clients before a broad rollout.

**Screen tests** compares three phone previews. The first uses ordinary sample data. The second uses longer names, addresses and product details. The third removes optional data and blocks image loading. Each example shows its measured width, horizontal overflow and images without descriptive text. The check includes decorative images, so review each finding in context. Results depend on the browser and the active template.

The inbox line opens the subject and preview fields. An empty subject keeps Magento's original subject. Enter up to 180 characters for preview text. The compiled subject must fit 200 characters. The status line reports template size and warnings for issues such as weak contrast or missing image descriptions. A design supports up to 60 blocks, and compiled HTML must fit Magento's 65,535-byte template field.

Default previews use fictional details and example line items. Use **Data** on a new sales message to search by internal ID, document number prefix, exact order number, exact customer email, status or UTC date range. The current store, event and guest or registered variant restrict selection. Use an authorized private screen. Choose **Return to example** when finished. Real sales details never become part of the saved design.

**Send test** sends synthetic content to one address using the selected store's general sender. Choose **Synthetic PDF** to include one sample invoice, packing slip or credit memo if PDF delivery is enabled. Regular attachments and private preview data are excluded. You may remember the destination in the current browser session. Wait 15 seconds between submissions. A transport acceptance message does not establish mailbox delivery. You can also download the sample HTML or text without sending anything.

## Compare screenshots and check the sender

Use **Advanced → Pixel comparison**. Choose two PNG screenshots of the same dimensions, zoom and viewport, up to 12 MB and eight megapixels each. Set the channel tolerance from 0 to 255. Start with 8 to ignore small differences. **Compare pixels** marks changes in red and reports a count and percentage. Download the difference for review. The browser keeps both inputs local. Capture real clients separately.

Choose **More tools → Sender DNS** from the Studio home page. Select a store view and enter the selector from your sending provider. **Check DNS** queries SPF, DKIM and DMARC TXT records for the general sender domain and corresponding names. Check the actual message headers at a controlled inbox for authentication and alignment. The tool leaves DNS settings unchanged.

## Check a design before release

Use **More tools → Compare screens** for simultaneous desktop and 375-pixel views. **Health check** reports rendered size, static attachment size, missing local media, unresolved variables, missing event details, contrast and potential CSS or clipping issues. Use **Go to block** to locate a finding. **Images off** and **Dark simulation** approximate alternate reading conditions. Check the actual clients your customers use.

**Spam risk** estimates content risk for one rendered sample on a scale from 0 to 100. Open **Score breakdown** to see how each finding contributes and what to change. Check the subject for excessive capitals or punctuation, replace shortened or misleading links, and keep key information in visible text. The check recognizes a limited set of high-pressure English phrases. It runs locally and makes no requests to link destinations.

Scores below 25 are low, 25–49 are moderate and 50–100 are high. Single-design publication review also shows moderate or high risk. You can still publish. A low score cannot predict inbox placement. Check sender authentication, reputation and real test deliveries separately.

**Check public URLs** makes up to ten HTTPS HEAD requests to destinations in the design. Only use it for public links. Query strings, nonpublic addresses and generated account actions are excluded. Redirects are not followed. Unverified addresses require a separate check. Some servers reject HEAD even when the page loads.

Save a revision, open **More tools → Baseline** and choose **Capture baseline** before changing a theme or extension. Reopen **Baseline** afterward. The tool compares the saved synthetic HTML and subject with a fresh render and marks changed table rows using text, image URLs, computed styles and dimensions. Review the two views at the same width. An image replaced at the same URL can change without altering its HTML. Replace the reference only after accepting the new output.

## Manage attachments in bulk

Save the source design and destinations. Open **More tools → Attachment matrix** on the home page and select the source, rules and destinations. Choose **Add missing files** for a first rollout. **Add or update matching rules** changes matching settings. **Remove matching files** removes only matches. **Replace entire lists** removes all other destination rules. Matches use shared IDs, file content or automatic PDF type. Review each before and after list. Confirm to save revisions, then review and publish separately. Reload after a conflict.

## Attachments and plain text

Use the **Email** panel to include a plain-text alternative. Links are retained when possible. This option starts enabled. The native Symfony mail transport is the supported path. Test external mail transport extensions separately.

For a new invoice, shipment or credit memo, enable the matching sales PDF only when recipients should receive that document. The module checks the sales entity, order and store before generating it through Magento. A mismatched or absent entity is skipped. Automatic PDFs are unavailable for order updates and comments.

Use **Files → Add a file** to add up to eight ordered attachments, including any matching sales PDFs. Supported uploads are flattened PDF, UTF-8 TXT or CSV, PNG and JPEG. Limit each upload to 2 MB. The 8 MB combined raw file limit includes generated sales PDFs, which can individually exceed 2 MB. Name, reorder, disable or replace individual files. For sales PDFs, use `{increment_id}` and `{order_increment_id}` in filenames. Never upload an individual customer's document as a fixed file.

In sales messages, enter a minimum order total, a list of eligible SKUs or both. SKU matching is exact and case-sensitive. A rule with both fields requires the minimum total in the order currency and at least one matching SKU. Use **Test attachment rules** with a fictional order to see which rules match the selected store policy. Example PDF filenames use fictional numbers. Sending still requires a matching sales record.

Choose **Apply files to drafts** to replace the entire list in selected drafts. An empty list clears their rules. A stale or incompatible draft cancels the batch. Publish after reviewing the changes. Under **Stores → Configuration → Sales → KramKit Email Templates → Email Attachments**, administrators can disable attachments globally and choose allowed file formats per store. Missing files, damaged files and excessive combined size can stop mail preparation.

## Save, publish and restore

**Save draft** or Ctrl/Cmd+S creates a revision. If you click **← Designs** with unsaved edits, choose **Save and return**, **Keep editing** or **Leave without saving**. Saving a draft leaves live email unchanged.

If you close the editor by mistake, select **Recover local draft** within seven days in the same browser. This restores the last applied unsaved design. The copy is specific to the administrator and opens as an independent draft. It excludes rendered private sales data. Only one recovery copy is kept. Editing a different draft can replace it. A late save in another tab leaves a newer copy intact. Save revisions for shared work and avoid shared browser profiles.

Use **Undo** and **Redo** during the editing session. When you apply formatted text, wait for validation to finish before closing the page. You can press Undo during validation and Redo to bring the text back. Saving resets that local undo stack. Use **History** after saving. Each saved revision records the time and admin ID. Opening an earlier revision loads it in the editor. Save it as a new revision, review it and publish to change the live template.

Choose **Publish…** to review the saved revision. If you have unsaved edits, choose **Save draft and continue** first. Confirm the scope, event and any warnings. The default option keeps the existing event configuration. Choose **Publish and assign** explicitly to replace it. A design that is already assigned will update future messages as soon as you confirm publication. You can cancel before confirmation.

Use **History → Compare** to see a previous version next to the working draft. Expand **Changed block positions** to review the differences. Select just the subject and inbox text including campaign, theme, blocks with sales layout, or delivery and files. **Restore selection** changes the working draft and supports undo. Save to record a new revision. Comparisons always use example data.

| Action | Result |
| --- | --- |
| Publish to Magento | Creates a native email template or updates the same template ID. Every existing reference to that ID uses its new content. |
| Publish and assign | Also sets the event configuration at the chosen scope and records the previous value or inheritance. |
| Restore previous assignment | Restores that exact override or removes the studio override to restore inheritance. The native template remains available. |
| Delete drafts | Moves unpublished drafts and history to **Trash**. Choose **More tools → Trash → Recover** to restore them. Cancel a scheduled release first. |

The dashboard filters by event or name, design store and status. Select rows for a batch action. Use one design per event and scope in an assignment batch. A stale revision, a conflicting assignment or a template edited outside the studio can block the whole batch. Refresh the list, inspect the native setting and resolve the conflict before retrying.

If another administrator edits a published Magento template directly, duplicate the studio design to publish a separate template. If someone changes an assignment externally, the studio will refuse to overwrite that change on restore. Review the effective value in Stores → Configuration before proceeding.

## Work with other editors

Save the design and open **Team**. Presence refreshes approximately every 30 seconds in an active editor. Post a comment or find a teammate by name. Choose **Search teammates**, then select the person under **Assign to**. Only active administrators with team access appear. For an exact match, search for a number such as `#14`. Link the selected block on a saved revision so another editor can navigate to it. Resolve or reopen a thread when the work changes.

If another editor saves first, **Load latest revision** refreshes a clean draft. **Merge independent edits** prepares a proposal using the common saved revision. Review the result and save it. Conflicting edits to the same content or incompatible block structures need manual reconciliation. Collaboration follows saved revisions. Other editors see your changes after you save.

## Review and schedule

A publisher can publish an ordinary draft directly. To require a second person, save the design and select **Review & schedule → Submit for review**. Independent review now applies to subsequent revisions of this design. A reviewer other than the latest author can approve or return it. Editing, replacing linked assets or restoring old content requires a new review.

After approval, publish immediately or choose a future date and time. **Time zone** defaults to your browser’s local zone. Check the UTC equivalent before scheduling. For a local time that occurs twice or is skipped during a clock change, select UTC or choose an unambiguous time. You can select **Assign on publication**. Already assigned templates update at release. **Cancel schedule** returns the revision to approved status. Magento cron checks every minute and verifies the scheduling administrator is still active and authorized. If a release fails, inspect coverage, permissions, template changes and assignments before resubmitting. To roll back, open a known revision in **History**, save it, complete review and publish again.

## Translate store views

Open a saved design and choose **Translate**. Select one or more destination stores. Choose a new draft or the existing store-scoped draft for that event. Review the source and translation side by side. Highlighted strings still match the source. Keep every placeholder, including repeats. Rich formatting stays in place while you translate its individual text segments. Theme-specific event phrases come from the destination store.

Saving synchronizes the layout and creates draft revisions. Review inserted, moved and unmatched blocks carefully. The studio matches translated blocks to their source content. Changed or ambiguous text may need to be translated again. Existing destinations retain delivery settings. A new destination receives a copy of the source settings. Review those files before release. Copied brand, block and image content is independent. Reapply local Brand Kits where appropriate.

## Generate a design or translate copy

At default scope, open **Stores → Configuration → Sales → KramKit Email Templates → Translation and Writing Assistance**. Enable suggestions, choose Ollama running on the Magento server or the Gemini API, and set a JSON-capable model ID. Gemini also needs an API key. Grant assistance permission only to authorized editors. Keep confidential text, credentials, customer information and private links out of prompts and translation fields.

Open a complete email and choose **More tools → AI design & writing**. Shared headers and footers use the visual editor.

1. Choose **Complete email**. Try “A calm welcome message with generous spacing, a navy heading and a warm closing.” The description can contain up to 1,200 characters.
2. With upload permission and an image-capable model, you can use a screenshot on its own or with the description. Choose a PNG, JPEG or WebP up to 5 MB and 12 megapixels, with no side longer than 8,192 pixels. Remove sensitive details and use material you have permission to share.
3. Review the inputs, confirm sharing and select **Generate email**. The model receives the event name, store language, description and any chosen screenshot. The server re-encodes the image as a JPEG in memory and removes metadata. Visible content remains visible to the provider. The module keeps the reference out of the media library. Check your provider’s data retention terms.
4. Review the subject, inbox preview and sample. The result uses editable blocks with the store name or logo. It uses the screenshot for visual guidance. Magento supplies actual customer actions and sales information. Verify wording, claims and links. **Edit description** lets you try again with fresh consent. Reselect the image if needed.
5. Choose **Apply to draft** or cancel. Applying replaces the layout, copy, theme, custom HTML and links to a Brand Kit or global style. Event details, separate sales sections, direction, campaign and attachment settings stay in place. Use **Undo** to restore the previous design. Saving and publishing are separate actions.

Choose **Text and colors** to keep your current layout. Only the approved description and store language are shared. Review the proposed subject, inbox preview, heading, paragraph and palette. Select only the changes you want.

**Translate pending text** sends pending text for the selected store after consent. Placeholders, positional arguments and web addresses are protected. Review wording, spacing and variable placement before saving the translated drafts. The model cannot publish.

## Delivery and analytics

Under **Stores → Configuration → Sales → KramKit Email Templates → Email Delivery and Analytics**, enable only the features you need. Logging, resend, tracking and provider receipts start disabled. Choose a retention period of 1–90 days. The default is 30. Open **Delivery & analytics** to search by store, template, status, order number or exact address. The results show masked addresses. Transport acceptance and provider delivery are distinct results.

A safe resend creates one new plain-text notice for an eligible order, invoice, shipment or credit memo. It verifies the current recipient against the original. It excludes private links, attachments, original HTML and copied recipients. Use the account workflow for a fresh password or confirmation link.

A separate **Allow Regenerated Sales Emails** switch lets authorized sales reviewers select the active HTML design in the confirmation. The original managed template ID must still be assigned to that event and store. Regeneration uses current order data and the currently published design, with a text alternative and no attachments. Confirm the recipient and content first.

Opens use an image request and may reflect proxies or automated scanners. Eligible first-party clicks can be matched to a purchase in the same store within seven days. The recommendation metric checks the clicked product against the order. The Google Analytics handoff uses landing-page UTM parameters and the storefront's normal consent settings. Configure authenticated receipts for Postmark, Amazon SES, SendGrid or Mailgun according to the provider and store settings. The Magento transport remains responsible for sending.

## Test two publications and measure revenue

Enable delivery logging and experiments for a test store. Create two sales designs for the same event, store and recipient type. Keep the native sales settings and delivery rules identical. Obtain separate review approval for each revision, publish both and assign only the control. Open **Delivery & analytics → A/B experiments**. Choose a subject, design or combined comparison and a variant share from 1% to 50%. Eligible recipients stay in the same arm. Review retained results. Stop the experiment and publish the chosen assignment manually.

Enable logging, clicks, purchase attribution and revenue measurement in the same store. **Attributed revenue** groups paid amounts less refunds by currency, template, revision, block and experiment arm. An eligible storefront order can be credited to a preceding click within seven days and the retention period. Each delivery receives at most one order. Refunded amounts reduce future totals. Links outside structured blocks appear as **Unmapped**. Attribution measures recorded associations and cannot establish the incremental effect of a design.

## Move a design between stores

Use **Duplicate to another store** for a new independent draft. Verify translations, URLs, product availability and the selected theme. A duplicated draft can still refer to the original private attachment. Remove it if the new audience should not receive it.

For a different installation, choose **Email → Export ZIP with files** in the editor or select saved designs in the library and choose **Export ZIP**. The editor includes your current unsaved changes. Protect the downloaded file as carefully as private attachments. Packages contain structured designs, delivery rules, local images and static files. They exclude revision history, live assignments and customer or order records. Store logos, remote images and catalog products resolve at the destination.

Choose **More tools → Import ZIP** at the destination. Check the original store, file list, target view and scope for each entry. Select **Create new draft**, **Skip**, or a matching existing design to update. An update creates a revision. The current published message stays active. Conflicting revisions require a fresh review. Select each destination coupon rule again. Rule identifiers belong to one installation. Review local images in older HTML packages, and check every draft before publishing. The ZIP is unencrypted. Only import trusted packages.

Packages support 1–60 designs, 128 members including the manifest, up to 24 MB total unpacked, a 2 MB manifest and a 26 MB uploaded ZIP. PHP or the web server can impose smaller limits. Eligible local JPEG, PNG and WebP files must be available under `kramkit/email`, `wysiwyg`, `catalog/product`, `email` or `logo` in Magento media. Imported images are re-encoded. Re-upload unsupported or missing images in the editor before export.

For a lightweight exchange, use **Export design JSON**, then **More tools → Import JSON** at the destination. The JSON file contains the source identifier, design name, subject, preheader, layout, theme and media references. It excludes the database ID, store assignment, revision history, delivery settings, private attachments and sales preview data. Transfer public assets separately. Reselect coupon rules and recheck attachment and delivery settings before publishing.

## Convert existing templates

Use **More tools → Migrate templates** to review legacy transactional templates from the Magento database or a supported export ZIP. For ZIP imports use a stable source identifier across repeated exports. Check the inert original beside the converted preview before saving. Imported static variable values become editable text. Review unsupported programmatic variables and recreate them in the provider settings. Export formats vary by version. Choose the destination store, then a detected template or its numeric Magento template ID. Check the event mapping, especially for guest orders. **Review conversion** shows the draft with images blocked, matched files and warnings. Review unknown variables, custom conditions, theme styling and required links. **Create draft** leaves the original and the active assignment intact.

Compare image and attachment counts with the source. When several records could own the same file or variable, resolve the warning before publication. Check the destination language and store-specific copy. A converted static value will stay fixed until you edit it or replace it with a live variable.

A repeat import opens the existing draft. **Refresh an unchanged previous import** can create a new revision while the prior import remains untouched and unpublished. Keep the original media available until the converted message has been tested. Source versions and customizations vary. Verify a representative set on staging first.

For a read-only command-line scan from the Magento root, use `php bin/magento kramkit:email:import --store=default --dry-run`. Set the store code for your installation. Add `--template-id=42 --source=sales_email_order_template` to test an explicit mapping. Use `--verify` to render a synthetic conversion and report any remaining warnings without applying it. Remove verification flags and add `--apply` to save a reviewed conversion.

## Access and recovery

Grant **Edit and review designs** to trusted staff who may see all studio drafts across stores. Grant **Upload images and attachments**, **Import and export design packages with files**, **Migrate legacy email templates**, **Configure email settings**, **Send sample messages**, **Preview with sales data**, **Publish and assign email templates** and **Delete unpublished drafts** separately. ZIP import requires both package and upload permissions. Migration requires upload permission and access to Magento Email Templates. Private sales previews also require the relevant Magento order and document viewing rights.

Grant approval, scheduling, asset management, variable management, delivery history and resend permissions to the responsible roles. Scheduling also requires publish access. Safe resends require the corresponding Magento sales view and email actions.

Keep studio tables, native templates, store settings and media in the same backup plan. Preserve the private attachment directory across releases and share it with queue workers. After a restore, preview a draft and verify an inherited setting and a published template before resuming mail.
