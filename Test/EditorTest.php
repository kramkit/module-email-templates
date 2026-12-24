<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Design\RichText;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Mail\PlainText;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorTest extends TestCase
{
    private const TOKENS = ['customer.name' => 'Customer name'];

    public function testRendersRichCopyTokensAndLinksInHtmlAndText(): void
    {
        $markup = '<p style="text-align: center;"><strong>Hello [[customer.name]]</strong><br>'
            . '<span style="font-family:Georgia;color:#174471;font-size:18px">Café &amp; tea</span></p>'
            . '<ol><li><a href="@account">My account</a></li><li>'
            . '<img src="https://images.example.com/sample.png" width="160" alt="Order icon"></li></ol>';
        $design = ['blocks' => [
            ['type' => 'text', 'rich' => ['text' => $markup]],
            ['type' => 'text', 'text' => 'Use <strong>plain text</strong> here.'],
        ]];
        $compiler = $this->compiler();
        $normalized = $compiler->validate($design, self::TOKENS);
        self::assertSame($normalized, $compiler->validate($normalized, self::TOKENS));
        $preview = $compiler->render($normalized, self::TOKENS, ['interactive' => true], [
            'customer.name' => 'Maya <em>Ling</em>',
        ]);
        self::assertStringContainsString('data-kk-edit="text"', $preview['html']);
        self::assertStringContainsString('<p style="text-align:center;"><strong>Hello Maya &lt;em&gt;Ling&lt;/em&gt;</strong>',
            $preview['html']);
        self::assertStringContainsString('<span style="font-family:Georgia;color:#174471;font-size:18px;">Café &amp; tea',
            $preview['html']);
        self::assertStringContainsString('Use &lt;strong&gt;plain text&lt;/strong&gt;', $preview['html']);
        self::assertStringContainsString('1. My account <https://example.com/customer/account/>', $preview['text']);
        self::assertStringContainsString('2. Order icon', $preview['text']);
        $output = $compiler->render($normalized, self::TOKENS, []);
        self::assertStringContainsString('<strong>Hello {{var customer.name|escape}}</strong>', $output['html']);
        self::assertStringNotContainsString('data-kk-edit', $output['html']);
    }

    public function testRendersNestedColumnsAndKeepsEmptyCanvasTargets(): void
    {
        $design = ['blocks' => [[
            'type' => 'columns', 'columns' => [
                ['width' => 60, 'blocks' => [
                    ['type' => 'heading', 'text' => 'Your order'],
                    ['type' => 'columns', 'columns' => [
                        ['width' => 50, 'blocks' => [['type' => 'text', 'text' => 'Shipping details']]],
                        ['width' => 50, 'blocks' => []],
                    ]],
                ]],
                ['width' => 40, 'blocks' => [
                    ['type' => 'image', 'text' => 'Store logo', 'src' => 'https://example.com/light.png',
                        'dark_src' => '@media/brand/logo-dark.png'],
                ]],
            ],
        ], ['type' => 'heading', 'text' => 'Questions?']]];
        $normalized = $this->compiler()->validate($design, self::TOKENS);
        self::assertSame(
            ['columns', 'heading', 'columns', 'text', 'image', 'heading'],
            array_column(iterator_to_array(Validator::walk($normalized['blocks']), false), 'type')
        );
        $output = $this->compiler()->render($normalized, self::TOKENS, ['interactive' => true]);
        self::assertStringContainsString('width="60%" style="width:60%;"', $output['html']);
        self::assertStringContainsString('data-kk-lane="0.0.1.1"', $output['html']);
        self::assertStringContainsString('data-kk-row="0.0.1.0.0"', $output['html']);
        self::assertSame(1, substr_count($output['html'], '<h1 '));
        self::assertStringContainsString('class="kk-image kk-image-dark"', $output['html']);
        self::assertStringContainsString('{{media url="brand/logo-dark.png"}}', $output['html']);
        self::assertStringContainsString('Shipping details', $output['text']);
        $map = Validator::map($normalized['blocks'], static function (array $block): array {
            if ($block['type'] === 'image') {
                $block['dark_src'] = 'https://example.com/dark.png';
            }
            return $block;
        });
        self::assertSame('https://example.com/dark.png', $map[0]['columns'][1]['blocks'][0]['dark_src']);
    }

    public function testRewritesRichMediaWithoutChangingTheLinkOrAlternativeText(): void
    {
        $compiler = $this->compiler();
        $markup = $compiler->validate(['blocks' => [['type' => 'text', 'rich' => [
            'text' => '<a href="@store"><img src="@media/a.png" alt="A &amp; B"></a>',
        ]]]], [])['blocks'][0]['rich']['text'];
        $mapped = RichText::mapImages($markup, static fn(string $src): string => '@media/rewrite/' . basename($src));
        self::assertSame('<a href="@store"><img src="@media/rewrite/a.png" alt="A &amp; B"/></a>', $mapped);
    }

    public function testPlainTextDeliveryIncludesOrderedStepsAndOneImageLabel(): void
    {
        $html = '<ol><li>Prepare your order</li><li><a href="tel:+12025550123">Contact us</a></li></ol>'
            . '<ul><li>Bring your receipt</li></ul>'
            . '<p><a href="https://example.com/pickup"><img alt="Pickup instructions"></a>'
            . '<img class="kk-image kk-image-dark" alt="Pickup instructions"><img alt=""></p>';
        $text = (new PlainText())->convert($html);
        self::assertStringContainsString("1. Prepare your order\n2. Contact us <tel:+12025550123>", $text);
        self::assertStringContainsString('- Bring your receipt', $text);
        self::assertStringContainsString('Pickup instructions <https://example.com/pickup>', $text);
        self::assertSame(1, substr_count($text, 'Pickup instructions'));
    }

    #[DataProvider('invalidBlocks')]
    public function testRejectsUnsupportedEditorInputs(array $block): void
    {
        $this->expectException(LocalizedException::class);
        $this->compiler()->validate(['blocks' => [$block]], self::TOKENS);
    }

    public static function invalidBlocks(): iterable
    {
        $rich = static fn(string $markup, string $type = 'text'): array => ['type' => $type, 'rich' => ['text' => $markup]];
        $columns = static fn(array $children, int $width = 50): array => ['type' => 'columns', 'columns' => [
            ['width' => $width, 'blocks' => $children],
            ['width' => 50, 'blocks' => []],
        ]];
        yield 'script' => [$rich('<script>alert(1)</script>')];
        yield 'event attribute' => [$rich('<img src="@logo" onload="anything">')];
        yield 'unavailable URL' => [$rich('<a href="javascript:alert(1)">Link</a>')];
        yield 'unavailable image' => [$rich('<img src="@media/../file.png" alt="">')];
        yield 'unsupported styles' => [$rich('<span style="background:url(https://example.com/image.png)">Text</span>')];
        yield 'nested anchors' => [$rich('<a href="@store"><a href="@account">Shop</a></a>')];
        yield 'link inside button' => [$rich('<a href="@store">Shop</a>', 'button')];
        yield 'undeclared element' => [$rich('<template><p>Hello</p></template>')];
        yield 'unclosed markup' => [$rich('<strong>Hello')];
        yield 'unknown token' => [$rich('<strong>[[customer.password]]</strong>')];
        yield 'split token' => [$rich('[[customer.<em>name</em>]]')];
        yield 'Magento directive' => [$rich('<span>&#123;&#123;var this.value&#125;&#125;</span>')];
        yield 'unsafe declaration' => [$rich('<!DOCTYPE fake SYSTEM "file:///etc/hosts">')];
        yield 'column widths' => [$columns([], 55)];
        yield 'native inside column' => [$columns([['type' => 'native']])];
        yield 'nested block count' => [$columns(array_fill(0, 60, ['type' => 'text']))];
        yield 'nested column depth' => [$columns([$columns([$columns([$columns([])])])])];
    }

    private function compiler(): Compiler
    {
        return new Compiler(new Validator(), new PlainText());
    }
}
