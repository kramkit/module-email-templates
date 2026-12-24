<?php

declare(strict_types=1);

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Design\BrandSlots;
use KramKit\EmailTemplates\Model\Library\Catalog;
use KramKit\EmailTemplates\Model\Studio\SpamRisk;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !in_array('--local', $argv, true) || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(2);
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    exit(2);
}
$state->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$composer = $om->get(Composition::class);
$docs = json_decode(stream_get_contents(STDIN), true, 56, JSON_THROW_ON_ERROR);
if (in_array('--sample', $argv, true)) {
    $out = $composer->preview($docs['document'], 0, !empty($docs['interactive']), $docs['scenario'] ?? 'normal');
    echo json_encode($out, JSON_THROW_ON_ERROR);
    exit;
}
$stores = array_slice(array_values($om->get(StoreManagerInterface::class)->getStores()), 0, 2);
$expected = in_array('--presets', $argv, true) ? 52 : count(Catalog::EVENTS) * 18;
if (count($stores) !== 2 || count($docs) !== $expected) {
    throw new RuntimeException('Run Designs.cjs --json and provide two test stores.');
}
$events = $om->get(\KramKit\EmailTemplates\Model\Library::class)->all();
$branded = in_array('--brand', $argv, true);
$identity = [
    ['brand_slot'=>'logo', 'type'=>'image', 'src'=>'@logo', 'text'=>'Store logo', 'size'=>140, 'padding'=>12, 'align'=>'center'],
    ['brand_slot'=>'header', 'type'=>'brand', 'text'=>'[[store.frontend_name]]', 'align'=>'center', 'size'=>20, 'padding'=>20],
    ['brand_slot'=>'footer', 'type'=>'text', 'text'=>'Thanks for visiting.', 'align'=>'center', 'size'=>13, 'padding'=>12],
];
$risk = $om->get(SpamRisk::class);
$levels = ['low' => 0, 'moderate' => 0, 'high' => 0];
$skipped = [];
$count = 0;
foreach ($docs as $index => $doc) {
    if (!isset($events[$doc['source']])) {
        $skipped[$doc['source']] = true;
        continue;
    }
    if ($branded) {
        if (isset($events[$doc['source']]['fragment'])) {
            continue;
        }
        $doc = $composer->normalize($doc);
        $blocks = BrandSlots::apply($doc['design']['blocks'], $identity);
        $doc['design']['blocks'] = BrandSlots::apply($blocks, $identity, true);
        $rendered = $composer->preview($doc);
        $dom = new DOMDocument();
        @$dom->loadHTML($rendered['html'], LIBXML_NONET);
        $xp = new DOMXPath($dom);
        if ($xp->query('//img[@alt="Store logo"]')->length !== 1
            || $xp->query('//*[contains(@class,"kk-brand")]')->length !== 1) {
            throw new RuntimeException('Unexpected brand count for ' . $doc['source'] . ' at index ' . $index);
        }
        ++$count;
        continue;
    }
    foreach ($stores as $store) {
        $doc['store_id'] = (int)$store->getId();
        $out = $composer->preview($doc);
        if (empty($events[$doc['source']]['fragment'])) {
            $assessment = $risk->assess($out['subject'], $out['html']);
            if (!isset($levels[$assessment['level'] ?? ''])) {
                throw new RuntimeException('Missing content assessment for ' . $doc['source']);
            }
            ++$levels[$assessment['level']];
        }
        $interactive = $composer->preview($doc, 0, true, $index % 2 ? 'long' : 'minimal');
        foreach ([$out, $interactive] as $rendered) {
            if (!trim($rendered['subject']) || !trim($rendered['text'])
                || preg_match('~(?:/key/|/localadmin/|preview-only|Error filtering template|\{\{(?:var|trans|layout|block|depend|if|template)\b)~',
                    $rendered['subject'] . $rendered['html'])) {
                throw new RuntimeException('Review the sample for ' . $doc['source'] . ' at index ' . $index);
            }
        }
        if (preg_match('/data-kk-(?:edit|row)=/', $out['html']) || !str_contains($interactive['html'], 'data-kk-row="0"')) {
            throw new RuntimeException('Incorrect editor metadata for ' . $doc['source']);
        }
        $count += 2;
    }
}
if (!$count || array_diff(array_keys($skipped), ['sales_cancellation_confirm_guest'])) {
    throw new RuntimeException('Unexpected missing templates: ' . implode(', ', array_keys($skipped)));
}
if ($skipped) {
    echo 'Skipped unavailable optional events: ' . implode(', ', array_keys($skipped)) . PHP_EOL;
}
if ($branded) {
    echo "Verified one logo and one header after repeated Brand Kit application on $count starters.\n";
    exit;
}
echo "Content assessments for full messages: " . json_encode($levels, JSON_THROW_ON_ERROR) . PHP_EOL;
echo "Verified $count standard and interactive previews across two store views.\n";
