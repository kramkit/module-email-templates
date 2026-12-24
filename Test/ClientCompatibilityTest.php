<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientCompatibilityTest extends TestCase
{
    #[DataProvider('themeWidths')]
    public function testClassicOutlookBranchUsesWidthsWithinTheAvailableLane(
        int $width,
        string $direction,
        int $laneImage,
        int $nestedImage
    ): void {
        $html = ClientFixture::render($width, $direction, 'visual')['html'];
        $xpath = $this->parse(str_replace(
            ['<!--[if mso]>', '<![endif]-->'],
            '',
            (string) preg_replace('~<!--\[if !mso\]><!-->.*?<!--<!\[endif\]-->~s', '', $html)
        ));
        $outer = $this->element($xpath, '/html/body/table[@class="kk-email"]');
        self::assertSame($direction, $outer->getAttribute('dir'));
        $fallback = $this->element($xpath, '/html/body/table/tr/td/table');
        self::assertSame((string) $width, $fallback->getAttribute('width'));
        self::assertSame('presentation', $fallback->getAttribute('role'));
        $content = $this->element($xpath, '/html/body/table/tr/td/table/tr/td/table');
        self::assertSame('100%', $content->getAttribute('width'));
        self::assertStringContainsString('max-width:' . $width . 'px', $content->getAttribute('style'));
        self::assertStringContainsString('table-layout:fixed', $content->getAttribute('style'));

        $firstColumn = '(//table[@class="kk-columns"])[1]/tr/td';
        self::assertSame('25%', $this->element($xpath, $firstColumn . '[1]')->getAttribute('width'));
        self::assertSame('75%', $this->element($xpath, $firstColumn . '[2]')->getAttribute('width'));
        self::assertSame(0, $xpath->query('//img[contains(@class, "kk-image-dark")]')->length);
        foreach ([
            'Header' => $width - 48,
            'Store mark' => $laneImage,
            'Detail' => $nestedImage,
            'Small mark' => 32,
        ] as $alt => $expectedWidth) {
            $image = $this->element($xpath, '//img[@alt="' . $alt . '"]');
            self::assertSame((string) $expectedWidth, $image->getAttribute('width'));
            self::assertStringContainsString("width:{$expectedWidth}px;max-width:100%;height:auto", $image->getAttribute('style'));
        }
    }

    public static function themeWidths(): iterable
    {
        yield 'default RTL' => [600, 'rtl', 122, 183];
        yield 'small LTR' => [480, 'ltr', 92, 138];
        yield 'large RTL' => [720, 'rtl', 152, 228];
    }

    public function testInlineFallbackPreservesContentWithoutHeadStyles(): void
    {
        $result = ClientFixture::render(600, 'rtl', 'visual');
        $xpath = $this->parse($result['html']);
        foreach ($xpath->query('//head/style') as $style) {
            $style->parentNode->removeChild($style);
        }

        self::assertSame(0, $xpath->query('//style')->length);
        $heading = $this->element($xpath, '//h1');
        self::assertSame(ClientFixture::COPY . ' · Café Noor & Co.', $heading->textContent);
        self::assertSame('right', $heading->parentNode->getAttribute('align'));
        $longCopy = $this->element($xpath, '//p[@class="kk-text" and text()="' . ClientFixture::REFERENCE . '"]/..');
        self::assertStringContainsString('word-wrap:break-word', $longCopy->getAttribute('style'));
        self::assertStringContainsString(ClientFixture::REFERENCE, $result['text']);
        $button = $this->element($xpath, '//a[@class="kk-button"]');
        self::assertSame(ClientFixture::ACTION, $button->getAttribute('href'));
        self::assertStringContainsString('padding:13px 22px', $button->getAttribute('style'));
        self::assertStringContainsString('mso-padding-alt:13px 22px', $button->parentNode->getAttribute('style'));
        self::assertNotSame('', $button->parentNode->getAttribute('bgcolor'));
        $dark = $this->element($xpath, '//img[contains(@class, "kk-image-dark")]');
        $light = $this->element($xpath, '//img[contains(@class, "kk-image-light")]');
        self::assertSame($light->getAttribute('width'), $dark->getAttribute('width'));
        self::assertStringContainsString('display:none;mso-hide:all', $dark->getAttribute('style'));
        self::assertSame(2, $xpath->query('//a[@href="' . ClientFixture::ACTION . '"]')->length);
        self::assertSame('€48.00', $this->element($xpath, '//table[@class="email-items"]//tbody/tr/td[2]')->textContent);
    }

    public function testMobileRulesAreScopedAndIndependentOfDarkMode(): void
    {
        $xpath = $this->parse(ClientFixture::render(600, 'rtl', 'visual')['html']);
        $responsive = $this->element($xpath, '/html/head/style[contains(., "max-width: 520px")]');
        self::assertStringNotContainsString('prefers-color-scheme', $responsive->textContent);
        self::assertSame(1, $xpath->query('/html/head/style[contains(., "prefers-color-scheme: dark")]')->length);
        self::assertStringContainsString('.email-items td:last-child', $responsive->textContent);
        self::assertStringContainsString('overflow-wrap: normal', $responsive->textContent);
        $mobile = explode('@media only screen and (max-width: 520px)', $responsive->textContent, 2)[1];
        self::assertMatchesRegularExpression(
            '~\.kk-email \.kk-column\s*\{[^}]*display:\s*block\s*!important;[^}]*width:\s*auto\s*!important~',
            $mobile
        );
        self::assertMatchesRegularExpression(
            '~\.kk-email \.kk-native \.order-details > tbody > tr > td\s*\{[^}]*display:\s*block\s*!important~',
            $mobile
        );
        self::assertSame(4, $xpath->query('//td[contains(concat(" ", normalize-space(@class), " "), " kk-column ")]')->length);
        self::assertSame(1, $xpath->query('/html/head/meta[@name="viewport" and contains(@content, "width=device-width")]')->length);
    }

    public function testFullHtmlSlotsKeepOneViewportAndTheNativeAction(): void
    {
        foreach (['design', 'event'] as $layout) {
            $result = ClientFixture::render(600, 'rtl', $layout);
            $xpath = $this->parse($result['html']);
            self::assertSame(1, $xpath->query('/html/head/meta[@name="viewport"]')->length);
            self::assertSame(1, $xpath->query('/html/head/meta[@charset="UTF-8"]')->length);
            self::assertSame(0, $xpath->query('//*[@data-kk-content]')->length);
            $body = $this->element($xpath, '/html/body');
            self::assertSame('rtl', $body->getAttribute('dir'));
            self::assertStringContainsString('padding:8px', $body->getAttribute('style'));
            self::assertStringContainsString('-webkit-text-size-adjust:100%', $body->getAttribute('style'));
            $container = $this->element($xpath, '/html/body/table[@class="kk-email"]');
            self::assertSame('0', $container->getAttribute('cellpadding'));
            self::assertSame('0', $container->getAttribute('cellspacing'));
            self::assertSame('0', $container->getAttribute('border'));
            self::assertSame(1, $xpath->query('//a[text()="View order details" and @href="' . ClientFixture::ACTION . '"]')->length);
            self::assertSame($layout === 'event' ? 0 : 1, $xpath->query('//h1')->length);
            self::assertStringContainsString('View order details <' . ClientFixture::ACTION . '>', $result['text']);
        }
    }

    public function testEditorRetainsNestedRowAndLaneTargets(): void
    {
        $edit = $this->parse(ClientFixture::render(600, 'rtl', 'visual', true)['html']);
        $row = $this->element($edit, '//td[@data-kk-lane="2.1.0.0"]/table/tr[@data-kk-row="2.1.0.0.0"]');
        self::assertSame('Detail', $this->element($edit, 'descendant::img', $row)->getAttribute('alt'));
        $mail = $this->parse(ClientFixture::render(600, 'rtl', 'visual')['html']);
        self::assertSame(0, $mail->query('//*[@data-kk-row or @data-kk-lane or @data-kk-edit]')->length);
    }

    private function parse(string $html): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET));

        return new DOMXPath($document);
    }

    private function element(DOMXPath $xpath, string $query, ?DOMElement $context = null): DOMElement
    {
        $matches = $xpath->query($query, $context);
        self::assertSame(1, $matches->length, $query);
        $node = $matches->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
