<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Compiler;
use KramKit\EmailTemplates\Model\Design\Validator;
use KramKit\EmailTemplates\Model\Mail\PlainText;

final class ClientFixture
{
    public const ACTION = 'https://store.example.com/order/KK-4200';
    public const COPY = 'تأكيد الطلب';
    public const REFERENCE = 'ITEM-0812-F8A57B79E92D4457BFDE35D0CFD397CF4526F74D87E235A101A61761A7C6EB20';
    private const TOKENS = ['customer.name' => 'Customer name'];

    public static function render(int $width, string $direction, string $layout, bool $interactive = false): array
    {
        $design = [
            'subject' => 'Your order',
            'preheader' => 'Order details for [[customer.name]]',
            'theme' => ['width' => $width, 'direction' => $direction],
            'blocks' => [
                ['type' => 'heading', 'text' => self::COPY . ' · Café [[customer.name]]'],
                ['type' => 'image', 'size' => 1000, 'src' => 'https://images.example.com/header.png', 'text' => 'Header'],
                ['type' => 'columns', 'columns' => [
                    ['width' => 25, 'blocks' => [
                        ['type' => 'image', 'size' => 520, 'src' => 'https://images.example.com/mark.png',
                            'dark_src' => 'https://images.example.com/mark-dark.png', 'text' => 'Store mark'],
                        ['type' => 'text', 'text' => self::REFERENCE],
                    ]],
                    ['width' => 75, 'blocks' => [
                        ['type' => 'columns', 'columns' => [
                            ['width' => 50, 'blocks' => [
                                ['type' => 'image', 'size' => 520, 'src' => 'https://images.example.com/detail.png',
                                    'text' => 'Detail'],
                            ]],
                            ['width' => 50, 'blocks' => [
                                ['type' => 'image', 'size' => 32, 'src' => 'https://images.example.com/mark.png',
                                    'text' => 'Small mark'],
                                ['type' => 'text', 'text' => '東京 · Ålesund · دبي'],
                            ]],
                        ]],
                    ]],
                ]],
                ['type' => 'button', 'text' => 'View order', 'url' => self::ACTION, 'align' => 'center'],
                ['type' => 'native'],
            ],
        ];
        if ($layout !== 'visual') {
            $design['html_source'] = '<!doctype html><html lang="en"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Receipt</title>'
                . '<style>.email-banner{color:#334455;}</style></head>'
                . '<body dir="' . $direction . '" style="padding:8px;"><p class="email-banner">Receipt</p>'
                . '<div data-kk-content="' . $layout . '"></div></body></html>';
        }
        $native = [
            'body' => '<table class="order-details"><tr><td>Order number</td><td>KK-4200</td></tr></table>'
                . '<table class="email-items"><thead><tr><th>Item</th><th>Total</th></tr></thead>'
                . '<tbody><tr><td>' . self::REFERENCE . '</td><td>€48.00</td></tr></tbody></table>'
                . '<p><a href="' . self::ACTION . '">View order details</a></p>',
            'styles' => '.email-items .price { color: #242424; }',
            'interactive' => $interactive,
        ];

        return (new Compiler(new Validator(), new PlainText()))->render(
            $design,
            self::TOKENS,
            $native,
            ['customer.name' => 'Noor & Co.']
        );
    }
}
