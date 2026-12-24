# Local performance and concurrency checks

## Repeat the workload

Run from the root of a disposable developer store with a loopback database, an active store view, the guest order event and an enabled module. Use a CLI PHP binary with process creation enabled. The harness requires permission to create and drop its own tables. Use an isolated test host to compare timings.

```sh
testfile=app/code/KramKit/EmailTemplates/Test/Load.php
php "$testfile" --local --isolated-tables --workers=1 --drafts=1000 --rounds=15
php "$testfile" --local --isolated-tables --workers=4 --drafts=1000 --rounds=30
php "$testfile" --local --isolated-tables --workers=4 --drafts=1000 --rounds=30 --editor
```

The parent creates four empty, randomly named copies of the design, revision, delivery and link tables. Workers map the module's table names to those copies. The parent checks row counts and drops the copies on exit, including when a worker reports an error. Check for the cleanup confirmation after each run. A forced process kill can bypass cleanup.

Each worker warms up Magento and reads the same revision before the start signal. Exactly one save should win. Each worker then alternates standard and long guest-order previews, assembles multipart mail with a synthetic PDF, records a submission and eight links, simulates an open and a click, edits its own draft and serializes the library. Every cycle checks the saved subject and version. No mail leaves the process. Throughput includes contention and validation. Stage timings cover only the named calls.

The default mode requests the full list after each save for comparison with 2.0.0. The editor mode requests a single saved record and history, checks the first 20 thumbnails against current versions and tests a second race. Workers submit the same pair of drafts in opposite orders. Exactly one complete pair must be saved and the result IDs must preserve request order. The library step still serializes the full summary list on every iteration to stress the server.

Starting with 2.1.0, editor mode also runs one content search per cycle. It alternates between the new subject of exactly one document and a shared phrase in every draft. Each worker compares the full list of returned IDs to the expected sequence. The interface requests this search only when an editor chooses it or reopens a saved view that includes email text.

## Local content checks in 2.2.0

Editor mode now times the local spam-risk assessment of each rendered preview. To repeat the release workload, use the following command.

```sh
php app/code/KramKit/EmailTemplates/Test/Load.php --local --isolated-tables --workers=4 --drafts=1000 --rounds=20 --editor
```

On Magento Open Source 2.4.9 and PHP 8.4.18, four workers completed 80 cycles with 1,000 drafts of 2,121 bytes. The local content check took 0.44 ms at the median and 0.93 ms at the 95th percentile. The 95th percentile was 15.68 ms for a preview, 9.72 ms for a save and 67.35 ms for content search. Each race produced one winner. The three stale individual saves were rejected. The harness removed its isolated tables and verified removal.

The timing covers local PHP work on a shared development machine. Network latency, browser rendering, AI generation, external delivery and production capacity need separate measurements.

## Content search under concurrent edits in 2.1.0

Magento Open Source 2.4.9 ran on PHP 8.4.18 with four local workers, 1,000 drafts of 2,121 bytes and 30 cycles per worker. All 120 searches returned exactly the expected IDs. Each of the two write races had one complete winner. Three stale single saves were rejected. The checks reconciled 120 independent revisions, 120 submissions and 960 links. The temporary tables were removed.

| Server operation | Median ms | 95th percentile ms | Maximum ms |
| --- | ---: | ---: | ---: |
| Search saved email text | 36.55 | 56.14 | 93.52 |
| Save with history | 2.80 | 7.50 | 22.69 |
| First 20 thumbnails | 0.77 | 1.58 | 8.34 |
| Library and JSON | 4.55 | 8.09 | 12.55 |
| Preview | 10.06 | 20.28 | 114.46 |
| MIME assembly | 0.89 | 2.25 | 36.85 |
| Delivery and links | 4.80 | 11.52 | 22.33 |

Peak worker memory was 46 MiB. The run completed 52.79 mixed cycles per second. These are local method timings and exclude network and browser costs. The workload and host contention differ from the earlier trials. Content search visits all active documents in pages of 50. Measure longer messages and larger libraries separately.

## Matched library workload in 2.0.1

Magento Open Source 2.4.9, PHP 8.4.18, 1,000 synthetic drafts of 2,121 bytes each. The same default-mode harness ran against the previous build and the optimized build during 2.0.1 development. Four workers completed 30 cycles each. Values are median / 95th percentile wall time in milliseconds, rounded to two decimals.

| Stage | 2.0.0 | Optimized |
| --- | ---: | ---: |
| Preview | 16.99 / 67.61 | 13.62 / 113.39 |
| MIME assembly | 1.29 / 9.27 | 0.92 / 4.80 |
| Delivery and links | 13.61 / 45.44 | 10.36 / 69.62 |
| Save with list refresh | 38.44 / 145.95 | 9.45 / 30.21 |
| Library and JSON | 37.60 / 116.77 | 5.84 / 14.67 |

Throughput was 21.64 and 54.12 mixed cycles per second respectively. Maximum worker memory was 50 and 46 MiB. The uncompressed library response decreased from 358,800 to 272,800 bytes. Each run recorded 120 submitted messages and 960 links. In both runs one competing save succeeded and three stale saves were rejected.

With a single worker and 15 cycles, the library median decreased from 22.72 to 4.11 ms and the save median from 25.03 to 6.45 ms. Throughput changed from 11.20 to 30.25 mixed cycles per second.

The shared host had substantial background activity. Tail latency increased for preview and delivery in the four-worker comparison. Run repeated trials with stable CPU and database resources before setting a latency target. The measured rates exclude network, SMTP, queues, external providers and browser rendering.

## Editor workload under contention in 2.0.1

The editor-mode run used 1,000 drafts, four workers and 120 cycles under heavier host contention. Both the single-record race and reversed pair race had exactly one winner. All revision, thumbnail, submission and link checks passed. The test confirmed removal of the four temporary tables.

| Stage | Median ms | 95th percentile ms |
| --- | ---: | ---: |
| Preview | 98.84 | 339.40 |
| MIME assembly | 2.96 | 54.43 |
| Delivery and links | 66.68 | 199.66 |
| Save with history | 34.03 | 159.15 |
| 20 thumbnails | 5.91 | 42.22 |
| Library and JSON | 22.32 | 100.76 |

Throughput was 10.63 mixed cycles per second and peak worker memory was 77 MiB. Host load and workload both differed from the comparison above. Use this run for concurrency and correctness evidence. Production sizing requires realistic document sizes, history depth, custom templates, recipient volumes and a separately measured mail queue.

## Operational limits

Paging bounds browser rows and cover queries. The initial library still reads summaries for every active draft to support filtering. Coverage also inspects the full document set. If either call becomes expensive on a larger store, measure both separately from ordinary saves. During a response-time investigation collect worker memory, database lock waits and slow queries alongside application timings.
