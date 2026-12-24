<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Test;

use KramKit\EmailTemplates\Model\Composition;
use KramKit\EmailTemplates\Model\Delivery\Policy;
use KramKit\EmailTemplates\Model\Delivery\Repository;
use KramKit\EmailTemplates\Model\Mail\MimeComposer;
use KramKit\EmailTemplates\Model\Mail\SamplePdf;
use KramKit\EmailTemplates\Model\Studio\SpamRisk;
use KramKit\EmailTemplates\Model\Workspace;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;
use Symfony\Component\Mime\Part\TextPart;

if (PHP_SAPI !== 'cli' || !in_array('--local', $argv, true) || !in_array('--isolated-tables', $argv, true)
    || !is_file('app/bootstrap.php')) {
    exit(2);
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$app = $om->get(State::class);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$host = $db->getConfig()['host'] ?? '';
if ($app->getMode() !== State::MODE_DEVELOPER || !preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/D', $host)) {
    throw new RuntimeException('Run on a disposable developer store with a loopback database.');
}
$app->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$store = (int)array_values($om->get(StoreManagerInterface::class)->getStores())[0]->getId();
$worker = in_array('--worker', $argv, true);
$options = getopt('', ['local','isolated-tables','drafts:','workers:','rounds:','worker','editor']);
$editor = isset($options['editor']);
$workers = (int)($options['workers'] ?? 4);
$rounds = (int)($options['rounds'] ?? 20);
$count = (int)($options['drafts'] ?? 1000);
if ($workers < 1 || $workers > 8 || $rounds < 1 || $rounds > 200 || $count < 21 || $count > 5000) {
    throw new RuntimeException('Use 1–8 workers, 1–200 rounds and 21–5000 drafts.');
}

function ensure(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function measure(array &$times, string $key, callable $work): mixed
{
    $start = hrtime(true);
    $answer = $work();
    $times[$key][] = (hrtime(true) - $start) / 1e6;
    return $answer;
}

$owned = $children = [];
$prefix = 'mailtest_' . bin2hex(random_bytes(8)) . '_';
$number = 0;
if ($worker) {
    [$prefix, $number] = json_decode((string)fgets(STDIN), true, 5, JSON_THROW_ON_ERROR);
    ensure(is_string($prefix) && preg_match('/^mailtest_[a-f0-9]{16}_$/D', $prefix)
        && is_int($number) && $number >= 0 && $number < $workers, 'Unexpected worker input.');
}
$tables = ['design', 'revision', 'delivery', 'delivery_link'];
try {
    foreach ($tables as $suffix) {
        $base = 'kramkit_email_' . $suffix;
        $actual = $prefix . $suffix;
        if (!$worker) {
            $db->query('CREATE TABLE ' . $db->quoteIdentifier($actual) . ' LIKE '
                . $db->quoteIdentifier($resource->getTableName($base)));
            $owned[] = $actual;
        }
        $resource->setMappedTableName($base, $actual);
        ensure($resource->getTableName($base) === $actual && $db->isTableExists($actual), 'Isolation check failed.');
    }
    $workspace = $om->get(Workspace::class);
    $composer = $om->get(Composition::class);
    $repo = $om->get(Repository::class);
    $policy = $om->get(Policy::class);
    $mime = $om->get(MimeComposer::class);
    $risk = $om->get(SpamRisk::class);
    $input = ['name'=>'Store receipt', 'store_id'=>$store, 'scope'=>'stores', 'source'=>'sales_email_order_guest_template',
        'design'=>['blocks'=>[['type'=>'heading','text'=>'Order confirmation'], ['type'=>'native'],
            ['type'=>'text','text'=>str_repeat('Thank you for shopping. ', 55)]]]];
    if ($worker) {
        $shared = $workspace->get(1)['document'];
        $own = $workspace->get($number + 2)['document'];
        if ($editor) {
            $pair = [$workspace->get($count - 1)['document'], $workspace->get($count)['document']];
            if ($number % 2) {
                $pair = array_reverse($pair);
            }
        }
        $composer->preview($input);
        echo "ready\n";
        fflush(STDOUT);
        ensure(trim((string)fgets(STDIN)) === 'go', 'Start canceled.');
        $won = false;
        $shared['name'] = "Edited by worker $number";
        try {
            $workspace->change('save', [$shared], 1);
            $won = true;
        } catch (LocalizedException $error) {
            ensure($error->getMessage() === (string)__('Someone changed this design. Reload before continuing.'),
                'Unexpected save failure.');
        }
        $pairWon = false;
        if ($editor) {
            try {
                $both = $workspace->change('save', $pair, 1, response: 'ids');
                ensure($both['ids'] === array_column($pair, 'id'), 'Bulk result order changed.');
                $pairWon = true;
            } catch (LocalizedException $error) {
                ensure($error->getMessage() === (string)__('Someone changed this design. Reload before continuing.'),
                    'Unexpected bulk save failure.');
            }
        }
        $times = [];
        for ($i = 0; $i < $rounds; ++$i) {
            $tag = "sample-$number-$i";
            $input['design']['subject'] = $tag;
            $sample = measure($times, 'preview', fn() => $composer->preview($input, 0, false, $i % 2 ? 'long' : 'normal'));
            ensure($sample['subject'] === $tag && str_contains($sample['html'], $i % 2 ? 'WEB-2026-12000000981234567890' : '100000123')
                && !str_contains($sample['html'], 'Error filtering template'), 'Unexpected preview output.');
            if ($editor) {
                $assessment = measure($times, 'spam', fn() => $risk->assess($sample['subject'], $sample['html']));
                ensure(isset($assessment['score']) && $assessment['score'] >= 0 && $assessment['score'] <= 100,
                    'Missing spam assessment.');
            }
            $body = measure($times, 'mime', fn() => $mime->compose(new TextPart($sample['html'], 'utf-8', 'html'),
                true, [SamplePdf::part('invoice')])->toString());
            ensure(str_contains($body, 'sample-invoice.pdf') && str_contains($body, 'text/plain'), 'Invalid MIME body.');
            $row = ['store_id'=>$store, 'recipient_mask'=>'s***@example.com', 'recipient_hash'=>$policy->reference($tag),
                'open_token'=>$policy->reference("open-$tag"), 'source'=>$input['source'], 'template_code'=>'test',
                'status'=>'pending', 'created_at'=>time(), 'expires_at'=>time()+3600];
            $links = [];
            for ($n = 1; $n <= 8; ++$n) {
                $links[] = ['product_id'=>$n, 'token'=>$policy->reference("$tag-$n"), 'campaign'=>'preview', 'block_path'=>(string)$n];
            }
            measure($times, 'delivery', function () use ($row, $links, $store, $tag, $repo) {
                $ids = $repo->start([$row], $links);
                $repo->finish($ids, 'submitted');
                $repo->open($store, "open-$tag");
                $repo->click($store, "$tag-1", 1, 'preview');
            });
            $own['design']['subject'] = $tag;
            $save = measure($times, 'save', fn() => $editor
                ? $workspace->change('save', [$own], 1, response: 'record')
                : $workspace->change('save', [$own], 1));
            ensure($save['ids'] === [$number + 2], 'Saved the wrong draft.');
            $own = $workspace->get($number + 2)['document'];
            if ($editor) {
                ensure(!isset($save['list']) && $save['record']['document'] === $own
                    && (int)$save['record']['history'][0]['version'] === $i + 2, 'Inconsistent saved record.');
                $thumbs = measure($times, 'thumbnails', fn() => $workspace->thumbnails(range(1, 20)));
                ensure(count($thumbs) === 20 && $thumbs[$number + 2]['version'] === $i + 2, 'Stale thumbnail.');
                $term = $i % 2 ? 'THANK YOU FOR SHOPPING' : $tag;
                $found = measure($times, 'search', fn() => $workspace->searchText($term));
                ensure($found === ($i % 2 ? range(1, $count) : [$number + 2]), 'Incorrect search results.');
            }
            ensure($own['version'] === $i + 2 && $own['design']['subject'] === $tag, 'Lost revision.');
            $summary = measure($times, 'library', fn() => json_encode($workspace->listing(), JSON_THROW_ON_ERROR));
            ensure(count(json_decode($summary, true, 16, JSON_THROW_ON_ERROR)) === $count, 'Incorrect library size.');
        }
        echo json_encode(['times'=>$times,'won'=>$won,'pairWon'=>$pairWon,'peak'=>memory_get_peak_usage(true),'bytes'=>strlen($summary)],
            JSON_THROW_ON_ERROR) . PHP_EOL;
        return;
    }
    $doc = $composer->normalize($input);
    $json = json_encode(['design'=>$doc['design'], 'mail'=>$doc['mail']], JSON_THROW_ON_ERROR);
    for ($i = 1; $i <= $count; $i += 100) {
        $batch = [];
        foreach (range($i, min($count, $i + 99)) as $id) {
            $batch[] = ['design_id'=>$id,'name'=>"Receipt $id",'store_id'=>$store,'scope'=>'stores',
                'source'=>$input['source'],'version'=>1,'document'=>$json];
        }
        $db->insertMultiple($prefix . 'design', $batch);
    }
    $db->query("INSERT INTO {$prefix}revision (design_id,version,author,name,document)
        SELECT design_id,version,1,name,document FROM {$prefix}design");
    printf("%d drafts, %d bytes each, %d parallel workers, %d iterations per worker.\n", $count, strlen($json), $workers, $rounds);
    for ($n = 0; $n < $workers; ++$n) {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, ...array_slice($argv, 1), '--worker'],
            [['pipe','r'],['pipe','w'],STDERR], $pipes);
        ensure(is_resource($process), 'Worker creation failed.');
        $children[$n] = [$process, $pipes];
        stream_set_timeout($pipes[1], 120);
        fwrite($pipes[0], json_encode([$prefix, $n], JSON_THROW_ON_ERROR) . PHP_EOL);
    }
    foreach ($children as [, $pipes]) {
        ensure(trim((string)fgets($pipes[1])) === 'ready', 'Worker failed to initialize.');
    }
    $started = hrtime(true);
    foreach ($children as [, $pipes]) {
        fwrite($pipes[0], "go\n");
    }
    $stats = [];
    $peak = $wins = $pairWins = $bytes = 0;
    foreach ($children as $n => [$process, $pipes]) {
        $line = fgets($pipes[1]);
        ensure($line !== false, 'A load worker did not return results.');
        $result = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        foreach ($result['times'] as $name => $values) {
            $stats[$name] = array_merge($stats[$name] ?? [], $values);
        }
        $wins += (int)$result['won'];
        $pairWins += (int)$result['pairWon'];
        $peak = max($peak, $result['peak']);
        $bytes = max($bytes, $result['bytes']);
        fclose($pipes[0]);
        fclose($pipes[1]);
        unset($children[$n]);
        ensure(proc_close($process) === 0, 'Worker failed.');
    }
    $elapsed = (hrtime(true) - $started) / 1e9;
    $total = $rounds * $workers;
    foreach ($stats as $name => $values) {
        sort($values, SORT_NUMERIC);
        ensure(count($values) === $total, 'Incomplete metrics.');
        printf("%s (%d) p50 %.2f ms, p95 %.2f ms, max %.2f ms\n", $name, $total,
            $values[(int)ceil(.5*$total)-1], $values[(int)ceil(.95*$total)-1], max($values));
    }
    if ($editor) {
        ensure($pairWins === 1 && (int)$db->fetchOne("SELECT COUNT(*) FROM {$prefix}design
            WHERE design_id IN (?, ?) AND version=2", [$count - 1, $count]) === 2, 'Non-atomic pair update.');
        echo "Two-draft contention passed with a single winning batch.\n";
    }
    ensure($wins === 1 && (int)$db->fetchOne("SELECT COUNT(*) FROM {$prefix}revision") === $count + 1 + $total + ($editor ? 2 : 0),
        'Concurrent writes lost a revision.');
    ensure((int)$db->fetchOne("SELECT COUNT(*) FROM {$prefix}delivery WHERE status='submitted'
        AND clicked_at IS NOT NULL AND opened_at IS NOT NULL") === $total, 'Missing engagement or submission.');
    ensure((int)$db->fetchOne("SELECT COUNT(*) FROM {$prefix}delivery_link") === $total * 8
        && (int)$db->fetchOne("SELECT COUNT(*) FROM {$prefix}delivery_link WHERE clicked_at IS NOT NULL") === $total,
        'Link count or engagement mismatch.');
    printf("1 winner, %d stale saves rejected. %.2f mixed cycles/s. Max worker peak %.1f MiB. Library %d bytes.\n",
        $workers - 1, $total/$elapsed, $peak / 1048576, $bytes);
} finally {
    foreach ($children as [$process, $pipes]) {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
    }
    foreach (array_reverse($owned) as $table) {
        $db->query('DROP TABLE ' . $db->quoteIdentifier($table));
        ensure(!(int)$db->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$table]),
            'A fixture table was not removed.');
    }
    if ($owned) {
        echo "Verified cleanup of isolated tables.\n";
    }
}
