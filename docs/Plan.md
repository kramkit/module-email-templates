# Email Studio 2.2.0 delivery and acceptance checklist

The milestones below describe the scope of the combined release. See [verification](Verification.md) for exact environments, numbers and remaining acceptance checks. A local fixture covers only the behavior exercised by that fixture.

## Design and review in 2.2.0

1. Open a single event. Check consent, optional image access, generation with and without a reference, cancellation, applying and undoing. Confirm the Magento event, sales controls and mail settings survive.
2. Compare an ordinary sample with one containing high-pressure wording and misleading links. Verify the score breakdown and advisory publication behavior.
3. Open each collection from Quick Start, New design and Theme. Check six styles at a time. Render the complete event matrix and reapply branding.
4. Test with assistance disabled and repeat familiar edit, save and recovery operations. Keep setup and publishing separate from generation.

## Editor stability in 2.1.1

1. Hold a formatted edit during validation, use Undo and release the response. Confirm that Redo and a second Undo restore the exact expected values.
2. Move a block, hold the preview and try to act on the old toolbar. Compare the saved block list against the intended one.
3. Reload after the local recovery write with the preview still pending. Test an older save finishing after another tab writes its recovery data.
4. Delay branding, change the preview event and submit a draft with an invalid name. Correct the name and verify a single save even when confirmation is repeated.

## Merchant workflows in 2.1.0

1. Open a sample without publishing. Try the three Quick Start steps and verify Back retains all choices.
2. Locate a draft by name and content, star it and reload a saved view. Confirm a hidden selection cannot be published inadvertently.
3. Find tools using keyboard navigation. Restore the editor level in a fresh session on the same browser.
4. Save and review publication without replacing a store assignment. Verify separate review permissions and the local-time and UTC schedule conversion.
5. Assign a task by name and check that unauthorized or disabled administrators are excluded.

## Quality checks in 2.0.1

1. Reach a draft in a large library by name, event, store or workflow. Test keyboard navigation, selection limits, immediate undo and saved revisions in the [editor](Editor.md).
2. Inspect nested layouts, phone widths, long item references, right-to-left copy, image fallbacks and MIME attachments using the [client checklist](EmailClients.md).
3. Review database and ZIP conversions, inspect linked files and variable warnings, then repeat the [migration](Migration.md) and confirm an edited draft is protected.
4. Measure list and save latency, exercise conflicting edits, and reconcile revisions, deliveries and links using the [load harness](Performance.md).

## Feature delivery through 2.0.0

| Item | Merchant outcome | Evidence and limits |
| --- | --- | --- |
| 1 | Reapply a Brand Kit without adding a second stock logo or title | 216 starter previews after two passes. Hand-edited content is preserved. |
| 2 | Set up several events through Quick Start | Preview and save drafts before a separate assignment confirmation. |
| 3 | Switch between Basic and Advanced editing | Basic hides technical fields without discarding settings. |
| 4 | Choose a starting style from rendered previews | Six styles and a store and event selector. Browser checks used simulated endpoints. |
| 5 | Reuse fonts and CSS through linked global styles | Local field overrides, shared resource revisions and unlinking. |
| 6 | Author a validated full HTML document | Source validation, approved body classes, local media transfer and event retention checks. |
| 7 | Move individual order and document sections | Synthetic previews, selected order and temporary invoice, shipment and refund records. |
| 8 | Edit shared layouts and more notification types | Native publication and restoration, guest cancellation where available and a [custom event registration](Extensions.md) test. |
| 9 | Find products, categories, groups and price rules visually | Store-scoped search, permission checks and selection controls. |
| 10 | Recommend products related to items in an order | Order-based related products, cross-sells and up-sells. Verify link positions against the destination catalog. |
| 11 | Show eligible offers, order history and review content | Live rule checks, masked previews and customer resend checks. Uses existing primary coupons. |
| 12 | Change file rules across drafts | Preview, apply, deduplication and revision checks. |
| 13 | Include a synthetic PDF in a test | Invoice, packing slip and credit memo fixtures. Apple Mail and Mailpit used the invoice. |
| 14 | Review a message in an inbox | Apple Mail and local Mailpit checked. Gmail and Outlook acceptance remains open. |
| 15 | Detect pixel changes | Browser-local PNG comparison with adjustable tolerance, marked output and count. |
| 16 | Inspect the sender domain | TXT lookups for SPF, DKIM and DMARC. Authentication requires a received message. |
| 17 | Verify legacy conversion before import | Database and ZIP fixtures, read-only CLI pass and rejection. Original exports remain unverified. |
| 18 | Check Magento release compatibility | Three Open Source installations at different depths. Adobe Commerce and remaining PHP combinations are open. |
| 19 | Compare subject lines, designs or both | Approved variants, repeatable allocation, suspension and stop tests. No production experiment was started. |
| 20 | Translate pending fields with protected variables | Placeholder preservation and rejection, local HTTP adapter fixture and review UI. |
| 21 | Suggest copy and a visual treatment | Validated suggestions and selective application. Real model output quality remains open. |
| 22 | Collaborate on saved drafts | Presence, comments, tasks and conflict handling. Independent edits merge for review before save. |
| 23 | Receive more delivery events | SES through SNS, SendGrid and Mailgun receipt handlers with fixture tests. No live provider callbacks. |
| 24 | Attribute net paid amounts to message blocks | Template, revision, block and arm grouping with refunds and separate currencies. |

## Milestones

- **1.6** covers items 1–6 in [the editor guide](Creative.md).
- **1.7** covers items 7–12 in [commerce blocks](Commerce.md), [sales controls](Sales.md) and [mail delivery](Mail.md).
- **1.8** covers items 13–18 in [migration](Migration.md), [compatibility](Compatibility.md) and [verification](Verification.md).
- **2.0** covers items 19–24 in [the handbook](Handbook.md) and [delivery and analytics](Delivery.md).
