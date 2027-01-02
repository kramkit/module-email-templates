# KramKit Email Studio

> [Guided demo](https://kramkit.com/extensions/email-studio/#demo) · [Screenshots](https://kramkit.com/extensions/email-studio/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/email-studio/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=email-studio)

## 2.2.1-rc.1 · Staging release

The studio checks reference image data against its size limit before using it in an email design.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**KramKit_EmailTemplates 2.2.1-rc.1** is a visual editor for Magento transactional emails. Start from the storefront theme, retain Magento's event data and customer actions, then publish into the native Email Templates collection. Installation alone leaves existing mail and assignments unchanged.

## Installation

The module targets Magento Open Source and Adobe Commerce 2.4.7–2.4.9. See [platform compatibility](docs/Compatibility.md) and [verification scope](docs/Verification.md) before rollout. Use the supported PHP version for the exact Magento patch, cURL, OpenSSL, GD, DOM, mbstring and ZIP. Install the Composer dependencies in this directory's manifest at the project level when deploying by file copy. In particular, check Symfony Mime and Endroid QR Code on older installations. Allow the desired file sizes in PHP and the web server.

Extract the module archive into `app/code/KramKit/EmailTemplates/`. The directory should contain `registration.php`, `composer.json` and `etc/module.xml` directly. Follow your deployment workflow and run the following from the Magento root.

```sh
bin/magento module:enable KramKit_EmailTemplates
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml en_US
bin/magento cache:clean config compiled_config layout block_html
```

Include any other active admin locales during static deployment. Give trusted roles access under **Marketing → Communications → KramKit Email Studio** and sign back in to refresh the menu.

## First use

On an empty library, choose **Try an order email** to edit a sample for the first available store. No server draft or assignment is created until you choose to save or publish. Use **More tools** to find less frequent actions by name.

1. Use **Quick Start** to choose a store, preview a style and create branded drafts. For a single draft, choose **New design**, a design store, an assignment scope, a style and one event. The editor opens with a working draft. Multiple events create a batch of drafts.
2. Use **Basic** for everyday copy and **Advanced** for layout, data, files and testing. Click text and images in the sample preview to edit them. Select **Event details** to edit static text and configure sales sections. Keep this block for transactional links and dynamic data. Select **Email** to name the draft and edit its subject and inbox preview.
3. To return to the library with unsaved edits, choose **← Designs** and **Save and return**. You can also keep editing or leave without saving.
4. Check rules under **Files**. Review **Desktop**, **Mobile**, **Text** and **Screen tests**. Save the draft, reopen it and use **Send test** with a controlled mailbox if your role and mail settings allow it.
5. Choose **Publish…** to review the design, event and store. Keep **Publish to Magento** to create or update a native template. Choose **Publish and assign** to change the event configuration too. Republishing updates existing uses of that template ID.
6. Use **History** to recover an earlier design and **Restore previous assignment** to undo a managed configuration change. These actions have different purposes.

Open **More tools** on the designs page. Select **Import ZIP** to review packaged designs and their files. Choose **Migrate templates** to convert existing transactional templates to drafts. For command-line migration, start with `php bin/magento kramkit:email:import --store=default --dry-run` and review the store code and event mappings.

Browse 18 editable designs in three collections. With model assistance enabled, select one complete email and choose **Design with AI**. A description or a redacted screenshot can guide the layout. Review the result before applying it. See [generation and consent](docs/Handbook.md#generate-a-design-or-translate-copy).

Open **Health check** for a local spam-risk score and suggested changes. The single-design publication review repeats moderate and high findings. Check actual delivery separately.

## Workflow guides

- [Large libraries and performance measurements](docs/Performance.md)
- [Email client checks and rendering fallbacks](docs/EmailClients.md)
- [Quick Start, global styles and full HTML](docs/Creative.md)
- [Movable sales sections, catalog pickers and order-driven content](docs/Commerce.md)
- [Shared layouts and custom events](docs/Extensions.md)
- [Rich editing, nested layouts and 52 presets](docs/Editor.md)
- [Rules, carrier mappings and variable providers](docs/Dynamic.md)
- [Experiments, revenue, logging, resend and provider receipts](docs/Delivery.md)

Read the [merchant handbook](docs/Handbook.md), [sales controls](docs/Sales.md), [migration guide](docs/Migration.md), [mail behavior](docs/Mail.md), [verification guide](docs/Verification.md) and [implementation plan](docs/Plan.md).

## Operations

When upgrading from 2.0.1 or 2.1.x, refresh generated dependencies and the admin static files together. Reload open editor tabs after saving any work. This release changes no database tables. Editor preferences are personal to the current browser and administrator.

For upgrades from 1.x, back up Studio data and files, run the deployment steps above, and review role permissions. The upgrade adds team, experiment and receipt tables. Reapply a Brand Kit to old drafts that still contain duplicate starter branding. Republish reviewed revisions to add block identifiers for revenue reporting. Existing assignments stay in place.

Configure optional design, writing and translation assistance at default scope only. Choose a model that supports JSON and, for screenshot input, image understanding. Review what data editors may share with the selected model. The handbook covers consent, suggestions, team review, screenshot comparison and sender DNS checks.

Enable Magento cron. The default group checks approved publication schedules every minute and prunes delivery records daily at 03:23 UTC. The scheduling account must remain active with edit, schedule and publish access. Check **Coverage** for failed releases. The delivery log, engagement tracking, resends and provider callbacks start disabled. Apply the corresponding permissions separately. Restrict resource and variable management to trusted administrators.

Public images live under `pub/media/kramkit/email`. Keep `var/kramkit/mail` private, persistent, backed up and readable by every email worker. Uploaded files may still be referenced by revisions or already delivered messages. Removing files manually can break those references.

Before disabling this module, restore managed assignments and review any manual uses of its templates. Product blocks, sales formatting and delivery rules require this module at send time. An uninstall can remove draft history and recovery data. Back up the database and assets first.

Released under the [MIT license](LICENSE).
