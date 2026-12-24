# Email client rendering

The compiler places the visual design in a fluid table capped at the theme width. Classic Outlook for Windows receives a conditional table with that width. Image blocks use a numeric width and remain fluid within their available space. In column layouts their maximum desktop width follows the configured lane percentages and the normal block padding. The light image remains available when a client ignores the optional dark-image styles.

The mobile rules stack configured columns and Magento order-detail cells at widths up to 520 pixels. Essential spacing, copy wrapping, images, and buttons have inline fallbacks. Gmail for non-Google accounts on mobile can strip stylesheets, so columns may remain side by side there. Gmail's own dark-theme transformations can change colors. [Gmail CSS support](https://developers.google.com/workspace/gmail/design/css)

Classic Outlook for Windows uses Word-based HTML processing. Its handling of long unbroken text, buttons, and image spacing may differ from new Outlook for Windows and Outlook on the web. When editing a Full HTML layout, use percentage widths for tables that must shrink and size images for their enclosing cells. The compiler retains merchant and native Magento layout markup inside the generated tables. [Microsoft email rendering guidance](https://learn.microsoft.com/en-us/troubleshoot/dynamics-365/customer-insights/journeys/email/email-troubleshoot-rendering)

## Local regression checks

Run the check from the local Magento project with the module installed.

```sh
module=app/code/KramKit/EmailTemplates
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php \
    "$module/Test/ClientCompatibilityTest.php"
```

The tests compile a synthetic order with two levels of columns, a long unspaced item reference, Latin and right-to-left copy, alternative image sources, and an example action link. They inspect table structure after enabling the Outlook conditional branch and after removing head styles. They also verify mobile media rules, the Full HTML design and event slots, plaintext details, and the editor's row and lane targets. These are local markup checks that run without a network or mail transport.

## Long order lines

Check the price next to a long SKU. On desktop, cells in the last column of the native item table use normal word wrapping. Other cells can break long references. Narrow screens allow the last column to wrap as well. A local Apple Mail check reproduced a split total, then confirmed that the corrected fixture kept both the heading and amount on one line. The input used a short euro amount and right-to-left text. Test long currency labels separately.

## Inbox verification

Use the store's configured mail transport with authorized test recipients and synthetic data. Exercise a normal store view and a right-to-left store view. Use a message with long customer or product text, an item table, images, and an action. Check the delivered HTML, since Magento directives and order data affect message size.

| Client | Check in the delivered message |
| --- | --- |
| Gmail web and Gmail on Android and iOS | Preheader, image proportions, readable totals and action, narrow-width stacking where media rules are supported, and the end of the message after personalization. |
| Classic Outlook for Windows | Message width, narrow-lane images, order table, light image fallback, and the clickable action. Test the display scaling used by recipients. |
| New Outlook for Windows | Image proportions, reading order, link targets, and the order table at narrow and wide reading-pane widths. |
| Apple Mail on iOS | Stacking, reading order, long item text, and visibility of the action with images blocked and in light and dark appearance. |
