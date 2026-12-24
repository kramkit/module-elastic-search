# Local search benchmark

Run only against a disposable local Magento test instance populated with synthetic catalog data. Do not use customer data, production, or a shared server. The harness sends search requests and may exercise normal application logging and caches. Confirm that the store, search service and catalog are ready before running. HTTP loopback is required. Proxies and redirects are not followed. Each stage runs a fixed number of requests with bounded concurrency. Warm-up requests are excluded from results.

Create a local JSON file outside the repository, using the cases below.

```json
[
  {"kind":"suggest","query":"sample","checks":[{"path":["query"],"equals":"sample"}]},
  {"kind":"graphql","query":"sample","checks":[{"path":["data","kramkitSearch","query"],"equals":"sample"}]},
  {"kind":"products","query":"sample","checks":[{"path":["data","products","total_count"],"equals":1}]}
]
```

Adjust checks to match your fixture and response. Each path is an array of object keys or array indexes. Each check requires exact equality. Include at least one meaningful check for every case. An empty checks array verifies only HTTP 200 and valid JSON without GraphQL errors. `products` is an optional native GraphQL comparison. Run separate case files when comparing endpoints, since mixed results aggregate them together.

```sh
python3 Test/Performance/search.py --base-url http://127.0.0.1:8080 --cases $HOME/search-cases.json --stages 1,4,8 --requests 100 --warmup 10 --output $HOME/search-benchmark
```

The URL may include a Magento base path. Use a dedicated test store and choose stages appropriate to its capacity. Concurrency is limited to 64. Requests are limited to 100000 per stage, warm-up to 1000, and timeout to 60 seconds. Each stage cycles through cases. JSON and CSV files contain counts, HTTP status counts, elapsed wall time, completed requests per second, and nearest-rank latency percentiles in milliseconds. Latencies include failures. Throughput counts all completed attempts. Incorrect responses, HTTP failures and transport/JSON errors are counted separately. Review failures before interpreting latency. The tool does not alter server configuration or collect response bodies in output.

## Release measurements

Magento Open Source 2.4.9 ran on the same local workstation with nginx, four on-demand PHP 8.4.18 FPM workers, MySQL 8.4 and private single-node engines. The OpenSearch 2.12 run was followed by an Elasticsearch 8.19.18 compatibility run. The catalog included 5,000 generated variants of ten color and ten product names plus a small parent and child fixture. Each of the two store aliases returned 5,014 product documents. HTTP load used the default store and loopback. Developer mode, caches and host activity affect timing. No production service or paid inference endpoint was tested.

All 14,520 measured requests returned HTTP 200 and their expected result counts, including 12,696 requests on the 1.2 release line. Warm-ups were excluded. Each row represents a separate closed-loop stage. The harness measures completed requests, including PHP worker queueing. It checks JSON and result totals. It does not evaluate ranking quality, client rendering or time to type.

- **Sweep** used 16 warm-ups per route followed by 96 requests at each concurrency. Each route used the same eight query and count pairs. They were `voyager` (5,000), `voyager cobalt backpack` (50), `trial` (12), `data01234` (1), `noSuchVoyageHere` (0), `emerald` (501), `mist lantern` (50) and `trail` (12).
- **Repeat** restarted the isolated workers and refreshed configuration separately for each release. Each route used 32 warm-ups and 320 measured requests at eight clients. Cloud and external feeds were off for both baseline comparisons. The sweep and repeat used development builds before the last dictionary and missing-thumbnail changes.
- **Cached AI** used 16 warm-ups per route. Two warmed semantic queries returned the target SKU, an unseen phrase returned zero and a lexical query returned twelve. The vectors came from deterministic provider fixtures. A store review and content feed was enabled. No network inference time is included.
- **Reindex** mixed all three routes with twelve queries each. It added two semantic phrases, a Japanese dictionary entry and a price constraint that excluded the semantic result to the original eight queries. The warm-up used 36 requests. A native full reindex completed in 12 seconds while traffic continued. Both store aliases switched from generation four to five. An unloaded full rebuild with the dictionary took seven seconds.
- **Compiled** repeated that 36-case mix on the final module with generated Magento dependency injection configuration and corrected handling for missing catalog images, starting with 36 warm-ups. It ran with a stable index. Compare concurrency stages within this run. The earlier development runs have different build and workload conditions.
- **Extended** ran 7,200 requests at twelve concurrent clients after 36 warm-ups. It lasted 113.96 seconds, with a p95 of 227.1 ms and a p99 of 256.0 ms. PHP workers were configured to recycle after 650 requests. Eight clean worker exits were recorded. The largest sampled sum of worker resident sizes was 352 MiB, sampled every three seconds. Shared pages can be counted more than once. This measure excludes the PHP master, database and search engine.
- **Elasticsearch 8** repeated the compiled 36-case workload after a full rebuild on Elasticsearch 8.19.18, with the supplemental English analyzer, 36 warm-ups and 720 requests at eight clients. All other stages used OpenSearch. The engine configurations differ, so timings cannot establish which engine is faster.

The `suggest` route uses the instant JSON panel. The `graphql` route calls `kramkitSearch`. The `products` route calls Magento's native GraphQL product search with Search Studio installed. The mixed rows combine the three requests in equal proportion.

The short native GraphQL sweep at eight clients showed a higher p95 for 1.2. That difference did not persist in the longer repeat. In the compiled mixed run, throughput stayed near 64–67 requests per second while p95 grew from 146 ms at eight clients to 516 ms at 32 clients. With this workload, extra concurrent clients mostly added waiting time. Measure worker capacity and cache misses against the target installation before setting service objectives. These short tests establish neither sustained production capacity nor a speed comparison with another product.

### Sweep

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.1.0 | suggest | 1 | 96 | 96 | 9.15 | 105.7 | 146.2 | 254.3 | 254.3 |
| 1.1.0 | suggest | 4 | 96 | 96 | 30.41 | 127.9 | 171.6 | 201.7 | 201.7 |
| 1.1.0 | suggest | 8 | 96 | 96 | 25.13 | 317.4 | 384.0 | 404.1 | 404.1 |
| 1.1.0 | graphql | 1 | 96 | 96 | 9.51 | 104.2 | 117.9 | 133.9 | 133.9 |
| 1.1.0 | graphql | 4 | 96 | 96 | 30.23 | 126.5 | 180.7 | 198.5 | 198.5 |
| 1.1.0 | graphql | 8 | 96 | 96 | 28.05 | 271.8 | 363.7 | 375.8 | 375.8 |
| 1.1.0 | products | 1 | 96 | 96 | 11.81 | 79.2 | 104.5 | 246.0 | 246.0 |
| 1.1.0 | products | 4 | 96 | 96 | 41.42 | 90.8 | 125.0 | 136.3 | 136.3 |
| 1.1.0 | products | 8 | 96 | 96 | 41.39 | 185.0 | 225.3 | 253.1 | 253.1 |
| 1.2.0 | suggest | 1 | 96 | 96 | 10.12 | 96.8 | 124.7 | 138.0 | 138.0 |
| 1.2.0 | suggest | 4 | 96 | 96 | 28.24 | 133.4 | 218.8 | 341.0 | 341.0 |
| 1.2.0 | suggest | 8 | 96 | 96 | 32.70 | 238.1 | 280.8 | 305.7 | 305.7 |
| 1.2.0 | graphql | 1 | 96 | 96 | 9.64 | 104.2 | 119.2 | 133.9 | 133.9 |
| 1.2.0 | graphql | 4 | 96 | 96 | 29.73 | 127.6 | 171.1 | 183.8 | 183.8 |
| 1.2.0 | graphql | 8 | 96 | 96 | 32.71 | 239.3 | 282.4 | 286.8 | 286.8 |
| 1.2.0 | products | 1 | 96 | 96 | 11.70 | 77.7 | 124.1 | 190.2 | 190.2 |
| 1.2.0 | products | 4 | 96 | 96 | 38.91 | 93.9 | 142.2 | 243.1 | 243.1 |
| 1.2.0 | products | 8 | 96 | 96 | 34.40 | 217.2 | 340.4 | 367.9 | 367.9 |

### Repeat

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.1.0 | suggest | 8 | 320 | 320 | 28.67 | 271.8 | 347.8 | 423.2 | 462.7 |
| 1.1.0 | graphql | 8 | 320 | 320 | 27.43 | 288.3 | 332.5 | 366.8 | 392.6 |
| 1.1.0 | products | 8 | 320 | 320 | 34.51 | 228.3 | 268.8 | 284.3 | 294.6 |
| 1.2.0 | suggest | 8 | 320 | 320 | 33.15 | 239.2 | 265.2 | 292.4 | 300.9 |
| 1.2.0 | graphql | 8 | 320 | 320 | 28.14 | 275.9 | 342.8 | 394.9 | 404.4 |
| 1.2.0 | products | 8 | 320 | 320 | 35.76 | 221.3 | 261.5 | 274.9 | 288.7 |

### Cached AI

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.2.0 | suggest | 8 | 192 | 192 | 35.18 | 217.4 | 284.1 | 329.9 | 336.3 |
| 1.2.0 | suggest | 16 | 192 | 192 | 34.99 | 428.9 | 557.1 | 606.6 | 613.4 |
| 1.2.0 | graphql | 8 | 192 | 192 | 32.38 | 239.9 | 281.5 | 303.8 | 306.5 |
| 1.2.0 | graphql | 16 | 192 | 192 | 32.56 | 480.8 | 529.5 | 557.6 | 560.5 |
| 1.2.0 | products | 8 | 192 | 192 | 34.89 | 219.0 | 302.0 | 364.6 | 401.4 |
| 1.2.0 | products | 16 | 192 | 192 | 35.97 | 431.4 | 507.2 | 535.6 | 541.5 |

### Reindex

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.2.0 | mixed | 8 | 720 | 720 | 32.17 | 240.7 | 322.0 | 384.9 | 417.6 |

### Compiled

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.2.0 | mixed | 8 | 360 | 360 | 66.66 | 117.6 | 146.0 | 166.8 | 176.8 |
| 1.2.0 | mixed | 16 | 360 | 360 | 63.94 | 238.0 | 332.2 | 396.1 | 414.4 |
| 1.2.0 | mixed | 32 | 360 | 360 | 67.02 | 471.2 | 516.2 | 545.9 | 553.8 |

### Extended

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.2.0 | mixed | 12 | 7200 | 7200 | 63.18 | 187.1 | 227.1 | 256.0 | 336.6 |

### Elasticsearch 8

| Release | Route | Clients | Requests | Correct | Req/s | p50 ms | p95 ms | p99 ms | Max ms |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1.2.0 | mixed | 8 | 720 | 720 | 42.92 | 179.2 | 258.9 | 314.1 | 356.4 |
