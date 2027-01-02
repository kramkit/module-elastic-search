# KramKit Search Studio

> [Guide](https://kramkit.com/extensions/search-studio/#guide-1.2.1-rc.2) · [Screenshots](https://kramkit.com/extensions/search-studio/#extension-screenshots-title) · [Installation](https://github.com/kramkit/module-elastic-search/blob/v1.2.0/README.md#install) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=search-studio)

## 1.2.1-rc.2 · Staging release

The vector import command reads a bounded local file and rejects oversized input before loading the index.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

`KramKit_ElasticSearch` is a Magento 2 module for catalog discovery, store-view merchandising and search reporting. It uses Magento's catalog index and built-in search connection. The reference environment is Magento Open Source 2.4.9 with OpenSearch. See [verification](docs/Verification.md) for the runtime coverage and limitations.

## PHP 8.5 compatibility candidate

Version 1.2.1-rc.2 fixes a PHP 8.5 deprecation for standalone template blocks. Test it on staging with the active theme and checkout.

From the Magento project root, install the exact candidate through Composer. Keep a single copy of the module. Follow the setup commands below and check the storefront and checkout.

```sh
composer require kramkit/module-elastic-search:1.2.1-rc.2
```

## What is new in 1.2.0

- [Cloud AI](docs/Cloud.md) adds opt-in OpenAI and Gemini catalogs, cached phrases, per-store limits and reviewable synonym drafts. No key is required for local search.
- [Product conditions](docs/Conditions.md) combine options, categories, sales and dates. The [product dictionary](docs/Dictionary.md) recognizes cross-script aliases.
- [Scheduled feeds](docs/Integrations.md) add store-specific content and review scores from approved JSON and CSV files.
- [CMS widgets](docs/Widget.md), a [standalone search element](docs/Headless.md) and [multiple wish lists](docs/Wishlist.md) provide additional storefront options.
- [Daily session counts](docs/Activity.md), a catalog health check and a [local benchmark](docs/Benchmark.md) help operators assess each store.

## Core search capabilities

- Find parent products by variation SKU, use additional public identifiers and configure language analysis, bidirectional synonyms and per-field matching.
- Combine category and option ranking rules with a second search term, optional sort orders, a short search path and zero-result recovery.
- Offer a brand directory, optional KramKit Blog and SEO Suite FAQ results, curated links and public store suggestions.
- Arrange the header panel, offer product shelves, support wishlist actions and let shoppers manage opt-in history.
- Review period changes in Search Insights. Generate disabled spelling drafts and build an optional offline catalog model from the command line.

## Install

Extract the package directly into `app/code/KramKit/ElasticSearch`. The module root must contain `registration.php` and `composer.json`. Use an existing supported search engine and confirm the search cluster can create and write new indices.

```sh
php bin/magento module:enable KramKit_ElasticSearch
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento indexer:reindex catalogsearch_fulltext
php bin/magento cache:clean config layout block_html full_page
php bin/magento indexer:status catalogsearch_fulltext
php bin/magento kramkit:search:health
```

When upgrading, regenerate interceptors and static assets, run the schema upgrade and rebuild the catalog index. The new fields require a full reindex. The optional content integrations require their respective modules and are disabled by default.

Open **Stores → Configuration → Catalog → KramKit Search Studio** and review each store view. Ranking and instant search start enabled. Browser history, aggregate analytics, natural-language price filtering, expensive SKU infix matching and the offline similarity feed start disabled.

In **Marketing → SEO & Search → KramKit Search Studio**, add a rule, compare its proposed results with the live ranking, then save it. A saved enabled rule takes effect on its schedule without a product reindex. Use **Search Insights** to monitor demand after opting in.

- [Merchant and developer handbook](docs/Handbook.md)
- [Delivery plan](docs/Plan.md)
- [Checks and compatibility](docs/Verification.md)
- [Release notes](CHANGELOG.md)

## License

[MIT](LICENSE)
