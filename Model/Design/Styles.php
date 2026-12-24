<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Model\Design;

use Magento\Framework\Exception\LocalizedException;

final class Styles
{
    public const FONT_STACKS = [
        'Arial' => 'Arial,Helvetica,sans-serif',
        'Georgia' => 'Georgia,Times New Roman,serif',
        'Verdana' => 'Verdana,Geneva,sans-serif',
        'Tahoma' => 'Tahoma,Geneva,sans-serif',
        'Trebuchet MS' => 'Trebuchet MS,Arial,sans-serif',
    ];

    private const SELECTORS = [
        '.kk-heading', '.kk-text', '.kk-button', '.kk-image', '.kk-divider',
        '.kk-columns', '.kk-brand', '.kk-note', '.kk-link',
    ];

    /**
     * @return array<string, array<string, string>>
     */
    public static function parse(string $css, bool $source = false): array
    {
        $rules = [];
        while (trim($css) !== '') {
            if (!preg_match('/\A\s*([^{}]+)\{([^{}]*)\}/', $css, $match)) {
                throw new LocalizedException(__('Each custom CSS rule must have a selector and declarations.'));
            }

            $selectors = array_map('trim', explode(',', $match[1]));
            foreach ($selectors as $selector) {
                if (!in_array($selector, self::SELECTORS, true)
                    && !($source && preg_match('/\A\.email-[a-z][a-z0-9-]{0,40}\z/D', $selector))) {
                    throw new LocalizedException(__('The custom CSS selector "%1" is unavailable.', $selector));
                }
            }

            $declarations = self::declarations($match[2], $source);
            foreach ($selectors as $selector) {
                $rules[$selector] = array_replace($rules[$selector] ?? [], $declarations);
            }
            $css = substr($css, strlen($match[0]));
        }

        return $rules;
    }

    /**
     * @param array<string, array<string, string>> $rules
     */
    public static function stylesheet(array $rules): string
    {
        $stylesheet = '';
        foreach ($rules as $selector => $declarations) {
            $stylesheet .= '.kk-email ' . $selector . '{' . self::serialize($declarations) . "}" . PHP_EOL;
        }

        return $stylesheet;
    }

    /**
     * @param array<string, string> $properties
     */
    public static function serialize(array $properties): string
    {
        $css = '';
        foreach ($properties as $property => $value) {
            $css .= $property . ':' . $value . ';';
        }

        return $css;
    }

    public static function fontStack(string $input): string
    {
        if (trim($input) === '') {
            return '';
        }
        $families = array_map('trim', explode(',', $input));
        if (count($families) > 8) {
            throw new LocalizedException(__('Use up to eight comma-separated font families.'));
        }
        foreach ($families as $family) {
            if (!preg_match('/\A[a-z][a-z0-9-]*(?: [a-z0-9][a-z0-9-]*)*\z/iD', $family)
                || strlen($family) > 40 || in_array(strtolower($family), ['inherit', 'initial', 'unset', 'revert', 'revert-layer'], true)) {
                throw new LocalizedException(__('Use plain font family names, such as Avenir, Arial, sans-serif.'));
            }
        }

        return implode(',', $families);
    }

    public static function font(array $theme): string
    {
        return $theme['font_stack'] ?: self::FONT_STACKS[$theme['font']];
    }

    public static function declarations(string $body, bool $layout = false): array
    {
        $declarations = [];
        foreach (explode(';', trim($body)) as $declaration) {
            if (trim($declaration) === '') {
                continue;
            }

            [$property, $value] = array_pad(explode(':', strtolower($declaration), 2), 2, '');
            $property = trim($property);
            $value = trim($value);
            if ($property === 'font-family') {
                $value = self::fontStack($value);
            }
            if (!self::allowedValue($property, $value) && !($layout && self::layoutValue($property, $value))) {
                throw new LocalizedException(__('The custom CSS declaration "%1" is unavailable.', trim($declaration)));
            }
            $declarations[$property] = $value;
        }

        if ($declarations === []) {
            throw new LocalizedException(__('Each custom CSS rule needs at least one declaration.'));
        }

        return $declarations;
    }

    private static function allowedValue(string $property, string $value): bool
    {
        return match ($property) {
            'color', 'background-color', 'border-color' => (bool) preg_match('/\A#[a-f0-9]{6}\z/', $value),
            'font-size' => self::pixels($value, 12, 72),
            'font-family' => $value !== '',
            'border-radius' => $value === '0' || self::pixels($value, 0, 32),
            'letter-spacing' => $value === '0' || self::pixels($value, 0, 4),
            'font-weight' => (bool) preg_match('/\A(?:normal|bold|[1-9]00)\z/', $value),
            'font-style' => in_array($value, ['normal', 'italic'], true),
            'line-height' => (bool) preg_match('/\A(?:1\.[2-9]|2(?:\.[0-5])?)\z/', $value),
            'text-align' => in_array($value, ['left', 'center', 'right'], true),
            'text-decoration' => in_array($value, ['none', 'underline'], true),
            default => false,
        };
    }

    private static function layoutValue(string $property, string $value): bool
    {
        return match ($property) {
            'width', 'max-width', 'min-width', 'height' =>
                (bool) preg_match('/\A(?:auto|100%|[1-9][0-9]?%|[1-9][0-9]{0,2}px)\z/', $value),
            'margin', 'padding', 'border-spacing', 'margin-top', 'margin-bottom', 'padding-top', 'padding-bottom',
            'padding-left', 'padding-right' =>
                (bool) preg_match('/\A(?:0|auto|[0-9]{1,2}px)(?: (?:0|auto|[0-9]{1,2}px)){0,3}\z/', $value),
            'border', 'border-left', 'border-right', 'border-top', 'border-bottom' =>
                $value === '0' || (bool) preg_match('/\A[1-8]px (?:solid|dashed|dotted) #[a-f0-9]{6}\z/', $value),
            'border-collapse' => in_array($value, ['collapse', 'separate'], true),
            'vertical-align' => in_array($value, ['top', 'middle', 'bottom', 'baseline'], true),
            'white-space' => in_array($value, ['normal', 'pre-wrap'], true),
            default => false,
        };
    }

    private static function pixels(string $value, int $min, int $max): bool
    {
        return (bool) preg_match('/\A\d{1,2}px\z/', $value)
            && (int) $value >= $min
            && (int) $value <= $max;
    }
}
