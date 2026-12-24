<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model;

use KramKit\EmailTemplates\Block\Products;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use KramKit\EmailTemplates\Model\Mail\AttachmentRules;
use KramKit\EmailTemplates\Model\Sales\Formatter;
use KramKit\EmailTemplates\Model\Sales\Settings;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\TemplateInterface;
use Magento\Store\Model\StoreManagerInterface;

class Composition
{
    /** Only static translation directives are editable. Leave parameterized directives intact. */
    private const PHRASE = '~\{\{trans\s+(["\'])([^{}<>"\'%\\\\]{1,1000})\1\s*\}\}~u';

    public function __construct(
        private readonly Library $library,
        private readonly Compiler $compiler,
        private readonly StoreManagerInterface $stores,
        private readonly TemplateFactory $templates,
        private readonly AttachmentRules $attachments,
        private readonly PlainText $text,
        private readonly SalesPreview $sales
    ) {
    }

    public function normalize(array $input, bool $verifyFiles = true): array
    {
        $source = $input['source'] ?? '';
        $storeId = (int)($input['store_id'] ?? 0);
        $scope = $input['scope'] ?? 'stores';
        $event = is_string($source) ? ($this->library->all()[$source] ?? null) : null;
        if (
            !$event || !isset($this->stores->getStores()[$storeId])
            || !in_array($scope, ['stores', 'default'], true)
        ) {
            throw new LocalizedException(__('Select an available store view, event and scope.'));
        }
        $name = $input['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 110 || preg_match('/[\p{Cc}<>]/u', $name)) {
            throw new LocalizedException(__('Enter a name of up to 110 characters.'));
        }
        $mail = $input['mail'] ?? [];
        if (!is_array($mail) || !is_array($input['design'] ?? null)) {
            throw new LocalizedException(__('The design file is incomplete.'));
        }
        $mail = $this->attachments->normalize($mail, $source, $verifyFiles);
        if (strlen(json_encode($mail, JSON_THROW_ON_ERROR)) > 65535) {
            throw new LocalizedException(__('Shorten the attachment rules to fit the published delivery settings.'));
        }
        $design = $this->compiler->validate($input['design'], $event['tokens']);
        $types = array_column($design['blocks'], 'type');
        $slots = [];
        if (isset($event['fragment']) && (in_array('native', $types, true) || !empty($design['html_source']) || $mail['attachments'])) {
            throw new LocalizedException(__('Only use visual content blocks in a shared Magento header or footer. Remove event details, full HTML and files.'));
        }
        foreach (Validator::walk($design['blocks']) as $block) {
            if (isset($event['fragment']) && (!empty($block['condition']) || !empty($block['rules'])
                || in_array($block['type'], ['timeline', 'coupon', 'review', 'products'], true))) {
                throw new LocalizedException(__('Shared fragments accept static content and store details only.'));
            }
            if ($block['type'] === 'sales_section') {
                if (Settings::kind($source) === 'shipment' && $block['section'] === 'totals') {
                    throw new LocalizedException(__('Shipments have no order totals. Remove this section.'));
                }
                if (!Settings::kind($source) || !in_array('native', $types, true) || isset($slots[$block['section']])) {
                    throw new LocalizedException(__('Keep Event details and use each sales section only once in a new sales message.'));
                }
                $slots[$block['section']] = true;
            }
            if (!empty($block['sales']) && !Settings::kind($source)) {
                throw new LocalizedException(__('Use the sales layout only for a new order, invoice, shipment or credit memo.'));
            }
        }
        return ['source' => $source, 'store_id' => $storeId, 'scope' => $scope, 'name' => trim($name),
            'design' => $design, 'mail' => $mail];
    }

    /** Read translatable literals from the destination theme without applying source-store overrides. */
    public function phrases(string $source, int $store): array
    {
        $body = $this->library->load($source, $store)['body'];
        preg_match_all(self::PHRASE, $body, $matches);
        $phrases = [];
        foreach ($matches[2] as $phrase) {
            $phrases[substr(hash('sha256', $phrase), 0, 16)] = $phrase;
        }
        return $phrases;
    }

    public function compile(array $input): array
    {
        $doc = $this->normalize($input);
        foreach (Validator::walk($doc['design']['blocks']) as $block) {
            if ($block['type'] === 'coupon' && empty($block['rule_id'])) {
                throw new LocalizedException(__('Select an active cart rule for each coupon before publishing.'));
            }
        }
        $output = $this->build($doc);
        $rendered = $this->example($doc, $output);
        $this->checkRender($rendered);
        if (preg_match('/\{\{(?:var|trans|layout|block|depend|if|template)\b/', $rendered['html'])) {
            throw new LocalizedException(__('Resolve unprocessed Magento directives before publishing.'));
        }
        return $output;
    }

    private function checkRender(array $rendered): void
    {
        if (
            !str_contains($rendered['html'], 'class="kk-email"') || !trim($rendered['subject'])
            || preg_match('/[\r\n]|^Error filtering template/', $rendered['subject'])
        ) {
            throw new LocalizedException(__('Magento could not render this message. Check the source template and variables.'));
        }
    }

    private function build(array $doc, bool $interactive = false): array
    {
        $native = $this->library->load($doc['source'], $doc['store_id']);
        $native['interactive'] = $interactive;
        $native['source'] = $doc['source'];
        $sales = [];
        $copy = [];
        $sections = [];
        $fallback = false;
        foreach (Validator::walk($doc['design']['blocks']) as $block) {
            if ($block['type'] === 'sales_section') {
                $sections[] = $block['section'];
            }
            if ($block['type'] === 'products' && !str_starts_with($block['relation'] ?? '', 'order_')) {
                // A fixed class and a base64 parameter keep merchant data out of directive syntax.
                $key = ($block['relation'] ?? 'manual') === 'manual' ? $block['skus'] : $block['relation'] . ':' . $block['skus'];
                $native['products'][$key] = '{{block class="' . Products::class
                    . '" relation="' . ($block['relation'] ?? 'manual')
                    . '" selection="' . base64_encode($block['skus']) . '"}}';
            }
            if ($block['type'] === 'native') {
                $copy = $block['copy'] ?? [];
                $sales = $block['sales'] ?? [];
            }
        }
        $phrases = [];
        $body = $native['body'];
        $native['body'] = preg_replace_callback(self::PHRASE, static function ($parts) use (&$phrases, $copy, $interactive, $body) {
            $match = array_column($parts, 0);
            $key = substr(hash('sha256', $match[2]), 0, 16);
            $phrases[$key] = $match[2];
            $value = ($copy[$key] ?? '') !== ''
                ? htmlspecialchars($copy[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $match[0];
            $before = substr($body, 0, $parts[0][1]);
            $inTag = strrpos(' ' . $before, '<') > strrpos(' ' . $before, '>');
            return $interactive && !$inTag ? '<span data-kk-edit="copy.' . $key . '">' . $value . '</span>' : $value;
        }, $body, -1, $count, PREG_OFFSET_CAPTURE);
        if ($sales || $sections) {
            $native['body'] = Formatter::prepare($native['body'], $sales, $doc['source'], $sections);
            $fallback = $sections && !str_contains($native['body'], '<!--kramkit-sales:');
        }
        if (array_diff_key($copy, $phrases)) {
            throw new LocalizedException(__('The source text has changed. Reset custom wording in the event block.'));
        }
        $tokens = $this->library->all()[$doc['source']]['tokens'];
        $compiled = $this->compiler->render($doc['design'], $tokens, $native);
        if ($fallback) {
            $compiled['warnings'][] = (string)__('The theme has a custom sales layout. Check where the native sections appear.');
        }
        if (isset($this->library->all()[$doc['source']]['fragment'])) {
            $compiled['warnings'] = [(string)__('This shared layout affects standard Magento emails using this header or footer. Review the matching pair.')];
        }
        if (!$doc['mail']['show_sku'] && str_starts_with($doc['source'], 'sales_email_')) {
            $compiled['html'] = str_replace('<body ', '<body data-kramkit-hide-sku="1" ', $compiled['html']);
        }
        if ((!$interactive && strlen($compiled['html']) > 65535) || mb_strlen($compiled['subject']) > 200) {
            throw new LocalizedException(__('Shorten the message to fit the Magento template fields.'));
        }
        return $compiled + ['phrases' => $phrases, 'variables' => $native['variables']];
    }

    public function preview(
        array $input,
        int $entity = 0,
        bool $interactive = false,
        string $scenario = 'normal',
        array $conditions = []
    ): array
    {
        $doc = $this->normalize($input);
        $output = $this->build($doc, $interactive);
        $rendered = $entity
            ? $this->sales->render($doc['source'], $doc['store_id'], $entity, $output['html'], $output['subject'])
            : $this->example($doc, $output, $scenario, $conditions);
        $this->checkRender($rendered);
        if (preg_match('~<div class="kk-products">(?:<p[^>]*>[^<]*</p>)?\s*</div>~s', $rendered['html'])) {
            $output['warnings'][] = (string)__('A product block has no visible items. Check its SKUs and store visibility.');
        }
        if (preg_match('/\{\{(?:var|trans|layout|block|depend|if|template)\b/', $rendered['html'])) {
            $output['warnings'][] = (string)__('The preview still contains unprocessed Magento directives.');
        }
        return $rendered + [
            'text' => $this->text->convert($rendered['html']),
            'warnings' => $output['warnings'],
            'phrases' => $output['phrases'],
            'bytes' => strlen($output['html']),
        ];
    }

    private function example(array $doc, array $output, string $scenario = 'normal', array $conditions = []): array
    {
        $storeId = $doc['store_id'];
        $items = '<table width="100%"><tr><th align="left">Canvas tote &times; 1<p class="sku">SKU: TOTE-01</p></th><td align="right">$24.00</td></tr>'
            . '<tr><td>Shipping</td><td align="right">$5.00</td></tr>'
            . '<tr><th align="left">Total</th><th align="right">$29.00</th></tr></table>';
        $person = ['id' => 0, 'rp_token' => 'preview-only', 'name' => 'Alex Morgan', 'email' => 'alex@example.com', 'firstname' => 'Alex', 'lastname' => 'Morgan'];
        $sample = [
            'customer_name' => $person['name'], 'order_id' => '100000123', 'guest_order_url' => 'https://example.com/cancel-demo',
            'data' => $person + ['telephone' => '+1 202 555 0145', 'comment' => 'Is this available in blue?'],
            'kk_simulation' => $conditions, 'kk_scenario' => $scenario,
            'customer' => $person, 'customerName' => $person['name'], 'name' => $person['name'],
            'email' => $person['email'], 'sender_name' => 'Sam Lee', 'sender_email' => 'sam@example.com',
            'store' => $this->stores->getStore($storeId), 'store_phone' => '+1 202 555 0145',
            'store_hours' => 'Mon–Fri, 9 AM–5 PM', 'store_email' => 'hello@example.com',
            'subscriber_data' => ['confirmation_link' => 'https://example.com/confirm'],
            'order' => ['increment_id' => '100000123', 'shipping_description' => 'Standard delivery'],
            'order_data' => ['email_customer_note' => '', 'customer_name' => 'Alex Morgan', 'is_not_virtual' => 1, 'frontend_status_label' => 'Processing'],
            'invoice' => ['increment_id' => 'INV-104'], 'shipment' => ['increment_id' => 'SHP-206'],
            'creditmemo' => ['increment_id' => 'CM-307'], 'comment' => 'We have updated your order.',
            'created_at_formatted' => 'Feb 18, 2026', 'formattedBillingAddress' => 'Alex Morgan<br>12 Market Lane<br>London',
            'formattedShippingAddress' => 'Alex Morgan<br>12 Market Lane<br>London', 'payment_html' => 'Card ending in 0421',
            'alertGrid' => $items, 'items' => $items, 'product_name' => 'Canvas tote', 'message' => 'A pick for you',
            'viewOnSiteLink' => 'https://example.com/wishlist', 'product_url' => 'https://example.com/tote',
        ];
        $sample += $this->library->all()[$doc['source']]['sample'] ?? [];
        if ($scenario === 'long') {
            $name = 'Alexandra Victoria Montgomery de la Fontaine-Kingsley';
            $sample['customer']['name'] = $sample['customerName'] = $sample['name'] = $name;
            $sample['order_data']['customer_name'] = $name;
            $sample['order']['increment_id'] = 'WEB-2026-12000000981234567890';
            $sample['formattedShippingAddress'] = $name . '<br>Building 8, Floor 26, Suite 12<br>118 International Business Centre<br>Wellington 6011';
        } elseif ($scenario === 'minimal') {
            $sample['order_data']['is_not_virtual'] = false;
            $sample['store_phone'] = $sample['store_hours'] = $sample['comment'] = '';
            $sample['formattedShippingAddress'] = $sample['order']['shipping_description'] = '';
        }
        $sample['order'] = new \Magento\Framework\DataObject($sample['order'] + $sample['order_data']);
        // Never load a real order or issue an account link while creating example mail.
        $html = preg_replace_callback('~\{\{layout\b[^{}]*\}\}~', static function ($match) use ($scenario, $items) {
            $layout = Formatter::sampleLayout($match[0], $items);
            return $scenario === 'long' ? str_replace('Canvas tote',
                'Handwoven cotton carryall with adjustable straps and an embroidered monogram', $layout) : $layout;
        }, $output['html']);
        $html = preg_replace(
            '~(\b(?:reset_url|confirmation_url|create_password_url)=)"?\$this\.getUrl\([^()]*\)"?~',
            '$1"https://example.com/preview"',
            $html
        );
        $html = preg_replace('~\{\{var\s+this\.getUrl[^{}]*\}\}~', 'https://example.com/preview', $html);
        $template = $this->templates->create();
        $template->setDesignConfig(['area' => Area::AREA_FRONTEND, 'store' => $storeId]);
        $template->setTemplateType(TemplateInterface::TYPE_HTML);
        $template->setTemplateText($html);
        $template->setTemplateSubject($output['subject']);
        return [
            'html' => $template->getProcessedTemplate($sample),
            'subject' => $template->getProcessedTemplateSubject($sample),
        ];
    }
}
