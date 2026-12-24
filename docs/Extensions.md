# Shared layouts and custom events

## Publish a shared header or footer

Choose **New design** and the Magento header or footer for the intended store. Replace the sample copy and use the store logo, links and global variables as needed. A shared layout has no Event details, independent subject, custom document shell or delivery attachments. Review its design and then send a separate native test message that includes the shared layout.

Publication keeps the active theme's surrounding markup, including the opening and closing wrapper tags that belong to different files. It replaces the contents of the single matching table cell with class `header` or `footer`. Nested contact tables are supported. A missing, ambiguous or incomplete cell requires a compatible theme override or a Brand Kit applied to individual designs. Global variables use the shared layout's own event key. Full Studio designs render their own wrappers.

## Register a storefront event

In the integration module, register an HTML template for the frontend area through Magento's `etc/email_templates.xml`. Use a unique ID and a real configuration path whose value is the selected template identifier. Register the same ID under `additionalEvents` in global `etc/di.xml`. The built-in catalog takes precedence. An optional module that has no registered template is skipped.

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <type name="KramKit\EmailTemplates\Model\Library">
        <arguments>
            <argument name="additionalEvents" xsi:type="array">
                <item name="workshop_booking_confirmation" xsi:type="array">
                    <item name="label" xsi:type="string">Booking confirmation</item>
                    <item name="group" xsi:type="string">Bookings</item>
                    <item name="path" xsi:type="string">workshop/email/confirmation</item>
                    <item name="scope" xsi:type="string">stores</item>
                    <item name="heading" xsi:type="string">Booking confirmed</item>
                    <item name="preheader" xsi:type="string">Your workshop details</item>
                    <item name="tokens" xsi:type="array">
                        <item name="booking_ref" xsi:type="string">Booking reference</item>
                        <item name="store.frontend_name" xsi:type="string">Store name</item>
                    </item>
                    <item name="sample" xsi:type="array">
                        <item name="booking_ref" xsi:type="string">DEMO-104</item>
                    </item>
                </item>
            </argument>
        </arguments>
    </type>
</config>
```

Pass `booking_ref` in the Magento sender's template variables. The designer can use `[[booking_ref]]` in supported fields. Use synthetic values only for the sample. Existing core sample fields take precedence. Choose `stores` for store-specific assignment or `default` for global assignment.

If the sender uses the fixed string ID directly through Magento's TransportBuilder, include `<item name="direct" xsi:type="boolean">true</item>` alongside the path. Set the store in the template options. A valid numeric assignment at that path will replace the exact registered string identifier for that send. Keep third-party senders that already read the selected configuration path on their normal workflow.

Refresh dependency injection and configuration caches. Check preview, subject, publication, a captured delivery to a test mailbox and restoration of the previous assignment. Custom senders, nonstandard mail transports and edition-specific events require their own integration tests.
