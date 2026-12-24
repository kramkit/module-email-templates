<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CompilerTest extends TestCase
{
    private const TOKENS = ['customer.name' => 'Customer name', 'order.number' => 'Order number'];

    private const NATIVE = [
        'subject' => '{{trans "Order update"}}',
        'body' => '<table class="email-items"><tr><td>{{var order.number}}</td></tr></table>',
        'styles' => '.email-items .price { color: #242424; }',
        'variables' => '{"var order.number":"Order number"}',
        'products' => ['TOTE,COAT' => '<p>Canvas Tote and Wool Coat</p>'],
    ];

    public function testRendersMerchantBlocksAndNativeDirectives(): void
    {
        $compiler = $this->compiler();
        $design = [
            'subject' => 'Order [[order.number]]',
            'preheader' => 'Details for [[customer.name]]',
            'theme' => [
                'direction' => 'rtl',
                'font' => 'Georgia',
                'css' => ".kk-heading, .kk-text { color: #1B2A41; font-size: 24px; }\n.kk-link {text-decoration: underline;}",
            ],
            'blocks' => [
                ['type' => 'brand', 'text' => 'Atelier', 'secondary' => 'Delivery updates'],
                ['type' => 'heading', 'text' => 'お知らせ [[customer.name]]'],
                ['type' => 'text', 'text' => "One & two\n<strong>Receipt</strong>"],
                ['type' => 'columns', 'text' => 'Materials', 'secondary' => 'Care'],
                ['type' => 'note', 'text' => 'Details follow'],
                ['type' => 'button', 'text' => 'Open your account', 'url' => '@account', 'condition' => 'order.number'],
                ['type' => 'image', 'src' => '@media/studio/gift-card.png', 'text' => 'Image for "[[customer.name]]"'],
                ['type' => 'divider'],
                ['type' => 'spacer', 'size' => 28],
                ['type' => 'products', 'text' => 'Selected products', 'skus' => ' TOTE, COAT, TOTE '],
                ['type' => 'native', 'copy' => ['d021db6d6006bab6' => 'Merci pour votre commande.']],
                ['type' => 'links', 'text' => 'Visit the store', 'secondary' => 'Account'],
            ],
        ];

        $normalized = $compiler->validate($design, self::TOKENS);
        self::assertSame($normalized, $compiler->validate($normalized, self::TOKENS));
        self::assertSame('TOTE,COAT', $normalized['blocks'][9]['skus']);
        self::assertSame('Merci pour votre commande.', $normalized['blocks'][10]['copy']['d021db6d6006bab6']);
        $result = $compiler->render($normalized, self::TOKENS, self::NATIVE);

        self::assertSame('Order {{var order.number|escape}}', $result['subject']);
        self::assertStringContainsString('Details for {{var customer.name|escape}}', $result['html']);
        self::assertStringContainsString('<html dir="rtl">', $result['html']);
        self::assertStringContainsString('.kk-email .kk-heading{color:#1b2a41;font-size:24px;}', $result['html']);
        self::assertStringContainsString('font-size:24px;font-weight:bold;line-height:1.25;color:#1b2a41;', $result['html']);
        self::assertStringContainsString('One &amp; two<br>', $result['html']);
        self::assertStringContainsString('&lt;strong&gt;Receipt&lt;/strong&gt;', $result['html']);
        self::assertStringContainsString('{{depend order.number}}<tr>', $result['html']);
        self::assertStringContainsString('{{store url="customer/account"}}', $result['html']);
        self::assertStringContainsString('{{media url="studio/gift-card.png"}}', $result['html']);
        self::assertStringContainsString('Image for &quot;{{var customer.name|escape:htmlentities}}&quot;', $result['html']);
        self::assertStringContainsString('.kk-email .kk-native .email-items { table-layout: fixed; }', $result['html']);
        self::assertStringContainsString(self::NATIVE['body'], $result['html']);
        self::assertStringContainsString(self::NATIVE['styles'], $result['html']);
        self::assertStringContainsString('Selected products', $result['html']);
        self::assertStringContainsString('Canvas Tote and Wool Coat', $result['text']);
        self::assertStringContainsString('Open your account <{{store url="customer/account"}}>', $result['text']);
        self::assertSame([], $result['warnings']);
    }

    public function testRendersSampleWithoutMagentoDirectivesOrSampleMarkup(): void
    {
        $design = [
            'subject' => 'Hello [[customer.name]]',
            'preheader' => 'Hello [[customer.name]]',
            'blocks' => [
                ['type' => 'heading', 'text' => 'مرحبا [[customer.name]]'],
                ['type' => 'button', 'text' => 'Find order', 'condition' => 'order.number'],
                ['type' => 'links', 'text' => 'Browse'],
                ['type' => 'image', 'text' => 'Photo', 'src' => '@logo'],
                ['type' => 'native'],
            ],
        ];
        $sample = [
            'customer.name' => "Miho <em>Egawa</em>\r\n{{var other}}",
            'order.number' => '',
            'store.url' => 'https://store.example.com/',
            'logo_url' => 'https://cdn.example.com/logo.png',
        ];
        $native = self::NATIVE;
        $native['body'] = '<p>Preview detail {{var hidden}}</p>';
        $native['styles'] = '@media (max-width: 520px){.email-items{width:100%}}';

        $result = $this->compiler()->render($design, self::TOKENS, $native, $sample);
        self::assertSame('Hello Miho <em>Egawa</em>', $result['subject']);
        self::assertStringContainsString('مرحبا Miho &lt;em&gt;Egawa&lt;/em&gt;', $result['html']);
        self::assertStringContainsString('https://store.example.com/', $result['html']);
        self::assertStringContainsString('https://cdn.example.com/logo.png', $result['html']);
        self::assertStringNotContainsString('Find order', $result['html']);
        self::assertStringNotContainsString('{{', $result['html']);
        self::assertStringNotContainsString('{{', $result['text']);
        self::assertStringContainsString('Preview detail', $result['text']);
        self::assertStringContainsString($native['styles'], $result['html']);
    }

    public function testWarnsForMissingNativeContentAltTextContrastAndProducts(): void
    {
        $result = $this->compiler()->render([
            'theme' => ['ink' => '#FFFFFF'],
            'blocks' => [
                ['type' => 'heading', 'text' => 'Update'],
                ['type' => 'image', 'src' => 'https://images.example.com/cafe.png', 'size' => 1000],
                ['type' => 'products', 'skus' => 'MISSING-SKU'],
            ],
        ], self::TOKENS, self::NATIVE);
        $warnings = implode("\n", $result['warnings']);
        self::assertSame(self::NATIVE['subject'], $result['subject']);
        self::assertStringContainsString('insufficient text contrast', $warnings);
        self::assertStringContainsString('no image alternative text', $warnings);
        self::assertStringContainsString('larger than the email', $warnings);
        self::assertStringContainsString('no available products', $warnings);
        self::assertStringContainsString('no native content block', $warnings);
    }

    public function testSupportsHttpsEmailAndTelephoneLinks(): void
    {
        $result = $this->compiler()->render(['blocks' => [
            ['type' => 'button', 'url' => 'https://example.com/caf%C3%A9/?color=navy&size=small'],
            ['type' => 'button', 'url' => 'mailto:support@example.com'],
            ['type' => 'button', 'url' => 'tel:+1-202-555-0140;ext=9'],
        ]], self::TOKENS, self::NATIVE);
        self::assertStringContainsString('https://example.com/caf%C3%A9/?color=navy&amp;size=small', $result['html']);
        self::assertStringContainsString('mailto:support@example.com', $result['html']);
        self::assertStringContainsString('tel:+1-202-555-0140;ext=9', $result['text']);
    }

    public function testWarnsWhenDesignApproachesMagentoTemplateStorageLimit(): void
    {
        $design = ['blocks' => array_fill(0, 14, ['type' => 'text', 'text' => str_repeat('a', 4000)])];
        $result = $this->compiler()->render($design, self::TOKENS, self::NATIVE);

        self::assertLessThanOrEqual(65535, strlen($result['html']));
        self::assertStringContainsString('65,535-byte template limit', implode("\n", $result['warnings']));
    }

    #[DataProvider('invalidDesigns')]
    public function testRejectsInvalidDesignsDuringRender(array $design): void
    {
        $this->expectException(LocalizedException::class);
        $this->compiler()->render($design, self::TOKENS, self::NATIVE);
    }

    public static function invalidDesigns(): array
    {
        $base = ['blocks' => [['type' => 'text']]];

        return [
            'empty document' => [['blocks' => []]],
            'too many blocks' => [['blocks' => array_fill(0, 61, ['type' => 'text'])]],
            'unknown document field' => [['unsafe' => true] + $base],
            'missing font' => [['theme' => ['font' => 'Untrusted font']] + $base],
            'invalid size' => [['blocks' => [['type' => 'text', 'padding' => -5]]]],
            'native duplication' => [['blocks' => [['type' => 'native'], ['type' => 'native']]]],
            'conditional native block' => [['blocks' => [['type' => 'native', 'condition' => 'order.number']]]],
            'unknown variable' => [['subject' => 'Hello [[other.name]]'] + $base],
            'malformed placeholder' => [['preheader' => 'Hello [[customer.name|raw]]'] + $base],
            'subject length after compilation' => [['subject' => str_repeat('a', 179) . '[[customer.name]]'] + $base],
            'subject line break' => [['subject' => "Update\r\nReceipt"] + $base],
            'preheader control' => [['preheader' => "Update\0"] + $base],
            'escaped native directive' => [['subject' => '&#123;&#123;var customer.name&#125;&#125;'] + $base],
            'escaped JSON delimiter' => [['subject' => '\u007b'] + $base],
            'encoded entity nesting' => [['subject' => '&amp;#x7b;'] + $base],
            'double URL encoding' => [['preheader' => '%257B%257Bvar%2520customer.name%257D%257D'] + $base],
            'native copy HTML' => [['blocks' => [['type' => 'native', 'copy' => ['d021db6d6006bab6' => '<i>Text</i>']]]]],
            'native copy invalid ID' => [['blocks' => [['type' => 'native', 'copy' => ['missing' => 'Text']]]]],
            'external CSS selector' => [['theme' => ['css' => 'body { color: #000000; }']] + $base],
            'CSS placement' => [['theme' => ['css' => '.kk-text{position:fixed;}']] + $base],
            'CSS external value' => [['theme' => ['css' => '.kk-text{background-color:url(https://example.com/p.png);}']] + $base],
            'CSS out of range' => [['theme' => ['css' => '.kk-text { font-size: 99px; }']] + $base],
            'unsupported link' => [['blocks' => [['type' => 'button', 'url' => 'http://example.com']]]],
            'ambiguous link host' => [['blocks' => [['type' => 'button', 'url' => 'https://name@example.com']]]],
            'mail link escaped controls' => [['blocks' => [['type' => 'button', 'url' => 'mailto:support%0a@example.com']]]],
            'encoded path traversal' => [['blocks' => [['type' => 'image', 'src' => '@media/%2e%2e/example.png']]]],
            'empty product selection' => [['blocks' => [['type' => 'products', 'skus' => '']]]],
            'too many products' => [['blocks' => [['type' => 'products', 'skus' => 'A,B,C,D,E,F,G']]]],
        ];
    }

    private function compiler(): Compiler
    {
        return new Compiler(new Validator(), new PlainText());
    }
}
