# Changelog

## 2.2.1-rc.1

The studio checks reference image data against its size limit before using it in an email design.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 2.2.0

- Added complete editable email suggestions from a description, an optional reference screenshot or both. Each request requires consent. The review step offers a sample, a revision path and one-step Undo after applying.
- Added local spam-risk scoring with a breakdown and recommended fixes. The single-design publish dialog surfaces moderate and high findings.
- Added 12 starter designs in the Editorial and Retail collections. Quick Start, New design and Theme show six styles at a time. Click a thumbnail to choose its layout.
- Reused the existing optional assistance configuration. Screenshot input also requires upload access and an image-capable model. No database changes are required.

## 2.1.1

- Fixed Redo after Undo during rich text validation. Changes stay with the edited block when the layout moves or the preview changes.
- Ignored actions on superseded previews. Replaced pending preview and text search requests when the input changed.
- Protected newer local drafts from late saves in other tabs. Opening a sample leaves the recovery copy alone. Undoing all changes clears the current edit's obsolete copy.
- Preserved the block list position and expanded groups. Improved keyboard focus, error messages and feedback during longer requests.
- Stabilized Quick Start when previews or Brand Kits arrive late. Preserved draft names and focused invalid entries. A pending confirmation cannot submit twice.

## 2.1.0

- Added an editable first-order example and a three-step Quick Start. Select common groups, change the design and review named drafts without losing earlier choices.
- Simplified the library and editor toolbars. More tools groups actions by task, with search, arrow-key navigation and Escape to close.
- Added favorites, saved filters and an optional search of saved subjects, inbox copy and block text. Selections stay intact when filters change. Hidden selections pause bulk actions until the user resolves them.
- Remembered Basic or Advanced mode per administrator in the current browser. Adapted library rows to narrower screens.
- Added Save and return when leaving the editor with changes. You can also keep editing or leave without saving.
- Combined the preview summary, store scope, publication choices and explicit confirmation in one dialog. An optional save step handles unsaved edits.
- Added teammate lookup by name and local scheduling with a UTC preview and clock-change checks. Existing roles, approval rules and publication checks still apply.

## 2.0.1

- Paged the library, added workflow filters and a clear action, and limited thumbnail loading to the visible page. Selection stays within the 60-design batch limit.
- Restored keyboard focus after Quick Start and synchronized Undo with pending inline edits. Saving one draft returns its exact revision and history in the same request.
- Corrected nested image widths, separated mobile styles from dark-mode rules, and kept ordinary order totals together alongside long item references.
- Preserved an unmodified storefront template as a single native event block when its source, body, subject and styles match.
- Improved ZIP matching for linked variables, attachments and encoded image paths. Conflicting associations require review. Read-only verification counts validated assets.
- Batched delivery link inserts, indexed cross-store duplicate checks and ordered database locks for overlapping selections.
- Added repeatable load, client and migration checks. No schema changes are required by this patch.

## 2.0.0

- Added subject and design experiments for approved sales publications, stable recipient allocation and separate currency totals for credited revenue by template, revision, block and arm.
- Added optional translation, copy and layout suggestions with consent, a local model adapter, a Gemini adapter and placeholder checks.
- Added presence, revision and block comments, tasks and conflict-aware merge proposals. Added SES, SendGrid and Mailgun receipt handling.
- Corrected regenerated sales coupon output, shared variables and nested Luma footer handling. Preserved approved HTML body classes and packaged local source images. Coupon rules require destination selection after package import.

## 1.8 milestones

- Added optional fictional invoice, packing slip and credit memo PDFs, a local MIME fixture, browser screenshot comparison and sender TXT checks.
- Added read-only migration verification and expanded platform checks. See [verification](docs/Verification.md) for environments and remaining external checks.

## 1.7 milestones

- Added movable sales sections, contact and cancellation events, shared header and footer publishing and event registration through dependency injection.
- Added catalog pickers, purchased-product recommendations, price rule offers, status timelines and review content. Added preview and batch changes for attachment rules.

## 1.6 milestones

- Reconciled matching starter logos and headings when applying a Brand Kit.
- Added Quick Start, Basic and Advanced controls, rendered gallery previews, font stacks, linked global styles and a validated full HTML editor.

## 1.5.0

- Added ZIP and database migration with inert original previews, editable conversions and protected imports.
- Added PHP 8.2 and 8.3 support paths, portable sales markup handling and a native Laminas mail bridge. See the verification guide for the tested environments.
- Added local QR generation and relationship-based product recommendations. Hardened translation matching and package portability.

## 1.4.0

- Added store translation review, placeholder checks, revision approval, timed publication, recoverable drafts and a coverage dashboard.
- Added opt-in delivery history, safe sales notices, engagement and purchase metrics, Postmark callbacks and retention controls.
- Added saved rendering baselines with side-by-side browser comparison.

## 1.3.0

- Added global text variables, provider extensions, carrier mapping, multi-level conditions and sample simulation.
- Added health findings, direct block navigation, optional public URL probes and dark mode simulation.

## 1.2.0

- Added inline formatting, source editing, drag placement, nested columns, block search, context menus and keyboard shortcuts.
- Added scoped Brand Kits, versioned library resources, usage reports, draft recovery, quick previews and sales record search.

## 1.1.0

- Added on-canvas editing for plain text, native wording and image blocks.
- Added side-by-side revision review, selective recovery, phone-width checks and campaign tagging.
- Added ZIP packages for multiple drafts with local media, attachments, destination mapping and reviewed revisions.
- Added ordered, conditional attachments, shared rules, configurable store delivery policy and a rule simulator.
- Added granular sales sections, item details, thumbnails, labels and total row controls.
- Added legacy conversion through the admin and CLI with dry runs, refresh protection and a migration ledger.
- Requires PHP 8.4, DOM, ZIP and the declarative schema upgrade. Existing single-file delivery settings remain readable.

## 1.0.0

- Added the Email Studio workspace and a catalog for 34 storefront events with six starting styles.
- Added responsive content blocks, store-aware products, editable native wording, conditional variables, image upload and right-to-left design.
- Added desktop, mobile, text and controlled sales previews, sample export and test messages.
- Added draft history, scoped publication, configuration recovery, batch actions and design exchange.
- Added plain-text MIME alternatives and optional fixed and matching sales PDF attachments.
