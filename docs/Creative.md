# Creating and styling emails

## Quick Start

1. Open Email Studio and choose **Quick Start**. **Order confirmations** selects the new-order emails for registered customers and guests. Choose **Sales emails**, **Customer account**, **Newsletter** or **All emails** to replace the selection in one click. Open **Choose individual emails** to search and adjust the selection. Select at least one email to continue.
2. Keep the selected **Design store** and **Assignment scope**, or change them before you select **Choose style**. The design store supplies the logo, locale, example data and scoped theme. The default assignment scope can apply to multiple stores.
3. Pick a base style from the gallery. The next step previews your branding. For branding, keep the selected design, apply a Brand Kit, or choose **Configure for these drafts** to adjust the store name, logo, accent, font stack and optional footer.
4. Choose **Review drafts**. Switch events to inspect the sample messages and edit each **Design name**. Use **Back** to change the style, branding, store or email selection. Quick Start keeps your choices and edited names while you move between steps. Names can contain up to 110 characters. A validation error opens the affected event and places the cursor in the name field.
5. Choose **Save drafts** to create the designs. If your role can publish, select **Offer assignment after saving** to open a separate confirmation. Confirm **Publish & assign** to update the listed Magento settings. Review and publication requirements still apply.

Quick Start uses example email data. The shared Magento header and footer and the internal contact-form notification are available from **New design**.

## Choose a layout or generate a draft

Choose one of three collections. Essentials includes the original six styles. Editorial and Retail add 12 layouts with editable text, spacing and typography. Each gallery loads six previews. Click the thumbnail or its name. In the Theme panel the collection selector only changes the available swatches. Pick a swatch to change the theme while keeping the current blocks.

With assistance enabled, choose **New design**, select one complete event and choose **Design with AI**. The editor opens on a starter. Cancel generation to continue with that starter. Existing drafts use **More tools → AI design & writing**. See [input limits, consent and review](Handbook.md#generate-a-design-or-translate-copy).

## Basic and Advanced

Use **Basic** for visual blocks, the theme palette and inbox copy. Switch to **Advanced** for detailed layout, rules, files, screen tests and editing the complete HTML document. **More tools** groups variable settings, translation and other actions. The selected editor level is saved in this browser for your admin account when local storage is available.

The gallery renders each starter through Magento for the selected store and event. Changing the store or sample event refreshes the gallery. Use the main canvas to inspect a design at desktop and mobile widths.

## Brand Kits and global styles

Create a **Brand Kit** from the asset library to share a logo, header, footer and theme. You can define store-view overrides with fallback to the default kit. Preview the kit before applying it to a draft. Applying a kit replaces matching stock branding in the first starter block. Customized identity blocks and content elsewhere remain in place. Apply a kit again to reconcile a draft that contains duplicated stock branding from an earlier version.

A **Global style** holds the colors, font stack, canvas width, corner radius and email CSS independently of brand content. Save the current theme as a style from Advanced theme settings, or create one in the asset library. Use **Preview style** to review the design with the style, then choose whether to link the draft to future updates. The style leaves content and reading direction intact. When a draft has a linked style and a Brand Kit, the style supplies the theme and the kit supplies the identity blocks.

Resource updates create draft revisions. Subsequent theme updates retain local field overrides. In Advanced theme settings, choose **Unlink global style** to keep the current theme as independent draft settings. Published messages change when you publish a new revision.

Enter a comma-separated font stack such as `Avenir, Arial, sans-serif`. The chosen preset supplies a fallback stack when the field is empty. The recipient’s email client uses the first installed font it supports. External web fonts are unavailable in the stack editor.

Custom theme CSS applies to `.kk-heading`, `.kk-text`, `.kk-button`, `.kk-image`, `.kk-divider`, `.kk-columns`, `.kk-brand`, `.kk-note` and `.kk-link`. It supports colors, typography, font families and corner radius. This example changes the heading font and color.

```css
.kk-heading {
  font-family: Georgia, Times New Roman, serif;
  color: #045E56;
}
```

## Editing the complete HTML document

Choose **Advanced → More tools → HTML source**. You can author the HTML document from the doctype through the body. The editor opens a shell containing the visual design placeholder. Keep one of the following empty content placeholders in the body or a visible table cell.

- `<div data-kk-content="design"></div>` includes your visual blocks and Magento’s event details.
- `<div data-kk-content="event"></div>` includes Magento’s event details in your custom layout. The visual blocks remain in the draft and are available when you return to the visual layout.

Use a store or event variable such as `[[store.frontend_name]]` in text, alt text, link titles and accessible labels. The variable menu lists the event’s available values. Magento resolves the values at send time, with escaping for the placement. Use HTTPS images and links, supported static mail and telephone addresses, or built-in destinations such as `@logo`, `@store` and `@account`. Use the native content placeholder for recipient-specific links and event actions such as password reset, confirmation and shipment details.

HTML source supports email-safe elements such as headings, tables, links, lists and images. Put CSS in the head or use inline styles. Use classes starting with `email-` for source-specific styling. Styles support common email layout properties such as width, padding, borders and alignment. The editor rejects unsupported attributes, scripts, conditional markup, raw Magento directives, external stylesheets and variables in URLs. Source is limited to 30,000 bytes. Magento’s compiled template limit still applies.

Use **Preview HTML** to render an example before applying. **Apply HTML source** updates the open draft. Save and publish through the normal workflow. **Use visual layout** switches back to the existing blocks and lets you download the authored HTML first.
