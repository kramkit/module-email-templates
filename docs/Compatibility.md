# Platform compatibility

Use a current patch release and a PHP version listed for that platform in the [Adobe system requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements).

| Magento Open Source or Adobe Commerce release | PHP target | Native mail backend |
| --- | --- | --- |
| 2.4.7 | 8.2, 8.3 | Laminas |
| 2.4.8 | 8.3, 8.4 | Symfony Mime 6.4 |
| 2.4.9 | 8.5 | Symfony Mime 7.4 |

The 2.0.0 release checks covered Open Source 2.4.7-p10, 2.4.8-p5 and 2.4.9 at different depths. Review [the test matrix](Verification.md) before deployment. Adobe Commerce and its edition-specific modules require a separate installation check. The guest cancellation event appears only on versions that register it.

For the 2.2.0, 2.1.1, 2.1.0 and 2.0.1 checks on Open Source 2.4.9, see [verification](Verification.md). Use the [email client guide](EmailClients.md) to check theme markup independently from the PHP and transport checks.

The module uses the native Magento message and transport on each release. It constructs plain text, HTML, and attachments as one MIME tree. On 2.4.7 a compatibility adapter writes that tree and any delivery metadata into Magento's Laminas message. The adapter checks for a compatible backend before changing the message. Custom transactional mail transports should preserve the body and headers from the native message for attachments and tracking to work.

Sales layout customization uses PHP's DOM extension. It handles the implicit table bodies in native Magento layouts and keeps Magento's original output when it cannot identify the expected sales sections.

For a new environment, verify Composer dependency resolution, module enablement and DI compilation on the actual Magento edition and PHP version. Check a sales template with modified sections and a captured sample with plain text, HTML, and an attachment. Use the store's configured mail transport for a separate delivery check if provider events are enabled.
