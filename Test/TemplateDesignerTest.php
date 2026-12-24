<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Library;
use KramKit\EmailTemplates\Model\Studio\LanguageService;
use KramKit\EmailTemplates\Model\Studio\ReferenceImage;
use KramKit\EmailTemplates\Model\Studio\TemplateDesigner;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateDesignerTest extends TestCase
{
    private const SOURCE = 'sales_email_order_template';
    private const CONFIG = 'kramkit_email_templates/assistance/';
    private const BRIEF = 'A quiet editorial look with airy spacing and a navy header.';
    private const GEMINI_KEY = 'Example_Key_1234567890';

    public function testProposalKeepsEventAndDeliverySettingsAndSendsOnlySelectedContext(): void
    {
        $draft = self::document();
        $native = $draft['design']['blocks'][1];
        $sales = $draft['design']['blocks'][2]['columns'][0]['blocks'][0];
        $image = ReferenceImage::jpeg(self::png(32, 24));
        $service = $this->createMock(LanguageService::class);
        $service->expects(self::once())->method('generate')->with(
            self::callback(static function (string $prompt): bool {
                $context = json_decode(substr($prompt, strrpos($prompt, "\n") + 1), true, 12, JSON_THROW_ON_ERROR);
                self::assertSame(['event' => 'Order confirmation', 'language' => 'fr_FR', 'brief' => self::BRIEF], $context);
                foreach (['Private draft', 'Private subject', 'merchant-private', 'private-guide.pdf', 'lines-private'] as $private) {
                    self::assertStringNotContainsString($private, $prompt);
                }
                return true;
            }),
            $image
        )->willReturn(self::plan());

        $comp = $this->createMock(Composition::class);
        $comp->expects(self::exactly(2))->method('normalize')->willReturnCallback(static fn(array $doc): array => $doc);
        $previewDocument = null;
        $comp->expects(self::once())->method('preview')->willReturnCallback(static function (array $doc) use (&$previewDocument): array {
            $previewDocument = $doc;
            return ['subject' => 'Votre commande', 'html' => '<p>Example receipt</p>', 'warnings' => ['Sample warning'],
                'phrases' => ['extra preview metadata'], 'text' => 'Example receipt'];
        });

        $result = $this->designer($service, $comp)->propose($draft, ' ' . self::BRIEF . ' ', $image);

        self::assertSame($draft['mail'], $previewDocument['mail']);
        self::assertSame($draft['name'], $previewDocument['name']);
        self::assertSame($draft['source'], $previewDocument['source']);
        self::assertSame($draft['store_id'], $previewDocument['store_id']);
        self::assertSame($previewDocument['design'], $result['design']);
        self::assertSame(self::document(), $draft);
        self::assertSame(['subject' => 'Votre commande', 'html' => '<p>Example receipt</p>', 'warnings' => ['Sample warning']],
            $result['preview']);
        self::assertSame('merchant-private', $result['design']['campaign']);
        self::assertSame('rtl', $result['design']['theme']['direction']);
        self::assertSame('#000000', $result['design']['theme']['accent']);
        self::assertSame(720, $result['design']['theme']['width']);
        $blocks = $result['design']['blocks'];
        self::assertSame(['image', 'heading', 'native', 'sales_section', 'button', 'text'], array_column($blocks, 'type'));
        self::assertSame('@logo', $blocks[0]['src']);
        self::assertSame('[[store.frontend_name]]', $blocks[0]['text']);
        self::assertSame($native, $blocks[2]);
        self::assertSame($sales, $blocks[3]);
        self::assertSame('@store', $blocks[4]['url']);
    }

    #[DataProvider('invalidPlans')]
    public function testInvalidPlanNeverReachesPreview(array $plan): void
    {
        $service = $this->createStub(LanguageService::class);
        $service->method('generate')->willReturn($plan);
        $comp = $this->createMock(Composition::class);
        $comp->expects(self::once())->method('normalize')->willReturn(self::document());
        $comp->expects(self::never())->method('preview');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The model returned an incomplete or unsupported layout.');
        $this->designer($service, $comp)->propose(self::document(), self::BRIEF, null);
    }

    public static function invalidPlans(): iterable
    {
        yield 'nontext subject' => [array_replace(self::plan(), ['subject' => ['Votre commande']])];
        yield 'markup' => [array_replace(self::plan(), ['subject' => '<b>Votre commande</b>'])];
        yield 'template variable' => [array_replace(self::plan(), ['preheader' => 'Bonjour [[customer.name]]'])];
        yield 'raw address' => [array_replace(self::plan(), ['preheader' => 'See https://example.org/'])];
        yield 'extra top-level key' => [self::plan() + ['html' => '<p>Other content</p>']];
        $plan = self::plan();
        unset($plan['blocks'][2]);
        $plan['blocks'] = array_values($plan['blocks']);
        yield 'native event omitted' => [$plan];
        $plan = self::plan();
        [$plan['blocks'][1], $plan['blocks'][2]] = [$plan['blocks'][2], $plan['blocks'][1]];
        yield 'native event before heading' => [$plan];
        $plan = self::plan();
        $plan['blocks'][3]['url'] = 'https://example.org/';
        yield 'model chooses destination' => [$plan];
        $plan = self::plan();
        $plan['blocks'][1]['padding'] = '12';
        yield 'non-integer spacing' => [$plan];
        $plan = self::plan();
        $plan['theme']['surface'] = 'white';
        yield 'invalid color' => [$plan];
    }

    public function testSharedFragmentIsRejectedBeforeSending(): void
    {
        $service = $this->createMock(LanguageService::class);
        $service->expects(self::never())->method('generate');
        $comp = $this->createStub(Composition::class);
        $draft = array_replace(self::document(), ['source' => 'design_email_header_template']);
        $comp->method('normalize')->willReturn($draft);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose a complete email to generate a design.');
        $this->designer($service, $comp)->propose($draft, self::BRIEF, null);
    }

    #[DataProvider('providerRequests')]
    public function testLanguageServiceWireFormat(
        string $provider, ?string $jpeg, array $response, string $url, array $headers, array $payload
    ): void {
        $service = $this->languageService($provider);
        $service->expects(self::once())->method('request')->with($url, $headers, $payload)->willReturn($response);
        self::assertSame(['value' => 'Bonjour'], $service->generate(self::BRIEF, $jpeg));
    }

    public static function providerRequests(): iterable
    {
        $jpeg = "\xff\xd8selected reference\xff\xd9";
        $json = '{"value":"Bonjour"}';
        $ollama = ['model' => 'example-vision:latest', 'prompt' => self::BRIEF, 'stream' => false, 'format' => 'json',
            'options' => ['temperature' => 0.2, 'num_predict' => 4096]];
        $gemini = ['contents' => [['parts' => [['text' => self::BRIEF]]]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.2]];
        $parts = [['text' => 'Internal reasoning', 'thought' => true], ['text' => '{"value":'], ['text' => '"Bonjour"}']];
        $geminiResponse = ['candidates' => [['content' => ['parts' => $parts]]]];
        $headers = ['Content-Type: application/json'];
        $ollamaUrl = 'http://127.0.0.1:11434/api/generate';
        $geminiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/example-vision:generateContent';
        yield 'Ollama text' => ['ollama', null, ['response' => $json], $ollamaUrl, $headers, $ollama];
        yield 'Ollama image' => ['ollama', $jpeg, ['response' => $json], $ollamaUrl, $headers,
            $ollama + ['images' => [base64_encode($jpeg)]]];
        $headers[] = 'x-goog-api-key: ' . self::GEMINI_KEY;
        yield 'Gemini text' => ['gemini', null, $geminiResponse, $geminiUrl, $headers, $gemini];
        array_unshift($gemini['contents'][0]['parts'], ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($jpeg)]]);
        yield 'Gemini image' => ['gemini', $jpeg, $geminiResponse, $geminiUrl, $headers, $gemini];
    }

    #[DataProvider('invalidResponses')]
    public function testLanguageServiceRejectsNonJsonAndUnavailableResponses(string $provider, array $response): void
    {
        $service = $this->languageService($provider);
        $service->expects(self::once())->method('request')->willReturn($response);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The model did not return valid JSON.');
        $service->generate(self::BRIEF);
    }

    public static function invalidResponses(): iterable
    {
        yield 'invalid JSON' => ['ollama', ['response' => '{"value"']];
        yield 'plain text' => ['ollama', ['response' => 'Bonjour']];
        yield 'wrong candidate format' => ['gemini', ['candidates' => []]];
        yield 'thought without a response' => ['gemini', ['candidates' => [['content' => [
            'parts' => [['text' => '{"value":"Bonjour"}', 'thought' => true]],
        ]]]]];
    }

    public function testImageIsResizedAndMetadataAndTransparencyAreRemoved(): void
    {
        $marker = 'private screenshot metadata';
        $metadata = 'Description' . "\0" . $marker;
        $chunk = pack('N', strlen($metadata)) . 'tEXt' . $metadata . pack('N', crc32('tEXt' . $metadata));
        $png = self::png(1600, 800);
        $png = substr($png, 0, -12) . $chunk . substr($png, -12);
        self::assertStringContainsString($marker, $png);

        $jpeg = ReferenceImage::jpeg($png);
        $info = getimagesizefromstring($jpeg);
        self::assertSame([1440, 720, IMAGETYPE_JPEG], array_slice($info, 0, 3));
        self::assertStringNotContainsString($marker, $jpeg);
        self::assertSame(0xFFFFFF, imagecolorat(imagecreatefromstring($jpeg), 0, 0));
    }

    public function testJpegProfileCommentIsStripped(): void
    {
        $jpeg = ReferenceImage::jpeg(self::png(32, 24));
        $marker = 'private comment';
        $withComment = substr($jpeg, 0, 2) . "\xff\xfe" . pack('n', strlen($marker) + 2) . $marker . substr($jpeg, 2);

        $clean = ReferenceImage::jpeg($withComment);
        self::assertSame([32, 24, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($clean), 0, 3));
        self::assertStringNotContainsString($marker, $clean);
    }

    public function testWebpIsConvertedToJpeg(): void
    {
        if (!(gd_info()['WebP Support'] ?? false)) {
            self::markTestSkipped('This GD build has no WebP support.');
        }
        ob_start();
        try {
            imagewebp(imagecreatetruecolor(40, 20));
            $jpeg = ReferenceImage::jpeg((string)ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame([40, 20, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($jpeg), 0, 3));
    }

    #[DataProvider('invalidImages')]
    public function testInvalidImageIsRejected(string $image, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        ReferenceImage::jpeg($image);
    }

    public static function invalidImages(): iterable
    {
        $limit = 'Use a PNG, JPEG or WebP up to 5 MB';
        yield 'text' => ['A text file', $limit];
        yield 'GIF' => [base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true), $limit];
        $png = self::png(32, 24);
        yield 'too many bytes' => [str_pad($png, 5242881, "\0"), $limit];
        yield 'too wide' => [substr_replace($png, pack('N', 8193), 16, 4), $limit];
        yield 'too many pixels' => [substr_replace($png, pack('NN', 4000, 4000), 16, 8), $limit];
        yield 'incomplete data' => [substr($png, 0, 33), 'Could not read the screenshot.'];
    }

    private function designer(LanguageService $service, Composition $comp): TemplateDesigner
    {
        $catalog = $this->createStub(Library::class);
        $catalog->method('all')->willReturn([
            self::SOURCE => ['label' => 'Order confirmation'],
            'design_email_header_template' => ['label' => 'Header', 'fragment' => 'header'],
        ]);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([['general/locale/code', ScopeInterface::SCOPE_STORE, 3, 'fr_FR']]);
        return new TemplateDesigner($service, $comp, $catalog, $config);
    }

    private function languageService(string $provider): LanguageService&\PHPUnit\Framework\MockObject\MockObject
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([[self::CONFIG . 'enabled', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, true]]);
        $config->method('getValue')->willReturnMap([
            [self::CONFIG . 'provider', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, $provider],
            [self::CONFIG . 'model', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null,
                $provider === 'ollama' ? 'example-vision:latest' : 'example-vision'],
            [self::CONFIG . 'key', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, 'encrypted-fake-key'],
        ]);
        $crypto = $this->createMock(EncryptorInterface::class);
        $crypto->expects($provider === 'gemini' ? self::once() : self::never())
            ->method('decrypt')->with('encrypted-fake-key')->willReturn(self::GEMINI_KEY);
        return $this->getMockBuilder(LanguageService::class)->setConstructorArgs([$config, $crypto])
            ->onlyMethods(['request'])->getMock();
    }

    private static function document(): array
    {
        return ['source' => self::SOURCE, 'name' => 'Private draft', 'store_id' => 3, 'scope' => 'stores',
            'mail' => ['attachments' => [['type' => 'static', 'enabled' => true, 'file' => 'private-guide.pdf']]],
            'design' => [
                'subject' => 'Private subject', 'campaign' => 'merchant-private',
                'theme' => array_replace(Validator::THEME, ['direction' => 'rtl']),
                'blocks' => [
                    ['type' => 'heading', 'text' => 'Private draft heading'],
                    ['type' => 'native', 'sales' => ['items' => true, 'totals' => true]],
                    ['type' => 'columns', 'columns' => [['blocks' => [['type' => 'sales_section',
                        'section' => 'items', 'text' => 'lines-private']]]]],
                ],
            ]];
    }

    private static function plan(): array
    {
        return [
            'subject' => 'Votre commande', 'preheader' => 'Retrouvez les détails de votre commande.',
            'theme' => ['accent' => '#f0f0f0', 'background' => '#f1f4f8', 'surface' => '#ffffff',
                'ink' => '#18243a', 'muted' => '#526174', 'width' => 900],
            'blocks' => [
                ['type' => 'logo', 'align' => 'center'],
                ['type' => 'heading', 'text' => 'Merci pour votre commande'],
                ['type' => 'native'],
                ['type' => 'button', 'text' => 'Visiter la boutique'],
                ['type' => 'text', 'text' => 'Merci de votre confiance.'],
            ],
        ];
    }

    private static function png(int $width, int $height): string
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        ob_start();
        try {
            imagepng($canvas);
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
