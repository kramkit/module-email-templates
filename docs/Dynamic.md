# Dynamic email content

## Smart conditions and simulation

Select a block and open **Set display rules**. An AND group shows the block when all its rules match. An OR group shows it when any rule matches. Groups can contain other groups. You can use Smart Conditions alongside the existing variable-presence condition. The native event details block is always available to the customer.

| Field | Value to enter |
| --- | --- |
| Customer group | The Magento group ID, such as `0` for a guest order or `1` for the default customer group |
| Order grand total | The total in the order currency, with a decimal point when needed |
| SKU and category | The exact order item SKU, or the category ID currently assigned to an order item product |
| Country and currency | The shipping country code, with billing used for virtual orders, and the order currency code |
| Payment, shipping, order status and coupon | The Magento method, status or coupon code, such as `flatrate_flatrate` or `processing` |
| Customer type | `guest` or `registered` |
| B2B or B2C | `b2b` or `b2c`. Commerce company order information and configured B2B group IDs supply the classification |
| Tracking available | Choose **Is present**, or compare with `yes`, when the shipment should have a tracking number |

Use a currency rule alongside an amount rule in a design used across multiple currencies. Condition values that the email cannot establish do not match. An empty field operator applies to a known empty value, for example a sales order without a coupon. The canvas keeps conditional blocks editable. **Simulate smart conditions** evaluates the design against synthetic data, with optional overrides for the selected example. Switch back to the editor to continue editing.

## Preview a sales record

Open the sales record picker on an order, invoice, shipment or credit memo event. Search by internal document ID, exact order number, document number prefix, exact customer email, creation date range in UTC or order status. The selected event supplies the document type and guest or registered filter. The selected store view supplies the store filter. Results show the document number, order number, order status and UTC creation time. The read-only preview uses the existing Magento sales permissions and the Studio sales preview permission. Test messages use synthetic data.

## Tracking links

In **Email variables and tracking**, add a shipping method mapping such as `flatrate_flatrate` or a shipment track carrier mapping such as `ups`. An exact shipping method mapping takes priority. Each URL requires HTTPS and one `{number}` placeholder in its path, query or fragment. The module URL-encodes the tracking number before insertion. Presets cover DHL, UPS, FedEx, DPD, GLS, Royal Mail and Nova Post. Edit the preset when your carrier uses a regional portal.

The native Magento shipment tracking table uses the matching link for each track and falls back to Magento’s tracking link when no mapping applies. To add a separate button, enter `@tracking` as its destination. That button uses the first usable tracking link from the shipment and is omitted when the shipment has no usable link.

## Global variables

Open **Email variables and tracking**, choose the default or current store view, and add a code such as `support_signature`. Codes start with a lowercase letter and can also contain digits and underscores. Choose fixed text or a provider value, set fallback text, and optionally select the events where the variable is available. The manager shows saved sample values for the active event. The **Global variables** browser searches the active event and copies tokens such as `[[kk_global.support_signature]]` for insertion into text, subjects or inbox previews.

Default settings apply to store views until a store profile is saved. The store profile contains its own variables, tracking mappings and B2B groups. Changes apply to future deliveries and preview renders for that scope. Document exports contain references to global variables and tracking destinations. Configure those settings at the destination store when moving designs.

### Custom providers

Implement `KramKit\EmailTemplates\Model\Dynamic\VariableProviderInterface` and add it to the `providers` array argument of `KramKit\EmailTemplates\Model\Dynamic\Variables` in global `etc/di.xml`. Use a unique provider code as the array key. `fields()` returns field keys and labels. `resolve()` receives the field, event, store ID and Magento template variables. Return a single line of plain text, or `null` to use the merchant’s fallback. Synthetic previews pass `kk_simulation` and may have no corresponding transaction object.

### Verification

The focused source suite exercises nested rule evaluation, unknown context, Magento order and shipment context using test doubles, synthetic compilation, custom providers, tracking URL validation and encoding, and the record search selection and scopes. The carrier portals and production mail delivery are outside the source fixture. The DPD tracking template follows its published parcel URL format. [DPD parcel links](https://www.dpd.com/nl/en/2022/02/22/mydpd-the-new-portal-for-recipients/)
