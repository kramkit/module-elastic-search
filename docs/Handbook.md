# KramKit Search Studio

Build a search experience around your own catalog. Start with one common phrase, one difficult SKU and one search that currently finds nothing. Test the same cases after every major change to the catalog or search configuration.

## 1. Install and confirm the search connection

KramKit Search Studio uses the product index and client already configured for Magento. It adds search fields to that index during catalog search reindexing. Keep Magento's normal engine, host, port, authentication and index prefix settings. Allow enough disk space for Magento to create a new index before switching its alias.

Upgrading to 1.2 adds daily AI usage and optional session counters. Deploy the full module, run the schema upgrade, regenerate interceptors and static assets, then rebuild the full-text index. The new product dictionary field needs a fresh mapping even when earlier releases already display results. Cloud generation, scheduled imports and session counters start disabled.

For a manual installation, place the contents of the ZIP in `app/code/KramKit/ElasticSearch`. Check that `app/code/KramKit/ElasticSearch/registration.php` exists. Use the PHP version required by the Magento release and install the dependencies listed in `composer.json`. Run the following in a staging environment under the Magento filesystem owner. Follow the normal deployment workflow for production.

```sh
php bin/magento module:enable KramKit_ElasticSearch
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento indexer:reindex catalogsearch_fulltext
php bin/magento indexer:status catalogsearch_fulltext
php bin/magento cache:clean config layout block_html full_page
php bin/magento setup:db:status
php bin/magento kramkit:search:health
```

Deploy the search scripts and their integrity records together for each active theme and locale. On Magento 2.4.9 stores with a file-based `sri-hashes.json`, run this read-only check from the Magento root after static content deployment. Adjust the script path for Composer installations.

```sh
php app/code/KramKit/ElasticSearch/Test/Integration/StaticIntegrity.test Magento/luma en_US
```

If the check fails, rebuild the affected static assets and manifest from the trusted release. Refresh cached pages and CDN assets together. Test keyboard suggestions on a category page and check that checkout loads the script without integrity errors. Keep integrity enforcement enabled.

Check the text printed by the indexer and verify **Ready**. A working old alias can still return products after a failed reindex. Compact SKU matching and indexed sales or freshness signals require the new fields. Check one recently added product in every store view.

| Where | Purpose |
| --- | --- |
| Stores → Configuration → Catalog → KramKit Search Studio | Choose store defaults and display options |
| Marketing → SEO & Search → KramKit Search Studio | Test searches, compare drafts and manage rules |
| Marketing → SEO & Search → Search Insights | Review searches, missed demand and clicked products |
| System → Permissions → User Roles | Grant settings, merchandising and report access separately |

Store views inherit website and default configuration until you override individual fields. Admin role permissions are separate for managing rules, viewing reports and configuring the module. Avoid granting analytics access to users who do not need search text.

## 2. Tune search quality

Run **Live query test** in the intended store. The panel shows the effective text, total hits, matched rule names, corrections, campaign messages, destination and the top twelve SKUs. The test does not write shopper analytics or change a shopper's session. It evaluates a store view in the admin or CLI context. Confirm customer-group pricing and restricted catalogs in a real storefront session.

| Setting | Practical use |
| --- | --- |
| Balanced | Require all words in short searches and allow a small number of missing words in longer searches |
| Precise | Require every analyzed word in text matches |
| Broad | Let one matching term qualify a product |
| Phrase | Preserve word order and disable approximate completion |
| Spelling tolerance | Use bounded fuzzy product-name matches for words of at least four characters |
| Partial words | Enable phrase completion and compact SKU prefixes |
| Match inside compact SKUs | Allow code fragments of at least four characters. Check cluster cost before enabling |
| Prefer in-stock products | Reduce out-of-stock relevance when Magento indexes the inventory flag |
| New product boost | Promote items created in the past 30 days |
| Bestseller boost | Use 30 days of Magento daily bestseller aggregates captured at indexing |

A name such as `Harbor Trail Pack` should be easy to find using `harbor tra`. Double quotes request an ordered phrase. Compare `"trail pack"` with `pack trail`. Use one test per product family to check the trade-off between precision and coverage.

### Field weights

Open **Field Weights** and select a searchable catalog attribute. Choose a weight from 1 to 50 and a matching method. Select **Add field** or **Update field** to change the list. **Remove** deletes the selected entry from the list. Select **Save Config** to apply the entire configuration. When a store inherits its values, clear the inheritance checkbox before editing.

The picker lists visible, searchable text and option attributes along with any fields already in the list. Check the actual index mapping before choosing an option label or exact match. For a custom indexed text field, edit the list directly. Each line contains a field, weight and mode. Correct any highlighted line numbers or duplicate entries before using the picker. The first 16 distinct valid fields are used.

```text
name:8:prefix
sku:10:phrase
short_description:2:match
manufacturer_value:4:match
```

`match` compares analyzed words, `phrase` preserves order, `prefix` completes the final word and `exact` uses the field's keyword subfield. Exact comparisons require an indexed keyword subfield with compatible casing. Use the store's actual text mapping. Many select attributes expose readable labels under a field ending in `_value`. Avoid numeric attribute IDs as text targets. Only configure fields appropriate for public product discovery.

The native combined search field remains a source of matches. Removing a line removes its extra matching clause. To change the native index's searchable attributes, adjust the product attribute settings and reindex. The store's analyzer handles stemming and native synonym dictionaries.

More matching modes are available in the picker. `all` requires all analyzed words in that field and `any` permits a single word. `fuzzy` applies the store spelling threshold to that field. `suffix` and `contains` match individual indexed terms of at least four letters or digits. They use wildcard queries and can be costly. The field’s `prefix` option follows the global partial word position. It completes the final word by default. Approximate matching is disabled for quoted input. These controls affect additional scoring clauses. The native combined field can still include other matches.

### SKUs, inventory and promotions

An exact code receives a strong relevance score. A compact key also matches letters and numbers with punctuation or spaces removed. For example, `HK-42/B` can be found with `hk42b`. Two product codes can share that compact form, so test the full code as well.

Stock preference, freshness and bestseller boosts affect relevance. An explicit shopper sort such as price takes precedence. Out-of-stock visibility remains a Magento decision. If sales ranking is enabled, refresh Magento's bestseller statistics and reindex catalog search to update that signal. A zero boost turns the signal off.

**Find Parents by Child SKU** indexes associated enabled variations for their assigned website. An exact or compact variation code can bring the visible configurable product to the top without linking to a hidden variation. Availability of a specific option still depends on product configuration and inventory.

**Product Identifiers** accepts comma-separated text attribute codes such as `mpn,gtin,ean,upc`. Use public product data only. Reindex after changes to codes, character transformations, eligible categories, language analysis or sales signals. The extra result sorting switch adds newest and bestseller options to the native result toolbar. Availability requires the inventory search module and an indexed stock flag. Price and other explicit shopper sorts take priority over the default stock preference.

### Category and language analysis

Give category names a weight between 1 and 50 to let them contribute to product discovery. Zero disables the extra clause. The deepest option chooses a leaf from each eligible branch, keeping distinct branches. Skipping anchor names or listing excluded IDs prevents their labels from contributing. Reindex catalog search after changing a category label or its active path.

Character replacements run from left to right with longer matches first. A replacement is not processed a second time. Supply one mapping per line. Both original and normalized product names remain searchable.

```text
æ => ae
œ => oe
& => and
```

The additional name analyzer operates on the supplemental product name field. Use the store analyzer to inherit Magento defaults, a language analyzer for language-specific processing, or the built-in CJK analyzer for character bigrams. The language stop-word switch controls the additional language analyzer. Whitespace mode splits on spaces and applies lowercase and accent folding. Smart Chinese, Kuromoji and Nori require the corresponding search plugin on every node. Confirm plugin availability before switching to them. If a replacement index cannot be created, restore the previous analyzer and rebuild. Keep the existing alias until verification succeeds.

### Product dictionary

Use **Product Dictionary** for public product terms that span languages or writing systems. Enter one phrase per line. To group aliases, enter `travel bag => sac de voyage | 旅行バッグ`. Each group accepts one canonical name and up to eight aliases. Reindex after changes. Whole terms in product names can match an unquoted alias. The remainder of a query must still match. Quoted and phrase-mode queries use ordinary phrase analysis.

### Price phrases

Enable **Understand English Price Phrases** for store views that display catalog prices. The following endings apply a range to the active website and customer-group price field.

| Input | Meaning |
| --- | --- |
| `pack under 40` | Below 40 |
| `pack up to 40` | At most 40 |
| `pack over 30` | Above 30 |
| `pack at least 30` | At least 30 |
| `pack between 30 and 70` | From 30 through 70, inclusive |

Use the current display currency without a currency sign or thousands separator. A decimal point or decimal comma is accepted. The extension converts the range using the store currency rate. The index represents catalog pricing. Checkout tax, shipping, cart discounts and selected product options can change the total. Quoted phrases are kept literal. An incomplete phrase or a reversed range is treated as text. Disable this feature for restricted-price catalogs.

## 3. Manage rules and test changes

Choose **New search rule** and give the rule a name another merchandiser will understand. Select all views or a specific store, the status, match type, phrase and action. Use lower priorities for general campaigns. A rule can match the entire phrase, a prefix, a contained string or any search.

### Compare before saving

Enter a representative test query and store in the editor. Choose **Compare rankings**. The first column shows current results. The second runs the same query with the draft added, or replaces the old version while editing. Products that move into the first twelve or change position are labeled. A disabled draft, a mismatched scope or a schedule outside the current time may produce no change. The comparison does not persist the rule. Use **Save rule** to publish an enabled rule.

To test a future campaign now, compare an enabled draft before entering the future start time. Then restore the intended schedule and verify both UTC timestamps before saving. Always test a second query that should remain unchanged.

| Action | Value and behavior |
| --- | --- |
| Expand with synonyms | Keep the original and add up to eight comma-separated alternatives |
| Match synonyms in both directions | Treat the search phrase and comma-separated alternatives as one group. For example, a match on either `weekender` or `travel bag` can expand to the other |
| Boost a category or option | Use `category_ids=12,23` or `color=4` with actual indexed numeric IDs. An eligible match receives a higher relevance weight |
| Bury a category or option | Apply a reduction for the same kind of condition. Exclusions and pinning are handled separately |
| Rewrite query | Replace the matched text with one phrase in a single pass |
| Ignore word | Use an exact single word. The engine removes it from longer searches |
| Pin products | Enter SKUs in desired order. Pins can introduce relevant campaign products into a search |
| Boost products | Increase relevance for matching SKUs with a weight from 1 to 100 |
| Bury products | Reduce relevance for matches while keeping them available |
| Exclude products | Remove listed SKUs from this search, including pins |
| Redirect | Use a local path such as `sale/summer.html`, without a domain, query string or fragment |
| Show banner | Display a plain-text message in suggestions and on the results page |
| Suggest query | Offer a related phrase. Choose Any search for an initial recommendation |

Use comma-separated SKU lists with up to 40 entries per rule. Rules run in descending priority. At equal priority a store-specific rule precedes a global rule, followed by the lower rule ID. The first matching rewrite, banner and redirect each win. A SKU uses its first matching boost or demotion. Explicit exclusions override all pins. At most 40 distinct pins, 100 SKU weight changes and eight synonym expansions are applied per request.

Use **Case-Sensitive Synonym Rules** and **Case-Sensitive Ignored Words** independently. Enter source text with the intended spelling. Review older entries because earlier versions saved lowercased phrases. Conditions use public indexed numeric fields and support up to 40 values per rule. Up to 24 matched conditions can contribute to one request. They change ranking without granting access to hidden products.

A rewrite does not trigger a new rule evaluation. A contained string may match part of a word. Use exact matching for ambiguous short terms. A phrase containing only ignored words retains its original words. Avoid redirecting to other search routes. A destination must resolve to a page that is public and appropriate for the selected store view.

### Combine product conditions

A boost or demotion can target category IDs, indexed option IDs, creation dates or the recent sales signal. Enter `AND(category_ids=12; OR(color=4; color=7); NOT(kk_search_sales>=40))` to target the two indexed colors within category 12 while excluding products with at least 40 sales. Use your actual catalog IDs and the insert controls in the rule editor. Validate store-specific ordering with **Compare rankings** before saving. Groups accept up to four levels with 24 total conditions and groups. Numeric creation dates use YYYYMMDD.

### Launch checklist

1. Test the phrase with and without the proposed rule.
2. Check both the correct store view and one that should stay unchanged.
3. Check layered navigation, an out-of-stock product and the price sort.
4. Save the rule. Confirm the status and UTC schedule in the list.
5. Search from a fresh storefront session. Disable the rule if the outcome is wrong.

The start time is inclusive. The end time is exclusive. No separate promotion cron job is needed. Search results use the uncached result path while the module is enabled so that schedule changes take effect on the next request. Verify the behavior of any external reverse proxy.

## 4. Work with CSV files

Filter the rules list before exporting. Use the exported header exactly. The import review accepts UTF-8 CSV files up to 512 KiB and 500 rules. The following example creates a disabled rule in all views.

```csv
name,store_id,is_active,priority,match_type,phrase,action,value,weight,starts_at,ends_at
Summer bags,0,0,20,exact,beach bag,synonym,"tote,carryall",10,,
```

A store ID of zero means all store views. Use UTC values in `YYYY-MM-DD HH:MM:SS` format or leave a boundary blank. Upload, review the parsed rows and confirm the import within 15 minutes. Import creates new rows. Repeating an import duplicates its rules. Export is useful for transfer and review. For a database rollback, use the normal backup procedure.

Formula-like cells in exports are prefixed to avoid spreadsheet execution. Preserve the UTF-8 encoding and leading apostrophes if editing a round-trip file. Keep SKU columns as text to preserve leading zeroes.

## 5. Design the instant-search panel

The header keeps a native search form and uses external JavaScript for the panel. Standard Luma and Hyvä layouts use the named blocks `top.search` and `header-search`. Themes that replace those blocks may require a layout integration. Avoid loading two instant-search widgets on one input.

Set a useful field hint, a minimum length from 1 to 10, a typing delay from 80 to 1000 milliseconds and a result limit from 1 to 16. The panel displays the full product count even when only the first few products are shown. Set the minimum length in line with Magento's Catalog Search setting. The standard Magento form still enforces the native minimum.

- Use the arrow keys to select a suggestion. Enter opens it. Escape closes the panel. Submit the form with no selection to see all results.
- The panel cancels stale requests. Shoppers can still submit a search if suggestions fail.
- Quick add sends a standard Magento POST with the current form key for eligible salable simple products. Products that require options link to their detail pages. No checkout or order submission is automated.
- Toggle prices, ratings and short descriptions to fit the catalog. Check price restrictions and customer-group pricing before launch. The module suppresses prices when the product has an explicit hidden-price flag or MSRP applies.
- Search history is optional. When the store enables it, the shopper can opt in, remove individual entries, clear the list or turn the setting off. Up to five recent terms are stored per store view in that browser.

### Search widgets and wish lists

Use **Content → Widgets → KramKit Search** to place a search box outside the header. Each placement has independent form and panel IDs. Placed widgets leave global keyboard shortcuts to the header. Without autocomplete, the widget submits a regular search form.

On Adobe Commerce, enable native multiple wish lists along with the two wish list options in Search Studio. The panel loads a signed-in shopper's choices only after they select the action. With fewer than two lists, the normal Magento add flow applies. The choice uses the active account and current website.

### Arrange the panel

Choose **Responsive**, **Compact list**, **Wide panel** or **Full screen**, then check both a narrow phone and a desktop. Input and panel width presets adapt to the viewport. Configure the accent color, submit button, stock and SKU labels, result count, hover selection and initial focus. Match the maximum query length to the native configuration. An optional first-click view shows recommendations before typing. Turning off promotions in autocomplete keeps exclusions in force.

Set **Section Order** to a comma-separated list. Eligible unlisted groups follow. Use **Section Titles** to replace headings, one mapping per line.

```text
products=Matching products
categories=Collections
stores=Also available from
faq=Help and sizing
```

**Recently viewed** is a separate device preference. It records up to five product IDs per store only after opt-in. The server checks availability before returning a product card. **Account History** is a separate choice for signed-in shoppers. It records product references for views and recognized exact product searches. Lists are scoped to a customer and store, with a five-entry limit per kind. Unrestricted typed phrases are never saved in this account table. Use the panel to clear entries or turn syncing off. The cron job expires individual entries after the configured 1–365 days while retaining the choice to participate. Deleting the account or store removes the corresponding history. Keep Magento sessions and form keys functional. A native wishlist action needs an active wishlist module and the appropriate shopper session.

### Content search and recovery

Set category and CMS result limits independently from zero to eight. Category suggestions are restricted to active menu paths below the store root. CMS search uses only active store pages whose identifiers the merchant explicitly selects. Add identifiers such as `shipping, returns, size-guide`, then test each in a logged-out session. Enabling body matching also searches stored CMS content, including markup. The response exposes only the page title and URL.

Add merchant recommendations under **Suggested Searches** or through suggestion rules. These entries are curated, so other shoppers' raw search terms never appear automatically. Enter a short list of recovery SKUs for searches that return zero results. Salable, search-visible alternatives are shown separately on the results page and excluded SKUs are respected. They do not inflate the actual result count.

### Brands, content sources and other stores

Set **Brand Attribute** to an indexed dropdown code such as `manufacturer` and set **Brand Matches** above zero. Open `/kksearch/brands/index/` to test the alphabetic list, featured option IDs and individual product links. The directory uses eligible store products and store labels. An empty dropdown or a text attribute cannot supply brand options. Each individual page displays up to 24 product cards with native Magento images and prices.

Use **Brand Logos and Descriptions** for optional labels and store media. Enter one line such as `17 | brands/summit.webp | Equipment for long walks`. Choose an existing option ID and an existing image relative to the Magento media directory. Use PNG, JPEG, WebP or AVIF. Leave the image field blank for text only. Featured options appear in a horizontally scrollable row. Verify the product image, regular price and sale price on a brand page after deployment.

Use **Additional Public Content** for store-controlled articles, landing pages, frequently asked questions and locations. Use a public path that already works in that store. This directory contains search links and does not create pages. Up to 500 entries are considered. Every query word must occur in the title, keywords or description.

```text
faq | Choosing a size | help/sizes | boot width | Compare sizes before ordering
blog | Packing for a hike | journal/packing | trail backpack | A one-day checklist
landing | Travel collection | travel | bags luggage | Packs for short trips
locations | Riverside shop | stores/riverside | pickup hours | Check opening times
```

For automatic results from other KramKit modules, enable **Search KramKit Blog** or fill in **KramKit SEO Suite FAQ Pages**. Both sources start off and require their respective modules. Blog results include only live, indexable articles offered to all customer groups in the current store. The FAQ setting accepts up to four approved CMS identifiers. Excluded and inactive pages are skipped. The module matches published questions and their answer previews, then links to the original page. These sources run from two characters onward and share the per-section limit with manually entered links. Curated entries have priority. Test high-traffic stores before enabling extra sources.

**Other Public Store Views** accepts up to three store codes. The panel links to up to four products per selected view, without displaying the other store’s prices. Verify destinations, store privacy and currency behavior before enabling cross-store discovery. Use public store views only. Each additional store adds search work. The approved store links may cross domains. External destinations are not accepted in search rules or the public content directory.

With **Search Within Results**, a shopper can narrow a phrase while retaining scalar filters. Clearing a refinement keeps the original query. Content groups show the number of visible links. For missing matches, an optional public CMS block appears alongside the recovery links. A short route such as `discover` produces links like `/discover/trail` for ordinary text. Choose a free path segment. Native URLs remain available for codes and punctuation. Optional single-result navigation is limited to unfiltered searches. Missing-page recovery only considers readable HTML filenames.

### Import links and ratings

Use a UTF-8 JSON or CSV export for each store. Content types include articles, FAQs, location pages, brands and landing pages. Review scores use the exact SKU, a whole percentage and optional attribution. Check the sample layout in `docs/Integrations.md` before using **Include Imported Public Links** or imported review summaries.

```sh
php bin/magento kramkit:search:import default /path/to/approved.json
php bin/magento kramkit:search:import default /path/to/approved.json --apply
```

Each publication replaces that store's full snapshot. For hourly refreshes, choose the format in **Refresh Public Feed** and deliver a complete file such as `var/kramkit_search_inbox/store-1.json` by atomic rename. A missing or invalid file leaves the previous snapshot available. Use a private shared directory for multiple application nodes.

## 6. Review search demand

**Collect Daily Search Counts** is off by default. Review privacy, consent and retention requirements before turning it on. The module records a store, UTC day, normalized spacing, query text, surface and aggregate counters. Product clicks have a separate daily total. A short-lived random identifier prevents a click token from being counted twice. The aggregate tables exclude IP addresses and customer IDs. Magento's own search-term log and external request logs are separate.

The collector skips obvious email addresses, long numeric sequences and overlong phrases. Other personal information may still appear in free text. Restrict access to reports and downloaded CSV files. Configure 1 to 365 days of retention. Magento cron removes expired records daily and prunes consumed click tokens.

The dashboard separates submitted searches from autocomplete responses. Autocomplete click-through rate is the percentage of recorded suggestion responses with an accepted interaction. Opening a product, following a category or page, choosing a suggested query, using quick add or following all results can count as one interaction. It does not measure sales or unique visitors.

Filter by store and date. The totals cover all eligible records. The phrase table shows the top 100 grouped rows by volume. The daily trend covers up to the last seven days of the selected interval. Select a phrase with misses to open a rule editor, test a synonym or replacement, and compare the result before saving. Clicked product SKUs lead to the corresponding admin product record. Daily CSV export includes the entire selected interval.

The report also compares an equal-length preceding period. Review changes in missed demand before creating a promotion. Popular suggestions require a merchant-approved list, enabled aggregate collection and a minimum number of successful submissions in the last 30 days. An empty query returns popular terms. A typed query limits the suggestions to related approved phrases. The minimum cannot be lower than three. This is a word-overlap ranking and does not reconstruct shopper journeys.

**Requests per Client Window** uses a short-lived hashed cache key derived from store, peer address and a fixed time interval. A zero limit disables counting. A reverse proxy can make several visitors share one peer. Check resolved addresses and distributed cache behavior before enabling limits. JSON requests over the limit receive HTTP 429. Invalid controls, braces, pipes, angle brackets and excessively long input are rejected. The GraphQL resolvers surface input errors.

### Measure consented search sessions

**Count Daily Search Sessions** requires aggregate analytics and a first-party consent manager that sets `kk_search_analytics=1` after consent. Remove the cookie on withdrawal. The daily session counter uses a keyed pseudonym of the existing form-key cookie, store and UTC date. It retains daily totals for searches and misses without storing the raw cookie. **Recent search activity** summarizes up to seven days within the selected period. A person visiting from two browsers can count twice. The flag controls these daily session statistics only. Configure the separate collection of aggregate phrases according to the store's privacy requirements.

### Review spelling proposals

```sh
php bin/magento kramkit:search:vocabulary default --days=30 --min=5
php bin/magento kramkit:search:vocabulary default --days=30 --min=5 --apply
```

The command compares recurring unsuccessful submissions with successful spellings in the same store. It examines up to 100 missed phrases and 200 successful phrases. The conservative candidate filter accepts ASCII alphabetic phrases. Publishing creates disabled exact synonym drafts. Review each phrase for privacy and meaning, compare results, and enable only the approved drafts. No online language provider is needed. A second run skips existing exact synonyms.

## 7. Use local and cloud similarity

The optional feed lets a merchant combine lexical matches with product candidates from an existing embedding workflow. No model is downloaded and no customer request is sent to another provider. Generate product and query vectors with the same model, preprocessing and dimension. Store the file outside the public web root. The following deliberately small vectors illustrate the format.

```json
{
  "products": {
    "PACK-01": [1.0, 0.1, 0.0],
    "BOOT-02": [0.2, 0.9, 0.0],
    "MUG-03": [0.0, 0.0, 1.0]
  },
  "queries": {
    "weekend carry": [0.9, 0.2, 0.0],
    "hiking footwear": [0.1, 1.0, 0.0]
  }
}
```

Validate the feed first. Replace the store's shortlist only after reviewing the count.

```sh
php bin/magento kramkit:search:vectors default /private/search/vectors.json --threshold=0.75 --limit=12
php bin/magento kramkit:search:vectors default /private/search/vectors.json --threshold=0.75 --limit=12 --apply
```

Use a readable local JSON file up to 32 MiB. Vectors must have 2 to 4096 finite numeric components and a nonzero length. The command ranks each supplied phrase against the supplied products by cosine similarity. The limit accepts 1 to 32 and the threshold accepts 0.01 to 1. Processing cost grows with the product count, phrase count and dimension. Use a focused feed and measure import memory and runtime before scaling.

Publishing replaces only the selected store view's rows in a transaction. The database stores ranked SKU candidates and scores. Turn on **Blend Offline Similarity Matches** and adjust **Similarity Weight** from 1 to 50. Only normalized phrases present in the feed receive these candidates. Unseen phrases continue through lexical search. Visibility, store, budget filters and exclusions still apply. Disable blending to revert immediately. Keep earlier feeds to restore a previously tested shortlist.

### Build a local catalog model

```sh
php bin/magento kramkit:search:learn default
php bin/magento kramkit:search:learn default --apply
```

The first command reports the eligible catalog size. The second publishes an atomic JSON snapshot in `var/kramkit_search_models` for that store. The snapshot uses up to 5,000 search-visible enabled products ordered by ID and 500 enabled exact store synonym rules. Its size limit is 8 MiB. Keep this directory private and accessible to the application. Refresh snapshots after changing catalog data or rules and distribute them to all application nodes.

Enable **Use Local Catalog Similarity** and choose a threshold and candidate limit. The model uses term frequency, document frequency and word co-occurrence to rank new combinations of known words. A phrase containing only unknown words needs a vocabulary link. There is no neural model or network call. The imported feed takes priority for duplicate product candidates. The combined set is capped at 32 and is still subject to the live catalog filters and exclusions. Turn off local similarity to ignore a snapshot.

### Cloud AI

Start with a store containing only public product information. Check the provider's data terms, key permissions and fees. The dry run counts eligible products without contacting a provider. Set an appropriate input allowance, configure the selected key in **Cloud AI** and enable generation for this store only. The Magento configuration fields store encrypted credentials. Server-side environment variables `OPENAI_API_KEY` and `GEMINI_API_KEY` are optional fallbacks.

```sh
php bin/magento kramkit:search:cloud default
php bin/magento kramkit:search:cloud default --apply
php bin/magento kramkit:search:cloud default --warm="daypack,travel bag" --apply
php bin/magento kramkit:search:cloud default --synonyms="rain shell" --apply
```

Commands with `--apply` can incur charges. The counter measures inputs per UTC day, including failed attempts. Set billing limits with the provider. The catalog publisher uses enabled, search-visible product names and optional short descriptions, with a limit of 25,000 items per store. The snapshot in `var/kramkit_search_cloud` is separate from the native full-text index. Share this private directory between nodes. Unchanged vectors are reused. After a provider change, republish and warm phrases again.

Begin with **Cached phrases only** and **Blend Cloud Matches into Results**. In this mode, ordinary searches do not send typed phrases to the provider. The approved mode can send matching terms from the comma-separated list. Live mode can send query text during typing. Identifier checks cannot catch all personal information. Review consent before enabling live generation.

Use the **Cloud AI** panel in Search Studio to review inputs, prepare phrases and generate disabled synonym drafts. The optional daily job reads only the first 500 approved phrases and handles up to ten per run. It can require searches that returned zero matches. Verify each generated rule against its target catalog before enabling it. For cost controls, model changes, failure handling and recovery, see `docs/Cloud.md`.

## 8. Integrate with a headless storefront

A standalone Web Component is available in `view/frontend/web/js/search-element.js`. Load the script explicitly from the storefront, then insert `<kramkit-search store="default" graphql-url="/graphql"></kramkit-search>`. Override labels with `text-*` attributes. Use a same-origin GraphQL endpoint and a search results URL accepting `q`. Product review scores can include an optional `rating_source` label.

Use the store's `GET /kksearch/suggest/index?q=trail` route for the native panel or the following GraphQL query for a headless client. Select the store with Magento's standard `Store` header. The GraphQL suggestion resolver does not create analytics events.

```graphql
query InstantSearch($term: String!) {
  kramkitSearch(query: $term) {
    query
    total
    correction
    banner
    redirect
    results_url
    products { id sku name url image price salable rating description }
    categories { name url }
    pages { name url }
    sections { key title links { name url image description } products { id sku name price } }
    suggestions { name url }
  }
}
```

The query accepts up to 128 characters or the configured shorter maximum. An empty string requests curated recommendations. Price is a formatted display string and rating is a percentage. Use Magento's product APIs for structured pricing and transactional logic. Treat returned labels as text and validate navigation URLs. The ordinary Magento `products(search: ...)` query also receives relevance enrichment through the shared search mapper when the platform uses that request path.

The native JSON endpoint can return a single-use token when analytics is enabled. Record one interaction by posting `form_key`, `token`, `type` and `id` to `/kksearch/event/click`. A product click requires an ID in the signed suggestion set. Use zero for category, page, suggestion and results actions. The token belongs to the current store and expires in 15 minutes. Do not cache personalized suggestion responses or include tokens in URLs.

## 9. Automate ranking checks

Use a real SKU from your own staging catalog. Test queries that must return a product and queries where a specific product should rank near the top.

```sh
php bin/magento kramkit:search:check "trail pack" --store=default --min=1
php bin/magento kramkit:search:check "trail pack" --store=default --expect=PACK-01 --top=3
```

The command returns structured JSON with effective text, matched rules, result count and up to twelve products. It exits unsuccessfully if the minimum count or expected rank fails. The accepted top position ranges from 1 to 12. Use exact SKU casing for assertions. Add a few representative phrases to the deployment checks for each store.

## 10. Troubleshoot and roll back

Run `php bin/magento kramkit:search:health` after deployment. It tests the Magento connection, indexer state, analyzer registration, mapped fields and indexed product count for each active store. Add `--store=default` for one view. Read access can succeed even when a disk watermark prevents creation of a new generation. Check free space for both generations and inspect cluster blocks before rebuilding. Recover capacity before retrying. Keep disk safeguards enabled and retain the current alias until its replacement is ready.

For load validation, run the loopback-only harness described in `docs/Benchmark.md` against a disposable store with known expected counts. Compare both correctness and latency during a full reindex.

| Symptom | Check |
| --- | --- |
| Old results appear | Verify index status, available disk space, cluster write blocks and active aliases before reindexing |
| An SKU campaign has no effect | Confirm search visibility, store assignment, spelling, exclusions, UTC status and relevance sorting |
| Suggestions show the wrong total | Check which full-text collection factory the store uses and compare the native search count |
| An attribute gives no boost | Check that the mapped text field exists and is searchable in that store's product index |
| CMS pages are missing | Check the allowed identifiers, activation status, store assignment and page limit |
| The popup is missing | Check the header block name, enabled flags, static assets and custom theme overrides |
| Reports stay empty | Check consent settings, aggregation opt-in, eligible text, store, date window and cron |
| An import is rejected | Check the header, UTF-8 encoding, field lengths, quoting, action and schedule |

For a quick rollback, disable **Enable Search Studio** for the affected store and clean the configuration, layout, block and full-page caches. The native form and unmodified query path return. The module's tables and optional indexed fields remain in place. Before uninstalling, export rules and back up the database according to the site's retention policy. Remove the extension through the site's standard deployment process and rebuild catalog search.

## 11. Compatibility boundaries

The integration uses Magento Open Source, the Magento search adapter and standard Luma and Hyvä header blocks. The verification record describes the exact Elasticsearch and OpenSearch test combinations. The module relies on Magento's shared ElasticAdapter mapper and catalog-search factory. A third-party search adapter that bypasses these classes needs a separate integration. Check engine support for your Magento release and validate managed services, custom headers, private catalogs and B2B permissions on staging.

The optional vector feed uses precomputed phrase coverage. The separate local model can rank new combinations of known catalog words. Neither option sends queries to a hosted language service. The English price parser is opt-in. The reporting feature measures search interactions and does not attribute orders or revenue. These boundaries matter when deciding which features to enable for a specific store.
