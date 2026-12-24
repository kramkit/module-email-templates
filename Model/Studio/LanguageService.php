<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Studio;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

/** The only request destinations are the documented service and a local inference process. */
class LanguageService implements OptionSourceInterface
{
    private const PREFIX = 'kramkit_email_templates/assistance/';

    public function __construct(private readonly ScopeConfigInterface $config, private readonly EncryptorInterface $crypto)
    {
    }

    public function toOptionArray(): array
    {
        return [
            ['value' => 'ollama', 'label' => __('Ollama on this server (loopback)')],
            ['value' => 'gemini', 'label' => __('Google Gemini API')],
        ];
    }

    public function generate(string $prompt, ?string $jpeg = null): array
    {
        $model = trim((string)$this->config->getValue(self::PREFIX . 'model'));
        $provider = (string)$this->config->getValue(self::PREFIX . 'provider');
        if (!$this->config->isSetFlag(self::PREFIX . 'enabled')
            || !preg_match('/^[a-zA-Z0-9._:-]{1,90}$/D', $model) || !in_array($provider, ['ollama', 'gemini'], true)) {
            throw new LocalizedException(__('Configure a model in Email Studio settings before using assistance.'));
        }
        $headers = ['Content-Type: application/json'];
        if ($provider === 'gemini') {
            $key = $this->crypto->decrypt((string)$this->config->getValue(self::PREFIX . 'key'));
            if (!preg_match('/^[a-zA-Z0-9_-]{20,250}$/D', $key) || str_contains($model, ':')) {
                throw new LocalizedException(__('Check the Gemini API key and model ID.'));
            }
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent';
            $headers[] = 'x-goog-api-key: ' . $key;
            $parts = [];
            if ($jpeg !== null) {
                $parts[] = ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($jpeg)]];
            }
            $parts[] = ['text' => $prompt];
            $payload = ['contents' => [['parts' => $parts]],
                'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0.2]];
        } else {
            $url = 'http://127.0.0.1:11434/api/generate';
            $payload = ['model' => $model, 'prompt' => $prompt, 'stream' => false, 'format' => 'json',
                'options' => ['temperature' => 0.2, 'num_predict' => 4096]];
            if ($jpeg !== null) {
                $payload['images'] = [base64_encode($jpeg)];
            }
        }
        $envelope = $this->request($url, $headers, $payload);
        $raw = $provider === 'gemini' ? '' : ($envelope['response'] ?? '');
        if ($provider === 'gemini') {
            foreach ($envelope['candidates'][0]['content']['parts'] ?? [] as $part) {
                if (empty($part['thought']) && is_string($part['text'] ?? null)) {
                    $raw .= $part['text'];
                }
            }
        }
        $result = is_string($raw) ? json_decode($raw, true, 12) : null;
        if (!is_array($result)) {
            throw new LocalizedException(__('The model did not return valid JSON. Try a shorter request.'));
        }
        return $result;
    }

    protected function request(string $url, array $headers, array $payload): array
    {
        $request = curl_init($url);
        $buffer = '';
        curl_setopt_array($request, [
            CURLOPT_HTTPHEADER => $headers, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 45, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$buffer) {
                if (strlen($buffer) + strlen($chunk) > 524288) {
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($request) || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
            if (isset($payload['images']) || isset($payload['contents'][0]['parts'][0]['inlineData'])) {
                throw new LocalizedException(__('Check that the configured model accepts images. Try again with just a description.'));
            }
            throw new LocalizedException(__('The model did not respond successfully. Check the service, model, quota and credentials.'));
        }
        $envelope = json_decode($buffer, true, 24);
        return is_array($envelope) ? $envelope : [];
    }
}
