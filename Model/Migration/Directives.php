<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Migration;

use KramKit\EmailTemplates\Model\Design\Validator;

/** Parses legacy expressions as data. Only destination event tokens can become live variables. */
final class Directives
{
    private const PATTERN = '~\{\{\s*([^{}]*?)\s*\}\}~s';

    private const ALIASES = [
        'store.getFrontendName()' => 'store.frontend_name',
        'store.getName()' => 'store.frontend_name',
        'store_name' => 'store.frontend_name',
        'customer.getName()' => 'customer.name',
        'customer.getEmail()' => 'customer.email',
        'customer_name' => 'customer.name',
        'customer_email' => 'customer.email',
        'order.getCustomerName()' => 'order_data.customer_name',
        'order.getIncrementId()' => 'order.increment_id',
        'order.getShippingDescription()' => 'order.shipping_description',
        'order_number' => 'order.increment_id',
        'invoice.getIncrementId()' => 'invoice.increment_id',
        'shipment.getIncrementId()' => 'shipment.increment_id',
        'creditmemo.getIncrementId()' => 'creditmemo.increment_id',
    ];

    private const STORE_FIELDS = [
        'general/store_information/phone' => 'store_phone',
        'general/store_information/hours' => 'store_hours',
        'trans_email/ident_general/email' => 'store_email',
    ];

    private array $expressions = [];
    private array $warnings = [];
    private string $marker = 'KRAMKITMIGRATIONEXPR';

    public function __construct(
        private readonly array $tokens,
        private readonly array $variables,
        private readonly string $source,
        private readonly bool $archive = false
    ) {
    }

    public function protect(string $body): string
    {
        while (stripos($body, $this->marker) !== false) {
            $this->marker .= 'X';
        }

        $hidden = [];
        return preg_replace_callback(self::PATTERN, function (array $match) use (&$hidden): string {
            $expression = $match[1];
            if (preg_match('~\A(if|depend|for|foreach)\b~i', $expression, $control)) {
                $hidden[] = strtolower($control[1]);
                if (count($hidden) === 1) {
                    $this->warn('Conditional or repeated legacy content was omitted. Re-create its rules in the editor.');
                    return '<!--' . $this->marker . 'HIDE-->';
                }
            }
            if ($hidden) {
                if (strtolower($expression) === '/' . end($hidden)) {
                    array_pop($hidden);
                    if (!$hidden) {
                        return '<!--' . $this->marker . 'SHOW-->';
                    }
                }
                return '';
            }

            $key = $this->marker . count($this->expressions) . 'END';
            $this->expressions[$key] = $expression;
            return $key;
        }, $body) ?? '';
    }

    public function withoutHidden(string $protected): string
    {
        return preg_replace(
            '~<!--' . $this->marker . 'HIDE-->.*?(?:<!--' . $this->marker . 'SHOW-->|\z)~s',
            '',
            $protected
        ) ?? '';
    }

    public function split(string $text): array
    {
        return preg_split('~(' . $this->marker . '[0-9]+END)~', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    }

    public function standardItems(string $part): bool
    {
        if (!preg_match('~^sales_email_(order|invoice|shipment|creditmemo)_(?:guest_)?template$~D', $this->source, $match)) {
            return false;
        }
        $type = $match[1];
        return (bool) preg_match(
            '~^layout\s+handle="sales_email_' . $type . '_items"\s+' . $type . '_id=\$' . $type . '_id\s+area="frontend"$~D',
            $this->expressions[$part] ?? ''
        );
    }

    public function isNative(string $part): bool
    {
        $expression = $this->expressions[$part] ?? '';
        if (
            !str_starts_with($this->source, 'sales_email_')
            || !preg_match('~\Alayout\s+~i', $expression)
            || !preg_match('~\bhandle\s*=\s*(["\'])([a-z0-9_]+)\1~i', $expression, $handle)
        ) {
            return false;
        }
        return (bool) preg_match(
            '~\A(?:sales_email|aw_eta|aweta|mt_email|mtemail|mteditor|magetrend)(?:_[a-z0-9]+)*_(?:items|order|invoice|shipment|creditmemo|tracking|totals)(?:_[a-z0-9]+)*\z~i',
            $handle[2]
        );
    }

    public function text(string $text, bool $protected = false): string
    {
        if (!$protected) {
            $text = $this->withoutHidden($this->protect($text));
        }
        return implode('', array_map(
            fn (string $part): string => isset($this->expressions[$part])
                ? $this->copy($this->expressions[$part])
                : str_replace(['[[', ']]'], ['[ [', '] ]'], $part),
            $this->split($text)
        ));
    }

    public function address(string $address, bool $image): string
    {
        $address = trim($address);
        $expression = $this->expressions[$address] ?? null;
        if ($expression !== null) {
            if ($image && preg_match('~\Avar\s+logo_url(?:\|escape(?::htmlentities)?)?\z~i', $expression)) {
                return '@logo';
            }
            if ($image && $this->archive && preg_match('~\Amedia\s+url\s*=\s*(["\'])([^"\']+)\1\z~i', $expression, $match)) {
                return $this->archiveImage($match[2]);
            }
            if (
                $image && preg_match('~\Amedia\s+url\s*=\s*(["\'])([a-z0-9_-][a-z0-9_./-]*)\1\z~i', $expression, $match)
                && preg_match('~\.(?:png|jpe?g|gif|webp)\z~i', $match[2])
                && preg_match('~\A[a-z0-9_-][a-z0-9_.-]*(?:/[a-z0-9_-][a-z0-9_.-]*)*\z~i', $match[2])
            ) {
                return '@media/' . $match[2];
            }
            if (!$image && preg_match('~\Astore\s+url\s*=\s*(["\'])([^"\']*)\1\z~i', $expression, $match)) {
                return match (trim($match[2], '/')) {
                    '' => '@store',
                    'customer/account' => '@account',
                    default => '',
                };
            }
            return '';
        }

        if ($image && preg_match('~\A/?(?:pub/)?media/([a-z0-9_-][a-z0-9_.-]*(?:/[a-z0-9_-][a-z0-9_.-]*)*\.(?:png|jpe?g|gif|webp))\z~i', $address, $media)) {
            return '@media/' . $media[1];
        }
        if ($image && $this->archive && !str_contains($address, $this->marker)) {
            $media = $this->archiveImage($address);
            if ($media !== '') {
                return $media;
            }
        }
        if (
            strlen($address) <= 2048 && !str_contains($address, $this->marker)
            && Validator::isHttpsUrl($address) && $this->clean($address) === $address
        ) {
            return $address;
        }
        if (!$image && (
            (str_starts_with($address, 'mailto:') && filter_var(substr($address, 7), FILTER_VALIDATE_EMAIL))
            || preg_match('/\Atel:\+?(?=[0-9().-]*[0-9])[0-9().-]{3,30}(?:;ext=[0-9]{1,6})?\z/', $address)
        ) && $this->clean($address) === $address && !preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $address)) {
            return $address;
        }
        return '';
    }

    private function archiveImage(string $address): string
    {
        $path = preg_replace('~\A/?(?:pub/)?media/~', '', rawurldecode($address)) ?? '';
        return strlen($path) <= 300 && preg_match(
            '~\A[\p{L}\p{M}\p{N}_-][\p{L}\p{M}\p{N}_. -]*(?:/[\p{L}\p{M}\p{N}_-][\p{L}\p{M}\p{N}_. -]*)*\.(?:png|jpe?g|gif|webp)\z~iu',
            $path
        ) ? '@media/' . $path : '';
    }

    public function clean(string $value): string
    {
        $parts = preg_split('/(\[\[(' . Validator::TOKEN_PATH . ')\]\])/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        $clean = '';
        for ($index = 0; $index < count($parts); $index += 3) {
            $clean .= $this->cleanLiteral($parts[$index]);
            if (isset($parts[$index + 2], $this->tokens[$parts[$index + 2]])) {
                $clean .= $parts[$index + 1];
            }
        }
        return $clean;
    }

    private function cleanLiteral(string $value): string
    {
        $value = preg_replace('/[^\S\n]+/u', ' ', $value) ?? '';
        $controls = '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
        $value = preg_replace($controls, '', $value) ?? '';
        $value = str_replace(['[[', ']]'], ['[ [', '] ]'], $value);
        $decoded = $value;
        for ($round = 0; $round < 4; $round++) {
            if (preg_match('/[{}]|\\\\(?:u0*007[bd]|x7[bd])|&#(?:x0*7[bd]|0*12[35])\b/i', $decoded)) {
                $this->warn('Template braces or encoded expressions were removed from legacy copy.');
                $decoded = preg_replace('/\{\{[^{}]*\}\}|[{}]|\\\\(?:u0*007[bd]|x7[bd])|&#(?:x0*7[bd]|0*12[35])\b/is', '', $decoded) ?? '';
                return str_replace(['[[', ']]'], ['[ [', '] ]'], preg_replace($controls, '', $decoded) ?? '');
            }
            $next = html_entity_decode(rawurldecode($decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($next === $decoded) {
                return $value;
            }
            $decoded = $next;
        }
        $this->warn('Text with multiple encoding layers was omitted.');
        return '';
    }

    public function warn(string $warning): void
    {
        $this->warnings[$warning] = $warning;
    }

    public function warnings(): array
    {
        return array_values($this->warnings);
    }

    private function copy(string $expression): string
    {
        if (preg_match('~\A(?:customvar|aw_eta_var|aw_etavar|awvar|mtvar|mt_var|variable)\s+(?:code|name|var)\s*=\s*(["\'])([a-zA-Z0-9_.-]+)\1\z~i', $expression, $match)) {
            return $this->variable($match[2]);
        }
        if (preg_match('~\A(?:var|aw_eta_var|aw_etavar|awvar|mtvar|mt_var|variable)\s+\$?([^|\s]+)(?:\|(?:raw|escape(?::htmlentities)?))?\z~i', $expression, $match)) {
            return $this->variable($match[1]);
        }
        if (preg_match('~\Atrans\s+(["\'])(.*?)\1(.*)\z~is', $expression, $match)) {
            $this->warn('Legacy translation phrases were imported as editable text for this store view.');
            $parameters = [];
            $rest = trim($match[3]);
            while (preg_match('~\A([a-z0-9_]+)\s*=\s*\$([^\s|]+)(?:\s+|\z)~i', $rest, $parameter)) {
                $parameters[$parameter[1]] = $this->variable($parameter[2]);
                $rest = substr($rest, strlen($parameter[0]));
            }
            if ($rest !== '') {
                $this->warn('Some translation parameters could not be converted.');
            }
            return preg_replace_callback('~%([a-z0-9_]+)\b~i', function (array $placeholder) use ($parameters): string {
                if (!array_key_exists($placeholder[1], $parameters)) {
                    $this->warn('Some translation parameters could not be converted.');
                }
                return $parameters[$placeholder[1]] ?? '';
            }, str_replace(['[[', ']]'], ['[ [', '] ]'], $match[2])) ?? '';
        }
        if (preg_match('~\Aconfig\s+path\s*=\s*(["\'])([^"\']+)\1\z~i', $expression, $match)
            && isset(self::STORE_FIELDS[$match[2]])
        ) {
            return $this->variable(self::STORE_FIELDS[$match[2]]);
        }
        if (preg_match('~\Atemplate\s+config_path\s*=\s*(["\'])design/email/(?:header|footer)_template\1\z~i', $expression)) {
            return '';
        }
        $type = strtolower(strtok($expression, " \n\t") ?: '');
        $this->warn(preg_match('/\A[a-z][a-z0-9_]{0,40}\z/', $type)
            ? (string) __('Skipped unsupported %1 directive.', $type)
            : (string) __('Skipped an unsupported legacy directive.'));
        return '';
    }

    private function variable(string $name): string
    {
        $token = self::ALIASES[$name] ?? $name;
        if ($name === 'customer_name' && isset($this->tokens['order_data.customer_name'])) {
            $token = 'order_data.customer_name';
        }
        if (isset($this->tokens[$token])) {
            return "[[$token]]";
        }
        if (isset($this->variables[$name])) {
            $this->warn('Template-specific legacy variable values were imported as editable text.');
            return str_replace(['[[', ']]'], ['[ [', '] ]'], strip_tags($this->variables[$name]));
        }
        $this->warn(preg_match('/\A[a-zA-Z0-9_.-]{1,128}\z/', $name)
            ? (string) __('Skipped variable %1 because it is unavailable in the selected event.', $name)
            : (string) __('Skipped a legacy variable expression that needs extension code.'));
        return '';
    }
}
