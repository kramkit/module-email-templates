<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Studio\SpamRisk;
use PHPUnit\Framework\TestCase;

final class SpamRiskTest extends TestCase
{
    public function testTypicalReceiptsAndAccountLinksHaveLowRisk(): void
    {
        $html = <<<'HTML'
            <p>Votre commande AA-039 est prête. Merci, Łukasz.</p>
            <p>Free shipping applies. Reset your password or check your order status.</p>
            <a href="https://shop.example.com/account/reset?token=sample">Reset password</a>
            <a href="mailto:hello@example.com">Email support</a><a href="tel:+12025550145">Call support</a>
            <a href="https://tracking.example.org/shipment/AA-039">Track shipment</a>
            <a href="https://shop.example.com/orders">www.example.com</a>
            <img src="https://cdn.example.net/mark.png" width="160">
            HTML;

        self::assertSame(['score' => 0, 'level' => 'low', 'signals' => []],
            (new SpamRisk())->assess('Order AA-039 is ready!', $html));
    }

    public function testOnlyRenderedVisibleContentContributes(): void
    {
        $html = <<<'HTML'
            <!doctype html PUBLIC "-//W3C//DTD HTML 4.01//EN" "https://example.invalid/fixture.dtd">
            <html><head><title>Guaranteed income</title><style>.x { content: 'guaranteed income'; }</style></head>
            <body>
                <div style="display: none !important">Double your money<a href="https://bit.ly/hidden">Hidden</a></div>
                <div style="visibility: hidden">Claim your cash prize<img src="banner.png" width="550"></div>
                <div hidden>Guaranteed income<a href="https://bit.ly/hidden">Hidden</a></div>
                <script>const text = 'guaranteed income';</script>
                <!-- Guaranteed income -->
                <p>Pedido recebido. Obrigado, Inês.</p>
                <img src="logo.png" width="150" alt="Guaranteed income">
                <img class="kk-image kk-image-dark" src="logo-dark.png" width="150">
                <img src="pixel.png" width="1" height="1">
                <img src="icon.png" width="600" style="width: 32px">
            </body></html>
            HTML;

        self::assertSame(['score' => 0, 'level' => 'low', 'signals' => []],
            (new SpamRisk())->assess('O seu pedido', $html));
    }

    public function testPointsIdentifyDistinctPatternsAndAreCapped(): void
    {
        $html = <<<'HTML'
            <p>Double your <strong>money</strong>.</p>
            <a href="https://bit.ly/offer">Offer</a><a href="https://bit.ly/repeat">Link</a>
            <a href="https://[2001:db8::7]/offer">Open</a>
            <a href="https://user@example.com/path">https://elsewhere.example/path</a>
            <img src="banner.png" width="600">
            HTML;
        $result = (new SpamRisk())->assess('CLAIM YOUR CASH PRIZE!!!', $html);

        self::assertSame(100, $result['score']);
        self::assertSame('high', $result['level']);
        self::assertSame([
            'subject_caps' => 10,
            'subject_punctuation' => 8,
            'pressure_copy' => 24,
            'short_url' => 25,
            'obscured_url' => 30,
            'link_label' => 32,
            'image_heavy' => 16,
        ], array_column($result['signals'], 'points', 'code'));
        foreach ($result['signals'] as $signal) {
            self::assertNotEmpty($signal['message']);
            self::assertNotEmpty($signal['tip']);
        }
        self::assertStringNotContainsString('https://', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testShortenerIsModerateAndOrdinaryDomainWithShortenerSubstringIsLow(): void
    {
        $risk = new SpamRisk();
        $result = $risk->assess('Shipment update', '<a href="//www.bit.ly/package">Track package</a>');

        self::assertSame(25, $result['score']);
        self::assertSame('moderate', $result['level']);
        self::assertSame(['short_url'], array_column($result['signals'], 'code'));
        self::assertSame(0, $risk->assess('Shipment update',
            '<a href="https://bit.ly.example.org/package">Track package</a>')['score']);
    }

    public function testUnreadableSampleHasNoScore(): void
    {
        self::assertNull((new SpamRisk())->assess('Shipment update', " \n"));
    }

    public function testUnicodeAndAsciiRepresentationsOfTheSameDomainMatch(): void
    {
        $risk = new SpamRisk();
        $result = $risk->assess('Ihr Paket ist unterwegs',
            '<a href="https://xn--bcher-kva.example/parcel">https://bücher.example/parcel</a>');

        self::assertSame(['score' => 0, 'level' => 'low', 'signals' => []], $result);
    }
}
