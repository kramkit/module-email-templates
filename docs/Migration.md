# Migrate email templates

Email Studio can convert supported legacy email templates, variables and attachments into editable drafts. Only import material you have permission to use. Choose the active Magento database or a ZIP export as the source. A ZIP can be imported on a Magento installation without the original extension.

## Review a database template

Open **Email Studio → More tools → Migrate templates**, choose the destination store view and select **Magento database**. The scan lists Magento transactional templates with recognized legacy flags or markers. If a record is absent, find its numeric ID in **Marketing > Communications > Email Templates** and enter it manually.

The importer checks the store view’s effective Magento configuration, including inherited settings, and the original template code or configuration path. If an ID points to several events, choose the intended destination event explicitly. Check the recipient type for registered and guest events.

## Review a ZIP export

If the source extension supports bulk exports, select the email templates in **Marketing > Communications > Email Templates** and choose **Export** from the actions menu. In the destination Email Studio, choose **More tools → Migrate templates → ZIP export**, select the destination store and upload the ZIP.

If the ZIP is the only remaining copy, upload it directly. The importer looks for JSON template records, related variable and attachment records, and referenced media files. Use the same archive origin label for subsequent exports from the same installation. Assign distinct origin labels when importing from different installations that may reuse the same template IDs.

The export’s template fields determine the suggested event. Choose a destination event explicitly when the export lacks an event or configuration path. Source database IDs in the ZIP do not need to exist on the destination installation. Use the source store view’s copy and language for the destination.

An unchanged copy of a Magento event can use one native block and inherit the original subject. The importer compares the event, body, subject and styles with the destination store theme. Standard header and footer wrappers are allowed. Edited copy takes the normal conversion path. Compare those blocks with the native event before publishing to avoid repeated content.

A separate variable or attachment needs a template reference. If its ID and code disagree, the importer skips that association and adds a warning. A reference to a template outside the export does not attach to any local draft.

The JSON structure can vary between exporters. The importer recognizes named template, variable and attachment collections, including separate `templates.json`, `variables.json` and `attachments.json` members and Magento’s standard field names. Check the read-only migration report for unrecognized members. Compatibility with every vendor export version has not been verified.

If a ZIP uses an unrecognized export layout, build a ZIP from the template records and accompanying files you already own. For example, put the following into `templates.json`:

```json
[
  {
    "template_id": 42,
    "template_code": "Workshop order receipt",
    "orig_template_code": "sales_email_order_template",
    "template_subject": "Order {{var order.increment_id}}",
    "template_text": "<h1>Your workshop order</h1><p>{{var care_note}}</p>",
    "template_styles": "h1 {color:#223344;}"
  }
]
```

Add linked fixed variable values in `variables.json`, such as `[{"template_id":42,"code":"care_note","value":"Keep your receipt."}]`. Add linked attachments in `attachments.json`, using fields such as `template_id`, `file_path` and `recipient_filename`. Both collections also accept `template_code` to link a record by the template's exact name. For a record shared by multiple templates, use a `template_ids` array. If an ID or name matches several templates, provide the source `store_id` so the importer can resolve a single match. Use unambiguous relative paths for packaged images and attachments, such as `images/workshop.png` in the HTML and ZIP. If several ZIP members match a reference, use the full path of the intended member. Use a valid ZIP with up to 60 templates, 128 entries and 24 MB total. ZIP entries are read in memory.

## Import from the command line

Run from the Magento installation root. These examples use the `default` store view with the `en_US` locale. Replace `default` with your store code or ID.

```bash
php bin/magento kramkit:email:import --store=default
php bin/magento kramkit:email:import --store=default --template-id=42 --source=sales_email_order_template
php bin/magento kramkit:email:import --store=default --template-id=42 --source=sales_email_order_template --apply
```

The first two commands are read-only. Add `--dry-run` to make that explicit. Repeat `--template-id` to select more records.

```bash
php bin/magento kramkit:email:import --store=default --archive=/path/to/templates.zip --origin=workshop
php bin/magento kramkit:email:import --store=default --archive=/path/to/templates.zip --origin=workshop --apply
```

The ZIP report prints a key for each record. Use `--archive-key` with a reported key to limit the run to that record. Repeat the option to select several records. To override event detection, include `--source` and identify the templates using `--template-id` or `--archive-key`.

The report shows the original record, destination event, expected or completed operation, draft ID when available, and asset or conversion warnings. A nonzero exit status indicates that at least one selected template could not be processed. Other valid templates in the same run can still be imported.

## Verify an actual source without importing

The following `--verify` commands audit an authorized source installation or an original export before migration.

```bash
php bin/magento kramkit:email:import --store=default --verify
php bin/magento kramkit:email:import --store=default --template-id=42 --source=sales_email_order_template --verify
php bin/magento kramkit:email:import --store=default --archive=/path/to/original-export.zip --origin=workshop --verify
```

This mode reads every selected record, resolves its destination event, converts and validates the draft, checks referenced local or packaged media and attachments, then renders the converted message with synthetic event data. It does not save drafts, write migration ledger entries, copy assets, publish, assign, send email, execute legacy template directives or select a real sales entity. It prints event mappings, counts and review warnings without printing source or rendered message bodies. Keep reports private because warnings can contain variable names, asset filenames or archive member names.

Unlike the default dry run, verification also exercises the destination renderer. An exit status of `0` requires at least one selected record, successful rendering and no remaining conversion, attachment, media or preview warnings. Status `1` means a record failed or needs review, no templates were found, or the archive has review warnings. Status `2` means invalid command arguments or an unusable source/store selection. All selected records are attempted after individual template failures. `--verify` cannot be combined with `--apply` or `--refresh`. The `--dry-run` option is optional. No warning acknowledgement or automatic apply follows verification.

Warnings about unsupported placeholders identify safe variable names or directive types. Re-create unsupported code expressions, conditions, custom layouts and actions in the editor; do not treat omitted content as accepted. Check media and attachment warnings against the source before applying. Remote image and store-logo availability require manual review; this command does not download remote images. A successful report can include matched attachments validated in memory. Confirm recipient filenames, enabled state and delivery on a saved draft using an authorized test send. Rendering uses destination store/theme configuration, so native templates and customizations should also be reviewed there.

For vendor acceptance, retain the vendor/version, Magento/PHP versions, source-store locale, selected record IDs or archive keys, event mapping, report and exit status in private acceptance records. Review the sanitized original and converted previews side by side, save a draft only after resolving warnings, and verify the resulting editable blocks, required actions, attachments and test delivery. Record unsupported cases explicitly. A successful synthetic render demonstrates destination conversion/rendering only; it does not prove pixel equivalence, real sales data or email delivery.

The automated migration tests use synthetic records and ZIPs with standard Magento field names. The rollback suite also loads newsletter and guest-order content from the installed Magento theme, creates temporary database records and checks conversion and repeat import. They do not establish acceptance against an installed vendor extension or a genuine vendor export. Vendor versions/export schemas remain unverified until the above checks have been completed with authorized actual source data. Keep private exports and template bodies outside the module and release packages.

## Check the conversion

The review places the sanitized original layout alongside the converted email. The original shows inert placeholders and the converted preview renders sample data from the destination event. Links and images are inactive during this comparison. Review the warnings and see the matched image and attachment counts before creating the draft.

The importer turns supported headings, paragraphs, links, images and dividers into editable blocks. It retains compatible colors, alignment, font sizes, inline emphasis, spacing and message width. Recognized event variables remain dynamic. Supported fixed variable values become editable text in the draft. A value from the source store view takes precedence over a global value. Conflicting definitions within the same store view are skipped and reported. Unsupported code-based values, conditions, custom layouts and styles are reported for manual review.

The standard Magento event block preserves actions and event data such as account links, sales items, totals and addresses. An exact, matching Magento item layout maps directly to the standard event block. Other recognized sales layouts are replaced at their original position with a review warning. Otherwise the event block is appended. Edit repeated copy and verify required actions.

The importer copies validated PNG, JPEG or WebP assets from recognized local media paths or from referenced ZIP entries. Available HTTPS references and store logos remain available in the draft. If a ZIP image points to a missing local file, upload a replacement in the editor.

Directly linked static attachments must meet Email Studio’s format and size limits. A recognized sales PDF type can be retained when it matches the destination invoice, shipment or credit memo event. Review skipped file references, legacy attachment rules, recipient filenames and the store view’s delivery settings. Read-only previews and reports do not copy files. An apply operation stores matched files in Email Studio’s private attachment storage.

Preview and test the finished message through Email Studio. Apply publication and store assignment separately when the draft is ready. Imports leave the original templates and live assignments in place.

## Re-import a source template

Email Studio tracks database imports by original template ID, destination store view and event. For ZIP imports it tracks the archive origin and template identity with the destination store view and event. Repeating the same import skips the existing draft. For an eligible refresh, use the same mapping with `--refresh` or select **Refresh an unchanged previous import** in the admin.

A refresh creates a new revision only when the converted result has changed and the imported revision remains in draft status without subsequent edits. Published, assigned, trashed and reviewed drafts are protected. Recover a trashed draft in Email Studio before opening it.
