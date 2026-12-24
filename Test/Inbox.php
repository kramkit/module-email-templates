<?php

declare(strict_types=1);

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use KramKit\EmailTemplates\Model\Mail\SamplePdf;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\TextPart;

// Write a synthetic MIME message to standard output. No transport is constructed.
if (PHP_SAPI !== 'cli' || !in_array('--local', $argv, true) || !is_file('app/bootstrap.php')) {
    exit(2);
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    exit(2);
}
$state->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$store = array_values($om->get(StoreManagerInterface::class)->getStores())[0];
$doc = [
    'name' => 'Inbox proof', 'source' => 'sales_email_order_guest_template', 'store_id' => (int)$store->getId(),
    'design' => [
        'subject' => 'Sample order receipt', 'preheader' => 'A sample receipt with a demonstration invoice',
        'blocks' => [
            ['type' => 'brand', 'text' => 'Studio Supply'],
            ['type' => 'heading', 'text' => 'Thank you for your order'],
            ['type' => 'native'],
            ['type' => 'text', 'text' => 'This is a fictional order. No payment is due.'],
        ],
    ],
];
$rendered = $om->get(Composition::class)->preview($doc);
$html = preg_replace('~(href|src)="[^"]*"~i', '$1="https://example.com/"', $rendered['html']);
$html = preg_replace('~<img\b[^>]*>~i', '', $html);
$body = $om->get(MimeComposer::class)->compose(new TextPart($html, 'utf-8', 'html'), true, [SamplePdf::part('invoice')]);
$email = (new Email())->from('studio@example.com')->to('reader@example.com')->subject('[Preview] ' . $rendered['subject']);
$email->setBody($body);
echo $email->toString();
