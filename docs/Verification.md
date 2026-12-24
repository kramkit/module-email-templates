# Verification

## Local checks

Use a disposable Magento 2.4.9 developer installation with the module enabled and two working store views. Run the following from the Magento root. The test installation must offer all 38 catalog entries on 2.4.9 and inherit the subscription-success template at its first store view.

```sh
module=app/code/KramKit/EmailTemplates
php bin/magento setup:db:status
php bin/magento kramkit:email:import --store=default --dry-run
php "$module/Test/Integration.php" --local
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php "$module/Test/"
node "$module/Test/Navigation.cjs"
node "$module/Test/Recovery.cjs"
node "$module/Test/Editor.cjs"
node "$module/Test/Designs.cjs"
node "$module/Test/Designs.cjs" --presets | php "$module/Test/RenderExamples.php" --local --presets
node "$module/Test/Designs.cjs" --json | php "$module/Test/RenderExamples.php" --local
node "$module/Test/Designs.cjs" --json | php "$module/Test/RenderExamples.php" --local --brand
```

Use a valid local store code for the CLI command. Run the normal dependency injection build before PHPUnit so Magento's generated factories are available. The integration script temporarily writes draft, revision, migration, template and configuration rows inside outer transactions. It clears configuration caches and checks rollback. Auto-increment values can advance. Use only a disposable store. It builds a transport without sending it. Pass an optional `--order=123` to preview a matching test order by internal ID, exercise sales regeneration and create temporary invoice, shipment and credit memo fixtures in the rollback transaction. No customer fields are printed.

The recovery test simulates two editors in a shared browser profile, loading older copies, storage failures and clearing changes with Undo. The navigation tests check per-administrator preferences, unavailable storage, fractional time zones and clock changes. The JavaScript design check exercises all 18 styles and 38 entries, 52 block presets, sales settings, attachment controls, right-to-left defaults and escaping. The renderer tests each starter twice per store. The second pass enables canvas editing and alternates long and minimal data.

For browser regression checks, run `node "$module/Test/Browser.cjs"` with Playwright and its matching Chromium headless shell available. Set `NODE_PATH` for dependencies outside the project. Set `CHROMIUM_PATH` only for an alternate executable. Run again with `BROWSER_ENGINE=webkit` and matching Playwright binaries to check WebKit. Set `LIBRARY_ONLY=1` for the large library scenario alone. The fixture binds to loopback and simulates the admin API. For visual checks, provide `PREVIEW_FILE` with a JSON object keyed by `normal`, `long` and `minimal`, and an existing temporary `SCREENSHOT_DIR`. Generate each value by passing a JSON object with `document`, `interactive` and `scenario` on standard input to `php "$module/Test/RenderExamples.php" --local --sample`. Use a synthetic new order design. Delete temporary files afterward.

Run `node "$module/Test/QuickStart.cjs"` with Chromium and a Node.js release supporting `Promise.withResolvers`. It uses local fixture responses for delayed kit selection, switching events during a preview, invalid names, preserving branding and a repeated save request.

## Release verification for 2.2.0

The reference environment used Magento Open Source 2.4.9 with two store views. PHP 8.4.18 and 8.5.3 were exercised locally. Check the [supported platform matrix](Compatibility.md) for deployment.

| Area | Observed result |
| --- | --- |
| Unit and integration | 216 PHPUnit tests and 1,762 assertions passed on each runtime. Each integration run covered 76 event previews, transaction rollback, migration fixtures, publication, workflow, scoped assignment and local sales documents. |
| Layouts | 684 event and style combinations passed. Magento rendered 2,736 starter previews, 208 preset previews and 648 designs with repeated Brand Kit application. Each branded design retained a single logo and header. |
| Generated email | A deterministic response produced an editable guest order with separate totals and a right-to-left password email with the store logo. Tests covered draft privacy, rejection of unsupported output and preservation of event details. |
| Image and service requests | A PHP multipart upload accepted a synthetic PNG, stripped appended metadata and rejected oversized and mismatched files. A loopback HTTP fixture exercised the Ollama client with text and image input. Gemini request and response structures were checked with a transport double. |
| Authorization | A controller test with isolated request, role and model fixtures rejected six invalid requests before generation. A permitted text request and ordinary and publication previews succeeded. The local configuration kept assistance disabled. |
| Content checks | All 1,296 complete starter samples and 104 preset samples scored low in this installation. Tests covered higher scores, link checks, hidden text and suggested fixes. The [concurrent workload](Performance.md#local-content-checks-in-220) measured 80 local assessments. |
| Admin editor | Chromium and WebKit fixtures at 1440, 1024 and 768 pixels exercised the running editor, synthetic Magento previews and a simulated admin API. Checks covered collection selection, single-event generation, consent, screenshot input, reviewing, cancellation, Undo, health and publication advice. Quick Start also passed its focused Chromium checks. |
| Handbook | At widths of 390 and 1440 pixels the new generation section was reachable from the contents navigation without document overflow. All 26 distinct anchors resolved. |
| Packaging | The isolated Magento dependency injection build passed on PHP 8.5.3. All 13 XML schemas, 27 served editor assets, 38 events, 17 permission flags, both studio controllers and Composer validation passed. Both PHP versions passed syntax checks on 135 files. All 26 JavaScript files passed syntax checks. |

The shared site's database status reported one pending table for a different module. All 14 Email Studio tables and 122 column names matched the module schema and all 14 tables were empty after rollback. The shared schema was left unchanged. The local migration dry run found no legacy templates.

No live model or external recipient was used. Request fixtures verify message formats and the editing workflow. Actual output quality, model latency, delivery to real mailboxes, original third-party migration exports and usability with merchants remain separate acceptance checks. The older compatibility results below cover their named releases.

## Historical release verification for 2.1.1

The patch changes the admin editor, its tests and documentation. No PHP implementation or database schema changed. Local checks used Magento Open Source 2.4.9 with two store views.

| Area | Observed result |
| --- | --- |
| Editor history | A delayed validation reproduced a disabled Redo after Undo on the old build. The new implementation looks up the current history after applying the pending text. The regression test checks the original text, the reapplied edit and a second Undo. |
| Outdated previews | The test moves a block, delays the new preview and attempts to remove a block from the earlier toolbar. The saved block list must exactly match the moved layout. |
| Draft recovery | The browser test reloads after the local write while the preview is still pending. The separate recovery test checks late saves, a stale Forget action and recovery in another editing session. Unapplied keystrokes are outside the recovery contract. |
| Browser runs | Final Chromium and WebKit checks passed at 1440, 1024 and 768 pixels with Magento-rendered sample orders. The fixture opens a block group only if it is closed, reflecting the preserved group state. |
| Handbook | At 390 and 1440 pixels the contents navigation reached the selected heading without horizontal overflow. All 26 distinct table of contents links resolved. |
| Quick Start | Chromium verified delayed responses, keyboard operation, validation and one save after repeated confirmation. |
| Magento | On PHP 8.4.18 and 8.5.3 the unit suite passed 181 tests and 1,613 assertions per runtime. Both integration runs passed 76 event previews, test sales records, migration, review and publication checks. The module tables were empty after rollback. |
| Rendering | 912 starter previews and 208 preset previews passed. Reapplying branding to 216 designs retained one standard logo and header. |
| Installation | All 13 XML documents passed their schemas. The admin block rendered 38 events and 17 permissions. Both controllers resolved. The 27 served editor assets matched the sources. Composer validation, PHP lint for 130 files per runtime and JavaScript syntax checks passed. |

The shared installation reported one pending table for another module during the global database check. A separate read-only comparison confirmed all 14 Email Studio tables and column sets matched the declarations, with no pending operations for this module. The shared schema was left unchanged.

The browser fixtures use a simulated admin API and separately rendered Magento samples. The checks for signed-in administrators, merchant testing, production delivery and original migration data remain open below. The load timings and DI compilation results in the 2.1.0 section describe that earlier build.

## Historical release verification for 2.1.0

Version 2.1.0 was tested on a local Magento Open Source 2.4.9 installation with two store views. The 2.4.7 and 2.4.8 checks in this document apply to earlier builds. The [compatibility guide](Compatibility.md) lists the target runtimes.

| Area | Observed result |
| --- | --- |
| Unit suite | 181 tests and 1,613 assertions passed on PHP 8.5.3 and again on 8.4.18. |
| Integration | Both PHP versions passed 76 event previews, temporary sales documents, migration, conflicting edits, review and publication checks. Magento reported all modules up to date. The 14 module tables were empty after rollback. |
| Search | The integration suite found accented subjects, preview text, nested block text, edited event phrases and sales labels. It excluded deleted drafts and a private file condition. |
| Team and scheduling | The active local administrator could be found by name and ID. Lookup only returned the ID and display name. Navigation tests exercised the New York, Paris and Kathmandu clocks, invalid dates, daylight saving gaps and repeated times. |
| Templates | 912 starter previews and 208 preset previews passed across both store views. Repeating the branding operation on 216 starters preserved a single standard logo and header. |
| Installation | Dependency injection compiled on PHP 8.5 in an isolated installation with 94 module entries. The admin block exposed 38 events and 17 permissions. Both admin controllers resolved. All 13 XML documents passed their Magento schema checks. All 27 served admin assets matched the sources. |
| Concurrency | Four workers completed 120 searches during edits to a 1,000-draft library. Every result set matched. The [performance report](Performance.md) describes the two write races and measured timings. |
| Build checks | Composer validation, PHP lint for 130 files per runtime, JavaScript syntax checks and PHPStan level 3 passed. Static analysis included optional Laminas mail classes. |
| Handbook | The mobile and desktop contents lists were available at 390 and 1440 pixels. Neither page had horizontal overflow. All 26 unique contents links resolved. Of 18 external references, 17 returned HTTP 200. The export manual in the migration guide was indexed at the referenced address but returned HTTP 403 to the automated check. |

### Editor checks

The final Chromium and WebKit runs passed at 1440, 1024 and 768 pixels. The editor checks cover the three Quick Start steps and preserved selections, editing an example without creating a draft, keyboard focus, Basic and Advanced modes, named assignees and retaining an unfinished comment. They also cover canceling publication, saving on return to the library, leaving without saving, local recovery and a 65-design library with favorites, text search, saved filters and bulk selection.

Early runs caught timing problems when typing into a newly opened menu and undoing edits during preview updates. The menu now clears its previous query on close. One WebKit run timed out during draft recovery. The fixture now checks the preview request and the browser recovery copy before reloading. It also waits for focus and the relevant preview or restored text before checking results. Both engines passed the rerun. Immediate reload during a pending edit remains outside this check.

The browser fixture loads the release JavaScript and styles with a simulated admin API. The preview checks use normal, long and minimal sample orders rendered separately by Magento. Server integration, permissions and rollback checks are independent of this fixture. A signed-in end-to-end session and a timed test with merchants are still required for field acceptance.

## Historical release verification for 2.0.1

The patch was exercised on Magento Open Source 2.4.9 with two local store views. PHP 8.5.3 was the deployment target. PHP 8.4.18 was an additional local check. The previous 2.4.7 and 2.4.8 results below belong to 2.0.0. See the [version and backend matrix](Compatibility.md) before choosing a production runtime.

| Area | Observed result |
| --- | --- |
| Unit suite | 181 tests and 1,613 assertions passed on each PHP runtime. The suite includes conversion, client markup and conflicting template references. |
| Magento integration | Both runtimes passed 76 event previews, saved-order checks and temporary invoice, shipment and credit memo cases. Checks included independent edits, stale saves, approval, assignment, restoration, delivery logging, repeat migration and protected manual edits. The transaction was rolled back. |
| Design rendering | 912 starter previews and 208 preset previews across two store views passed. Reapplying branding to 216 starter designs retained exactly one stock logo and header. |
| Build | Magento dependency injection compilation succeeded with PHP 8.5 in an isolated copy of the development installation. Its generated metadata included 94 module entries. Composer validation, PHP syntax checks on 130 files per runtime and JavaScript syntax checks passed. PHPStan level 3 passed on the production PHP directories with the optional Laminas classes available. |
| Installation | All database status validators passed. The admin block rendered 38 events and 17 permission flags. Both controllers resolved. All 13 XML files passed schema checks and 26 served admin assets matched source. |
| Library and concurrency | The [load report](Performance.md) gives timings for one and four workers. With 1,000 drafts the editor-mode run verified 120 independent revisions, 960 links, 120 submissions and two contested writes. Each race had one complete winner. Cleanup removed the isolated tables. |
| Mail clients | Apple Mail opened a local multipart message with the matching sample invoice. A second right-to-left sample reproduced and then verified the fix for a split price beside a long item code. The [client tests](EmailClients.md) exercise Outlook-style conditional markup and removal of head styles locally. |
| Documentation | The English handbook passed local link and text checks. At widths of 390 and 1440 pixels its contents navigation reached the selected section without horizontal document overflow. |

### Migration evidence

The rollback suite loaded the installed storefront theme's subscription-success and guest-order templates. It created temporary Magento template rows, exercised the standard wrapper case, verified both conversions, rendered the resulting drafts and repeated the imports. The originals remained unchanged. Unmodified templates now use a single native block. Different subject, styles or body take the regular conversion path.

A synthetic ZIP included an encoded image path, a separate variable tied to the template code and a private text attachment. The checks inspected the converted content and stored bytes, replayed the import and protected edited drafts. The CLI returned 0 for a matching synthetic transaction with one validated image and one attachment. It returned 1 and a review warning for an unknown variable. In a separate test the importer skipped a file whose template ID contradicted the supplied code. These results cover the [documented import cases](Migration.md). Genuine vendor exports remain unverified.

### Interaction evidence

The Chromium and WebKit fixtures covered widths of 1440, 1024 and 768 pixels. They exercised keyboard focus after Quick Start, applying and immediately undoing an edit, saving a single revision, recovery, attachment controls and a 65-design library. The library scenario checked paging, selection across pages, the 60-item limit, workflow filtering and clearing filters. One WebKit run timed out while opening the baseline dialog. The full retry passed at all three widths. The browser fixture supplies local responses. Server-side admin rendering and database tests ran separately. The [merchant task guide](Editor.md) defines the remaining usability study.

## Historical release verification for 2.0.0

| Magento Open Source | PHP | Verified in local developer environments |
| --- | --- | --- |
| 2.4.7-p10 | 8.3.38 | Fresh install, module enablement, upgrade, schema status, dependency injection compilation and dry run. All 166 tests and 1,328 assertions passed. The rollback suite rendered 74 event previews. The two-store matrix covered 888 starter and 208 preset previews. |
| 2.4.8-p5 | 8.4 | Isolated install, module enablement, upgrade, ACL, dependency injection compilation and 456 standard and interactive previews across 38 events and six styles in one store. This was a targeted compatibility pass during development. |
| 2.4.9 | 8.5.3 and additional checks on 8.4.18 | Module upgrade, schema status, dependency injection compilation, migration CLI and rollback integration. All 166 tests and 1,325 assertions passed on each PHP runtime. The two-store matrix covered 912 starter and 208 preset previews. |

On 2.4.7-p10, guest cancellation is absent from Magento's registry. The starter harness reports the missing optional event explicitly. Its 37 other events passed. The 2.4.7 mail adapter also passed a focused native serialization check. The 2.4.8 pickup preview needed a Magento order data object and passed after the fixture was corrected. An older pinned dependency required an isolated Composer security-blocking exception during the disposable 2.4.8 compatibility installation. No project or global Composer policy was relaxed. Keep deployment dependency checks enabled. Search index creation was blocked by the local OpenSearch configuration during the isolated installations. Catalog indexing was outside these checks.

### Editor, publication and data checks

The development installation ran Magento Open Source 2.4.9. The CLI integration suite was exercised with PHP 8.4 and 8.5. Two store views used Hyvä and Luma. The following workflows were exercised.

- Installed and enabled the module, checked declarative schema status and validated 13 XML files against their Magento schemas. Rebuilt dependency injection metadata on the local installation and verified all 26 Studio JavaScript and CSS assets against the served files.
- Resolved both admin actions and the menu, verified permissions and rendered the Magento admin page block with both stores and all available events.
- Verified 912 standard and interactive previews across six styles, 38 entries and two stores. Checked subjects, HTML, text, template directives, private links and editor metadata. Also rendered the 52 palette items in 208 standard and interactive previews. The product fixture uses a sample SKU and may resolve to an empty catalogue selection. Repeated Brand Kit application left one stock logo and one header on each of 216 standalone starters. Shared layout fragments were tested separately. PHPStan level 3 was run with the optional legacy mail libraries on its analysis classpath.
- Verified scheduled publication through the cron entry point, active role permissions, rejection of self-approval, revision gates, cancellation, trash, linked resource propagation, scoped Brand Kits, baseline comparison and template coverage.
- Checked grouped rule evaluation, scoped variable substitution, sales searches, nested translation updates after inserting a block, placeholder protection and draft restoration. Verified a local QR PNG and a ZIP round-trip with inline, nested and alternate images.
- Exercised masked delivery search, stored provider receipt handling, opens, clicks and purchase attribution on synthetic records. Checked regeneration with a local test order and rejection after unassignment, without sending mail.
- Tested revision history, theme copying, publication, configuration inheritance, stale revisions, duplicate assignment targets, external edits and missing event content. Verified a selected guest order and SKU visibility.
- Built HTML and text MIME parts, captured a sample using a test transport and generated invoice, packing slip and credit memo PDFs using in-memory sales documents. Verified that mismatched order IDs suppress the sales document.
- Exercised raster upload, private attachment round-trip, wrong file types and a PDF containing an active-content marker in an isolated upload fixture.
- Round-tripped a two-design ZIP with a local image, a logo reference and a private file. Verified deduplication, destination mapping, a revision update and rejection of changed, stale and unreferenced contents. Separate tests reject unsafe paths, symlinks, oversized manifests and damaged file hashes.
- Imported a synthetic legacy ZIP through the Magento database layer, including the review, repeated apply and protection of a subsequent manual edit. Used synthetic Magento email records to exercise discovery, dry-run conversion, duplicate handling, refresh and protection of an edited draft. Checked optional legacy table and attachment mappings with test doubles and isolated media.
- Checked guest order sections, labels, item unit prices and totals against a saved local order. Verified Magento-generated PDF attachments larger than the upload limit and rejection above the total message limit.
- At 1440 and 1024 pixels, verified the editor grid, nested rich formatting, saving while typing, block search and contextual copy, screen comparison, Brand Kit controls, review and translation selectors, smart conditions, direct text editing, undo, image replacement, attachment controls, rule checks, sales controls, comparison and selective restore, package inspection and migration review. Verified that local changes survive a reload and the recovered copy can be saved immediately. Also checked the health results, baseline capture, variable search and the empty delivery dashboard. The browser fixture simulated API responses. The screen checks used three distinct Magento-rendered synthetic examples. Confirmed mobile stacking, long text and absent shipping sections and image sources in the minimal example. Magento server workflows were checked separately.

- Checked scoped global text in the published shared header and footer, a Luma footer with nested cells, contact notification publication, and direct guest cancellation assignment and restoration on 2.4.9. The admin block supplied 17 capability flags. After the integration transaction all 14 module tables were empty on the test store.
- Exercised approval requirements, experiment allocation, stop conditions, clicks, order credit, currency separation and refunds. Verified a masked coupon preview, current coupon in a regenerated customer message, and omission of an exhausted coupon. No customer message was dispatched.
- Checked attachment matrix preview and apply, idempotency, task creation and resolution, presence and independent concurrent edits. CLI verification passed a matching synthetic Magento layout and returned review-required for a fixture with an unknown variable. Checked local source HTML media, CSS body classes, legacy image warnings and resetting package-local price rule IDs.

### Browser, inbox and service checks

- Ran the Chromium fixture at 1440 and 1024 pixels. Checked Quick Start, the gallery, Basic and Advanced controls, HTML source, team review, suggestions, consent, translation preview, attachment matrix preview and synthetic PDF selection with a simulated admin API. A shared footer omitted unrelated mail and commerce controls. Adding a sales section disabled its duplicate and undo restored the choice. Comparing two local PNG fixtures detected exactly one changed pixel in four.
- Opened a fictional MIME message and its inline sample invoice in Apple Mail. Confirmed the order number, quantity, unit price and total matched after correcting the PDF sample. Local SMTP to a loopback Mailpit instance captured one message with readable HTML and plain text and the expected invoice. The inbox showed no horizontal overflow at either width. No external recipient was used.
- Exercised SPF, DKIM and DMARC parsing with fixtures and actual TXT queries for an example domain using temporary in-memory configuration. Tested the Ollama request and response format with a loopback HTTP fixture for both translation and layout suggestions. The fixture checked that protected variables and URLs stayed out of the model input. Provider receipt handling used controlled payloads.

To reproduce the offline inbox check, redirect `php "$module/Test/Inbox.php" --local` into a temporary file ending in `.eml`, open it in a test mail client and delete the temporary file afterward. This command uses fictional data, removes images and substitutes public example destinations. It does not construct an outbound transport.

## Remaining acceptance checks

| Dependency | Resume and verify |
| --- | --- |
| Merchant participants | Measure unaided completion time, errors, keyboard use and recovery with the tasks in [the editor guide](Editor.md). No user study or comparative preference score was collected. |
| Production workload | Run the [staging measurements](Performance.md) with the intended mail queue, realistic documents and representative traffic. Local timings are sensitive to host contention. |
| Original source installation or genuine export | Use an authorized staging database or original export. Follow [read-only migration verification](Migration.md), compare recipient actions and assets, then check repeat import and revision protection. Synthetic archives cannot establish compatibility for a specific vendor release. |
| Adobe Commerce and additional runtime pairs | Run the installation and two-store suite using licensed packages and the applicable PHP and database versions. Include any custom sender and theme. Repeat full regression on the exact deployment patch. |
| Authenticated admin session | The local sign-in challenge prevented live browser acceptance. In an authorized session, save, reopen, publish to a single test view and restore. The fixture and server-side admin render cover separate parts of this path. |
| Real inboxes and provider configuration | Use authorized test mailboxes in Gmail and Outlook and check real queued transport, links, images, rendering, headers, sales PDFs and authenticated provider callbacks. Local emulation cannot measure deliverability. |
| Model service | Select a running Ollama model or a configured Gemini account. Review representative output with a native speaker before saving. No live generation quality or API quota was tested. |
| Store-specific data | Check carrier destinations, product visibility and recommendations, approved review excerpts, analytics consent and paid and refunded orders on staging. Invoice, shipment and credit memo records in the automated suite were temporary and rolled back. |
