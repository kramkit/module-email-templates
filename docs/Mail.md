# Mail delivery

A published HTML design can include a plain-text alternative and up to eight ordered attachments. The multipart message retains Magento's rendered HTML. Plain text is derived from that HTML and approximates its layout. Sample sends use synthetic content. The sender can select one generated sample invoice, packing slip or credit memo where PDF delivery is permitted. A sample excludes private files, real customer records and published attachment rules.

Check multipart delivery using the [email client guide](EmailClients.md). For local measurements of message assembly and delivery logging, see [performance](Performance.md).

## Manage files across drafts

In the Studio library, choose **Attachment matrix**. Save the source and destination drafts first. Select the rules, destinations and operation. Adding fills gaps, merging also updates matches, removing drops matches and replacing clears all unselected rules. A match uses the shared ID, file contents or automatic document type. Check the before and after lists for every target. Confirm to save revisions in one operation. Reload if an editor changed a revision. Publish separately.

## Configure attachments

Open the design's **Files** panel. Add a private file or use **Add matching sales PDF** for a new invoice, shipment or credit memo event. Use **Name in Studio** to identify the rule and **Recipient filename** to set the filename seen by recipients. Keep the extension appropriate for the file format. Move rules into delivery order and clear **Send this attachment** to keep a rule in the design for later use. Publish the design to send the new configuration.

Uploaded files support flattened PDF, UTF-8 TXT, UTF-8 CSV, PNG and JPG or JPEG. Each uploaded file is limited to 2 MB. Magento-generated sales PDFs count toward the combined limit only. Images can be up to 8 megapixels. The combined raw attachment limit is 8 MB. Use trusted documents that are safe to share with every recipient covered by the rule. For new uploads, the PDF screen rejects interactive features and compressed object dictionaries. Export a flattened copy with uncompressed object dictionaries if the original PDF is rejected.

Sales emails can apply either or both attachment conditions. **Match any SKU** uses exact, case-sensitive matches against line item SKUs on the order. Separate SKUs with commas or new lines. **Minimum order total** compares the order's grand total in the order currency, including equality. A rule with both fields requires both to match. Missing or inconsistent order context omits the conditional attachment.

For matching sales PDFs, the recipient filename can contain `{increment_id}` for the document number and `{order_increment_id}` for the order number. Magento generates the document from the persisted entity only when it matches the email's document, order and sending store. Missing or mismatched context omits the PDF.

## Check and reuse rules

Select **Test attachment rules** to evaluate a sample grand total and comma-separated SKU list against the design store's current format policy and global switch. Results explain disabled rules and conditions that did not match. The examples use fictional document numbers. This check creates no PDF, retrieves no order and sends no email. A real document must also match the order, event and store at send time.

**Apply files to drafts** replaces the entire attachment list on each selected destination. This includes disabled rules and conditions. An empty list clears attachments. The batch rolls back if any destination is stale or incompatible. Publish each affected design separately when ready.

## Store configuration and storage

In **Stores > Configuration > Sales > KramKit Email Templates > Email Attachments**, **Send Attachments** is a global switch. **Allowed Attachment Formats** inherits through the Magento store configuration hierarchy and uses the sending store view. Disallowing PDF also omits matching sales PDFs. These settings apply at send time. Existing single-PDF and matching-PDF settings continue to work after upgrading. Previously uploaded PDFs retain their original content checks.

File contents are stored by SHA-256 digest in the private Magento `var/kramkit/mail` directory. Back up that directory together with the design data. Magento checks the stored digest and content before attaching a file and assigns the MIME type for its validated format. Missing or damaged files, PDF generation errors and messages exceeding attachment limits stop transport creation.

Attachment delivery requires a published template ID, a sending store view, and a compatible Magento HTML email message. See [platform compatibility](Compatibility.md) for the native MIME implementations.
