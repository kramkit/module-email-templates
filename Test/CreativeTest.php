<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Design\BrandSlots;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreativeTest extends TestCase
{
    private const TOKENS = ['store.frontend_name' => 'Store name', 'customer.name' => 'Customer name'];
    private const NATIVE = [
        'subject' => 'Account confirmation',
        'body' => '<a href="https://example.com/confirm">Confirm your account</a>',
        'source' => 'customer_create_account_email_confirmation_template',
    ];
    private const HTML = '<!doctype html><html><head><title>Welcome</title>'
        . '<style>.email-banner { color: #203050; padding: 8px; }</style></head>'
        . '<body dir="rtl" style="margin:12px"><p class="email-banner">Hello [[customer.name]]</p>'
        . '<img src="https://example.com/image.png" alt="Order for [[customer.name]]">'
        . '<div data-kk-content="%s"></div></body></html>';

    public function testFullSourceKeepsNativeActionAndEscapesApprovedVariables(): void
    {
        $compiler = $this->compiler();
        $design = [
            'html_source' => sprintf(self::HTML, 'design'),
            'theme' => ['font' => 'Georgia', 'font_stack' => 'Avenir, Arial, sans-serif'],
            'blocks' => [['type' => 'heading', 'text' => 'Visual heading'], ['type' => 'native']],
        ];
        $clean = $compiler->validate($design, self::TOKENS);
        self::assertSame($clean, $compiler->validate($clean, self::TOKENS));

        $result = $compiler->render($clean, self::TOKENS, self::NATIVE);
        self::assertStringContainsString('font-family:Avenir,Arial,sans-serif;', $result['html']);
        self::assertStringContainsString('Hello {{var customer.name|escape}}', $result['html']);
        self::assertStringContainsString('Order for {{var customer.name|escape:htmlentities}}', $result['html']);
        self::assertStringContainsString('.kk-email .email-banner{color:#203050;padding:8px;}', $result['html']);
        self::assertStringContainsString('Visual heading', $result['html']);
        self::assertStringContainsString('Confirm your account <https://example.com/confirm>', $result['text']);
        self::assertSame(1, substr_count($result['html'], self::NATIVE['body']));
        self::assertStringContainsString('data-kk-track-block="1"', $result['html']);

        $design['html_source'] = sprintf(self::HTML, 'event');
        $sample = $compiler->render($design, self::TOKENS, self::NATIVE, ['customer.name' => '<A & B>']);
        self::assertStringContainsString('Hello &lt;A &amp; B&gt;', $sample['html']);
        self::assertStringNotContainsString('Visual heading', $sample['html']);
        self::assertSame(1, substr_count($sample['html'], self::NATIVE['body']));
    }

    public function testSourceKeepsBodyClassesAndAppliesTheirStyles(): void
    {
        $source = '<!doctype html><html><head><style>.email-brand { color: #203050; padding: 8px; }</style></head>'
            . '<body class="email-brand email-layout" style="padding:12px">'
            . '<div data-kk-content="event"></div></body></html>';
        $result = $this->compiler()->render(
            ['html_source' => $source, 'blocks' => [['type' => 'native']]],
            self::TOKENS,
            self::NATIVE
        );

        self::assertStringContainsString('class="kk-email email-brand email-layout"', $result['html']);
        self::assertMatchesRegularExpression('~<body[^>]+style="[^"]*color:#203050;[^"]*padding:12px;~', $result['html']);
        self::assertStringContainsString('class="kk-email"', $result['html']);
    }

    #[DataProvider('invalidHtml')]
    public function testRejectsUnsupportedSource(string $fragment): void
    {
        $this->expectException(LocalizedException::class);
        $this->compiler()->validate([
            'html_source' => '<!doctype html><html><head></head><body>' . $fragment . '</body></html>',
            'blocks' => [['type' => 'native']],
        ], self::TOKENS);
    }

    public static function invalidHtml(): iterable
    {
        $slot = '<div data-kk-content="event"></div>';
        yield 'duplicate slot' => [$slot . $slot];
        yield 'required event omitted' => ['<p>Offer</p>'];
        yield 'hidden action' => ['<div style="display:none">' . $slot . '</div>'];
        yield 'nested in link' => ['<a href="https://example.com/">' . $slot . '</a>'];
        yield 'active content' => ['<script></script>' . $slot];
        yield 'script attribute' => ['<img src="https://example.com/a.png" onerror="bad()">' . $slot];
        yield 'unsafe link' => ['<a href="javascript:bad()">Link</a>' . $slot];
        yield 'variable in URL' => ['<a href="https://example.com/?n=[[customer.name]]">Link</a>' . $slot];
        yield 'unknown variable' => ['<p>[[customer.getPassword]]</p>' . $slot];
        yield 'raw directive' => ['<p>{{layout handle="invalid"}}</p>' . $slot];
        yield 'escaped direct directive' => ['<p>&#123;&#123;var this.invalid&#125;&#125;</p>' . $slot];
        yield 'conditional markup' => ['<!--[if mso]><style>body{display:none}</style><![endif]-->' . $slot];
    }

    public function testSourceRequiresNativeBlockAndRejectsUnsafeFontStack(): void
    {
        $compiler = $this->compiler();
        foreach ([
            ['html_source' => sprintf(self::HTML, 'event'), 'blocks' => [['type' => 'text']]],
            ['theme' => ['font_stack' => 'Arial;display:none'], 'blocks' => [['type' => 'native']]],
            ['theme' => ['css' => '.kk-text{font-family:url(x)}'], 'blocks' => [['type' => 'native']]],
        ] as $design) {
            try {
                $compiler->validate($design, self::TOKENS);
                self::fail('An invalid design passed validation.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testBrandKitReplacesOnlyTheStockIdentityAndKeepsLaterIdenticalBlocks(): void
    {
        $stockTitle = ['type' => 'brand', 'text' => '[[store.frontend_name]]', 'align' => 'left', 'size' => 23, 'padding' => 20];
        $stockImage = ['type' => 'image', 'text' => 'Store logo', 'src' => '@logo', 'align' => 'center', 'size' => 140, 'padding' => 12];
        $kit = [
            ['type' => 'image', 'brand_slot' => 'logo', 'src' => '@logo', 'text' => 'New logo'],
            ['type' => 'brand', 'brand_slot' => 'header', 'text' => 'New brand'],
            ['type' => 'text', 'brand_slot' => 'footer', 'text' => 'Footer'],
        ];
        foreach ([$stockTitle, $stockImage] as $stock) {
            $input = [
                'blocks' => [$stock, $stock, ['type' => 'native'], array_replace($stock, ['text' => 'Edited branding'])],
            ];
            $original = $this->compiler()->validate($input, self::TOKENS)['blocks'];
            $result = BrandSlots::apply($original, $kit);
            self::assertSame([$kit[0], $kit[1], ...array_slice($original, 1), $kit[2]], $result);
            self::assertSame($result, BrandSlots::apply($result, $kit, true));
            self::assertSame($result, BrandSlots::apply([$kit[0], $kit[1], ...$original, $kit[2]], $kit));
        }
    }

    private function compiler(): Compiler
    {
        return new Compiler(new Validator(), new PlainText());
    }
}
