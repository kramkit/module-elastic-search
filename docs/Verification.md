# Search Studio 1.2.0 verification

## Release checks

The updated module was installed over 1.1.0 on Magento Open Source 2.4.9 with PHP 8.4.18 and OpenSearch 2.12.0. The independent load-test installation used a private database and index prefix. The shared local storefronts kept their original 21 source products. No external provider account or customer data was used in load generation.

| Area | Observed behavior |
| --- | --- |
| Upgrade and index | All eight module tables present. Database status current. A full rebuild on the development installation returned Ready with zero backlog and two green store indices. Each store had 14 indexed products. Both found the expected parent from the compact SKU. |
| Build | Magento generated dependency injection code and interceptors successfully on the isolated installation. The compiled ranking check returned twelve products. The new health command verified both mappings and counts on both installations. |
| Admin | The cloud meter, action form, pending counts, rule editor, field selectors, recent activity and settings rendered with the Magento admin area loaded. The weight control was checked after decoding its HTML and JSON configuration. |
| Automated checks | PHPUnit passed 125 tests with 689 assertions. All 21 Node tests and all three standalone analytics tests passed. Composer metadata, 130 PHP sources including templates and test scripts, and 21 XML documents passed their checks. |
| Catalog and search | For each shared store, an in-memory exclusion removed exactly one hit without changing subsequent live results. Instant search and both GraphQL queries returned twelve matches for the misspelling. Invalid array input returned HTTP 400. No-store headers were present. |
| Dictionary and groups | Japanese, Korean and French aliases each matched the expected 50 products in the larger catalog. A category and nested negative condition compiled and ran through the real search adapter. |
| Cloud fixtures | Deterministic OpenAI and Gemini transport doubles exercised the Magento publisher, database quota, protocol validation, local scoring, complete reuse of 5,014 vectors, provider backoff and cached failover. Each model returned the expected synthetic product from the warmed phrase. A maximum price below its price excluded it. |
| Provider key configuration | Magento encrypted two synthetic markers through its configuration backend and returned their original values at the selected store scope. Clearing the vector cache removed the warmed semantic result. No production key was used. |
| Static assets | All 50 published module asset copies matched the source files. Both storefronts returned the expected scripts and styles over HTTP and served the normal phrase and compact SKU result pages. |
| Vocabulary | A simulated response created a disabled draft in the store locale. Repeating the scheduled queue skipped the existing draft and the successful and unseen terms. No provider generated real semantic predictions in these tests. |
| Feed import | Manual JSON import displayed three content groups and an attributed rating of 84 on a visible SKU in the first store. The second store retained its native score. The scheduled CSV importer replaced the first snapshot with a FAQ and a score of 90. |
| Activity | Without consent the session table stayed empty. With two simulated consented browser keys, three eligible interactions produced two sessions and one miss. No raw session cookie is retained. |
| UI | Two Magento-rendered widgets coexisted with a headless component in a same-origin fixture. Mouse and keyboard checks covered separate results, Escape, product initials, prices, an external rating label and a warmed semantic match. The browser check used an injected fixture page, separate from a merchant-edited CMS layout. |
| GraphQL images | Searches for image-free products on both stores produced no new invalid placeholder errors after fixing the empty image path. |
| Elasticsearch 8 | Version 8.19.18 rebuilt both store aliases in six seconds. The health command found 5,014 products per store. Both catalog tests, a nested ranking preview, all three dictionary aliases, the fixture-based semantic shortlist and the budget exclusion passed. |
| Load | See the [benchmark](Benchmark.md) for all 36 stages. All 14,520 measured requests returned the expected counts, with 12,696 requests on 1.2 and 1,824 on 1.1. The runs include 720 mixed queries during an OpenSearch rebuild and another 720 on Elasticsearch 8. |

## Storefront script integrity

On Magento Open Source 2.4.9, `Test/Integration/StaticIntegrity.test` detected a stale hash for `autocomplete.js` and an absent record for `search-element.js`. After the records were refreshed, both scripts matched the deployed files in Magento Luma, Magento Blank and Hyvä Default for `en_US`. The Luma category search returned suggestions, supported Arrow Down and Escape and reopened on input. A guest checkout loaded the autocomplete script with its integrity attribute and rendered the shipping step. No order was submitted.

## Previous compatibility checks for 1.1.0

These historical results describe release 1.1.0. The independent 1.2.0 checks above used both engines.

### Test environment

The functional run used Magento Open Source 2.4.9, PHP 8.4.18 and two store views with Hyvä and Luma. Two independent test engines were connected to a private copy of Magento in sequence. Elasticsearch 8.19.18 ran with the English supplemental analyzer. OpenSearch 2.12.0 ran with CJK analysis. These are engineering test results. Confirm the engine versions supported by the target Magento release before selecting a production configuration.

### Results

| Area | Observed behavior |
| --- | --- |
| Upgrade | The local installation upgraded from 1.0.0, loaded six tables and reported all schema and data updates current. Regenerating the GraphQL interceptor after the constructor change was essential. |
| Compilation and admin | Magento generated dependency injection configuration and interceptors. The compiled ranking command returned twelve products. The admin area rendered the rule editor, weight control with catalog attributes and demand report with previous-period data. The new configuration fields resolved successfully. |
| Source validation | Composer metadata, 95 PHP sources including tests and templates, and 20 Magento XML documents passed their checks. |
| Automated checks | PHPUnit passed 44 tests and 202 assertions. All 20 JavaScript tests and the three standalone analytics, discovery and vocabulary suites passed. |
| Search indices | Both engines rebuilt the Magento full-text index and switched two store aliases. The test data included 18 documents per store, with 14 search-visible products. Replica allocation was limited by single-node operation. |
| Engine compatibility | Elasticsearch 8 used the indexed numeric product ID for sorting. Neither engine required enabling field data on the internal document ID. |
| Relevance | Both engines returned twelve products for `trial` and suggested `trail`. A punctuation-free child code returned one visible parent. A reciprocal synonym and a mapped term each found twelve products. The budget query `trail under 40` returned three. |
| Merchandising | The store-specific boost changed the relevant order. A draft exclusion removed one visible product without changing subsequent live results in either store. Explicit bestseller and price orders remained available. |
| APIs | The native GraphQL product count and `kramkitSearch` agreed on twelve matches in both stores and on both engines. The standard six-item JSON preview returned a full count and private, no-store headers. Invalid arrays, excessive length and forbidden characters received HTTP 400. GraphQL returned an input error for an invalid phrase. |
| Routes | Twenty-eight HTTP cases across the two storefronts covered result and refinement pages, short URLs, brands, sorting, empty content, recommendations, invalid queries and redirects. A unique variation code redirected to its parent on both themes. A missing readable HTML path redirected to search when configured. |
| Desktop | In both headers, typing `trail` showed twelve hits. Arrow selection, Escape and Enter worked. On Hyvä the Articles tab showed the matching link. Refining by `amber` left two products. |
| Narrow viewport | In 375-pixel browser frames both themes showed readable cards and prices. Escape closed the panel and the privacy control stayed clear of the results. |
| Brands | Featured options and the alphabetical selector appeared. The selected brand had one page heading. Both themes displayed a €15 sale price with a €20 regular price, and a second product at €30. |
| Other content | All four curated groups returned matches. The KramKit Blog integration excluded drafts, restricted, expired, scheduled and non-indexable posts. The KramKit SEO Suite integration matched an active FAQ question and its answer preview, skipped an inactive question and respected the selected store. |
| Discovery | Featured items, recent sales and recently viewed products were exercised with a hidden product ID excluded. Public links from the other store used its destination and restored the original store context. Only approved successful terms were eligible for popularity ranking. |
| Local model | The learning command published a snapshot for 14 eligible products. A new combination of known catalog words found candidates. The vocabulary command proposed a correction for six unsuccessful searches, created one disabled draft and added no duplicates on a second run. |
| Account history | The model and controller checks covered unauthenticated access, form keys, session grants, opt-in, per-store limits, duplicate removal, expiry, clear and opt-out. The history table contained product references without raw search phrases. A fixture session passed the native wishlist controller check and an invalid form key failed. Test transactions were rolled back. |
| Signed-in HTTP tests | An isolated customer logged in twice. Activity persisted, and the second session rejected the first session's grant. Clearing and disabling history worked. The native wishlist showed the submitted product. The quick-add URL from a live result put the intended product in the cart. The test account, account history, wishlist and cart were removed. |
| Reporting and limits | Tests exercised report eligibility, sensitive text suppression, click tokens, rate limiting, store selection and previous-period calculations. |

## Development reindex recovery

The original local cluster refused new index creation while free space was below its high watermark. The storefronts now use a dedicated loopback catalog node on a reserved local volume with disk allocation safeguards enabled. The original node and its data were preserved. Refreshing stale interception configuration also restored registration of the supplemental analyzer. Both store aliases passed a fresh rebuild and a subsequent compact-code check.

The health command verifies read access to existing mappings and the current indexer state. Check storage and cluster write permissions separately before reindexing.

```sh
php bin/magento indexer:reindex catalogsearch_fulltext
php bin/magento indexer:status catalogsearch_fulltext
php bin/magento kramkit:search:health
```

## Repeat the checks

Use a development Magento root with the module installed under `app/code`, Magento development dependencies and Node.js. Generate the Magento factories with dependency compilation before running PHPUnit. Choose a visible SKU in the first twelve matches for the two ranking checks. Replace the store and sample catalog values with actual staging data.

```sh
php vendor/bin/phpunit --no-configuration --bootstrap app/bootstrap.php --do-not-cache-result app/code/KramKit/ElasticSearch/Test/Unit app/code/KramKit/ElasticSearch/Test/Studio
php app/code/KramKit/ElasticSearch/Test/Analytics/RecorderTest.test
php app/code/KramKit/ElasticSearch/Test/Analytics/DiscoveryTest.test
php app/code/KramKit/ElasticSearch/Test/Analytics/VocabularyTest.test
node --test app/code/KramKit/ElasticSearch/Test/Frontend/*.test.cjs app/code/KramKit/ElasticSearch/Test/Studio/weights.test.cjs
php app/code/KramKit/ElasticSearch/Test/Integration/Catalog.test default trail PACK-01
php app/code/KramKit/ElasticSearch/Test/Integration/StaticIntegrity.test Magento/luma en_US
php bin/magento kramkit:search:check trail --store=default --min=1 --expect=PACK-01 --top=12
php bin/magento kramkit:search:learn default
php bin/magento kramkit:search:vocabulary default --days=30 --min=5
```

The catalog script uses a temporary in-memory exclusion and checks that live ranking is restored. The last two commands omit `--apply` to leave the catalog snapshot and draft rules unchanged.

## Store acceptance still required

Provider protocols and local input quotas were exercised with simulated responses. No billable API calls were made. Verify live key permissions, model availability, response quality and latency with approved data. The local Open Source installation cannot exercise native multiple-list selection with Adobe Commerce. Its private endpoint was tested with simulated customers, store scopes, lists and form keys. Recheck the target theme, wishlist flow and individual external data sources on staging.

Validate target engine support, third-party analyzers, admin permissions in authenticated sessions, customer groups, tax and currency display, custom product types, extensions that override price rendering, real device keyboards, production identity providers, catalog size and sustained traffic. The test catalog cannot establish production performance, conversion impact or comparative relevance. No checkout or purchase was submitted.
