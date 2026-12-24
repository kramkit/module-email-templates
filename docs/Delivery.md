# Email delivery and analytics

Open **Marketing → Communications → Email Studio** and choose **Delivery & analytics** to look up retained deliveries. Configure these features in **Stores → Configuration → Sales → KramKit Email Templates → Email Delivery and Analytics**. Delivery logging, safe resend, analytics and provider receipts start disabled.

## Delivery log

With logging enabled, sends built through Magento's template transport appear as an attempt per distinct intended recipient. The log records the store, template identifier and known event, matching sales reference, masked recipient and transport result. The exact recipient filter expects a complete email address, preserves the case of the local part and normalizes the domain. The template filter accepts an exact template ID or event code. The delivery permission controls access to the log, and the Magento sales view permission controls access to order numbers.

**Submitted to transport** means the configured Magento transport returned successfully. **Transport failed** means the transport raised an error. **Awaiting result** can remain after an interrupted process. Authenticated receipts from Postmark, Amazon SES, SendGrid and Mailgun can identify delivery to the receiving mail server or a bounce. Sample previews, messages sent outside the template transport, and failures that occur before the transport is invoked fall outside this log.

Addresses are masked in the UI and indexed with Magento's keyed digest. The database holds no raw recipient addresses, subjects, bodies, attachments or SMTP failure details. Rotating Magento's encryption key changes the lookup digest for future requests, so recipient search, resend and event matching on older log entries may stop working. Retention defaults to 30 days and accepts 1–90 days. The daily cron purges expired logs and their related click records. Lowering retention excludes older entries immediately and purges them on the next run.

## Safe resend

Enable **Allow Safe Sales Resends** for the relevant store and grant **Resend safe sales notices** together with delivery access and the matching Magento sales view and email permissions. Check the store's original order, invoice, shipment or credit memo email setting. A safe resend renders a plain-text notice in the store locale from a fresh sales record. It contains only the order reference, the relevant document reference and a short store contact instruction.

Safe resend is available for original order confirmations, invoices, shipments and credit memos sent to a single recipient matching the persisted order customer email. The address, store and sales reference must still match. Confidential events such as password reset, account confirmation, subscription confirmation, order comments and pickup notices are ineligible. A resend carries no original body, template variables, tracking links, payment data, addresses, CC, BCC or attachments. Use Magento's intended customer workflow to issue any new confidential link.

As a separate opt-in, enable **Allow Regenerated Sales Emails** and grant sales preview access. The confirmation can then offer the current design for a numeric template. Regeneration is limited to the currently assigned, unchanged Email Studio template for that store, event and recipient. It uses current sales data, generates fresh HTML and text and omits attachments. Removed assignments, mismatched records and unsupported content stop the operation. Check the recipient and current design before confirming.

The resend log identifies the original delivery and the acting admin. One resend attempt is reserved per original delivery, including when a transport error leaves the submission outcome uncertain.

## Engagement and purchases

Enable opens, clicks and purchase attribution separately where your store has permission to collect those signals. They are scoped by store view and require delivery logging. Tracking is limited to eligible single-recipient sales confirmations and newsletter subscription success messages generated from a published Email Studio design over HTTPS. Opens use an image request. Clicks cover eligible campaign-tagged storefront home links and canonical catalog product links. The click endpoint reconstructs a public storefront or product URL from the store and numeric product ID. Account, checkout and tokenized URLs, external URLs, and arbitrary query arguments stay as originally rendered. Expired click links still open their public destination.

The log stores engagement timestamps, pseudonymous references and product IDs. It uses no tracking cookies and stores no user-agent or IP address. Image proxies and link scanners can generate signals. Blocked images, untracked destinations and forwarded email can affect attribution. Purchase attribution matches a checkout order to the most recent eligible first click in the same store using the matching recipient digest within seven days. The recommendation metric additionally requires that a product clicked in the attributed message appears on the order. The purchase metric records successfully placed storefront orders, including checkout via REST or GraphQL.

Public campaign links preserve their UTM campaign. Click-tracked product links without a campaign receive `kramkit_recommendations`. If KramKit Google Analytics is installed, its normal consent and tagging settings apply when the browser visits the landing page. Email Studio sends no direct Google Analytics events. Recipient and delivery tokens are excluded from the destination URL.

## A/B experiments

Grant the email experiment permission alongside delivery and publish access. Enable **Log Email Deliveries** and **Run Email Experiments** for the test store view. In Email Studio, save two designs for the same order, invoice, shipment or credit memo event and store view. Have a separate admin approve each revision through the review workflow. Publish both, assign the control to the event, and leave the variant unassigned. Keep the native sales block and delivery settings identical. For a subject test, change only the subject. For a design test, keep the same subject. Choose **Subject and design** to change both.

Open **Delivery & analytics → A/B experiments**, select the store view and the two publications, and choose a variant share between 1% and 50%. Starting the test leaves the Magento assignment with the control. The experiment consistently assigns the same verified customer recipient to the same arm. It only includes original sales messages addressed solely to the customer on the matching sales record. Edited or reassigned publications suspend the experiment. Stop the old experiment before starting a replacement. A variant rendering failure falls back to the control outside the recorded experiment.

The report shows retained submissions and recorded engagement for each arm. Open, click and purchase settings control those outcome signals separately. To end the test, choose **Stop**. If the variant should become the default after a test, restore the control assignment and assign the selected design through the normal publishing workflow.

## Attributed revenue

Grant the sales order view permission alongside delivery access. Enable **Measure Attributed Revenue** with delivery logging, click measurement and purchase attribution in the same store view. Enable these settings before sending the email. Choose **Attributed revenue** under **Delivery & analytics** to see net paid amounts grouped by rendered template ID, published revision, block path, experiment arm and order currency.

The report credits a storefront-origin checkout order to one eligible email delivery and the most recent eligible tracked link, within seven days and the configured delivery retention. This matches the store view and exact recipient digest. Repeated clicks on a link count by its first recorded click. Each link keeps its email block path, such as `1.0.2` for a nested block. Links outside structured blocks appear as **Unmapped**. A delivery can be credited with one order. The order's own transactional email is excluded from attribution to that order.

Revenue is `total_paid − total_refunded` in the order currency, including paid shipping and tax. Unpaid orders, fully refunded orders, canceled orders, held orders and payment review orders do not contribute. The report reads the current Magento order values, so recorded payments, refunds and state changes can affect subsequent totals until the delivery expires. There is no currency conversion across orders. The delivery log retains only attribution metadata and does not store a separate copy of the order totals.

## SMTP delivery receipts

Configure Magento SMTP separately using your existing transport integration. **SMTP Receipt Provider** controls which correlation header Email Studio adds and which receipts it accepts for that store view. Select **Disabled** to turn receipts off or keep the existing Postmark setting with **Use the Postmark setting below**. If an SMTP extension already sets the provider's metadata header, Email Studio leaves it intact and skips correlation on those messages. Callback responses and logs exclude email addresses, payloads, subjects and credentials. Only the configured provider, recipient digest and original opaque reference can match a retained delivery.

### Postmark

Use this option on store views whose Magento transport sends through Postmark SMTP. Set a random secret of 32–100 letters, digits, dots, underscores, tildes or hyphens in the default configuration scope. Configure a Postmark webhook for the transactional stream at your storefront HTTPS URL followed by `kkmailtrack/tracking/postmark` and add a custom HTTP header named `X-KramKit-Postmark-Secret` containing the same secret. Select **Delivery** and **Bounce**. Keep **Include message content** disabled. Postmark matches receipts using the correlation metadata added to eligible sends as an SMTP header. Receipt handling verifies HTTPS and the custom header, matches the original recipient digest, ignores unrecognized messages, and updates repeated receipts idempotently.

- [Postmark SMTP metadata](https://postmarkapp.com/developer/user-guide/send-email-with-smtp)
- [Postmark webhook security and custom headers](https://postmarkapp.com/email-webhooks)
- [Postmark delivery webhook](https://postmarkapp.com/developer/webhooks/delivery-webhook)
- [Postmark bounce webhook](https://postmarkapp.com/developer/webhooks/bounce-webhook)

### Amazon SES

Set **SMTP Receipt Provider** to **Amazon SES** for the store and set the **Amazon SES Configuration Set** to the name used by your SMTP sending region. Configure the set to publish **Delivery** and **Bounce** events to the SNS topic in that region. In the default Magento configuration set **Amazon SNS Topic ARN** to that topic's ARN. Use a standard topic in the commercial AWS partition, enable **Signature Version 2**, and add an HTTPS subscription ending in `kkmailtrack/tracking/ses`. Keep raw message delivery disabled. The endpoint verifies and confirms the subscription for the configured topic. Check the subscription state in SNS before sending.

- [Amazon SES configuration sets and SMTP message tags](https://docs.aws.amazon.com/ses/latest/dg/event-publishing-send-email.html)
- [Amazon SNS HTTPS subscription format](https://docs.aws.amazon.com/sns/latest/dg/http-subscription-confirmation-json.html)
- [Amazon SNS signature verification](https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html)

### Twilio SendGrid

Set **SMTP Receipt Provider** to **Twilio SendGrid**. Configure the Event Webhook for **Delivered**, **Bounced** and **Dropped** at your storefront HTTPS URL followed by `kkmailtrack/tracking/sendgrid`. Enable signature verification and copy the verification key into the default Magento configuration. Email Studio verifies the signature over the timestamp and unmodified HTTP body before processing an event batch. Correlation requires the SMTP unique argument. Some SendGrid bounce paths omit unique arguments, so those receipts cannot be matched.

- [Twilio SendGrid Event Webhook Security](https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/getting-started-event-webhook-security-features)
- [Twilio SendGrid SMTP unique arguments](https://www.twilio.com/docs/sendgrid/for-developers/sending-email/unique-arguments)

### Mailgun

Set **SMTP Receipt Provider** to **Mailgun**. Configure **Delivered** and **Permanent Failure** event webhooks at your storefront HTTPS URL followed by `kkmailtrack/tracking/mailgun`. In the default Magento configuration, set **Mailgun HTTP Webhook Signing Key** using the key for the account that sends the webhook. Email Studio validates the signature and timestamp and consumes the signed token once. It ignores transient failures and Mailgun test deliveries. Message metadata contains only an opaque correlation token, and the SMTP send requests suppression of that metadata header from the delivered message.

- [Mailgun SMTP headers](https://documentation.mailgun.com/docs/mailgun/user-manual/sending-messages/send-smtp)
- [Mailgun event webhooks](https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/webhooks)
- [Mailgun webhook signing](https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/securing-webhooks)

The source tests cover transport failure handling, MIME and link safety, resend access, recipient normalization and signed payloads. The rollback-based Magento integration fixture exercises publication controls, stable experiment allocation and revenue aggregation on test orders. Provider SMTP delivery and webhook arrival require a separate check with each merchant's configured provider.
