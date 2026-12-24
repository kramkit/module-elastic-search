# Search Studio implementation plan

## Outcome

Make the same store-specific ranking decisions when a shopper types a phrase, submits it, or searches a headless storefront. Keep the existing Magento product index, prices, catalog permissions, visibility, filtering, pagination and explicit sort choices. Give merchants a way to test each change on their own catalog.

## Delivery sequence

1. Extend the full-text product index with normalized and compact SKU keys and business signals. Enrich text requests in the shared adapter. Verify exact codes, partial words, spelling errors, quoted input, weighted fields and scope isolation.
2. Build a rule workspace for vocabulary, exclusions, merchandising, guided destinations and scheduled promotions. Enforce ACL, POST, validation, internal destinations, safe CSV and deterministic conflict handling. Preview matches and results.
3. Build a keyboard-first search panel and results-page recovery paths. Test both header implementations, mobile layouts, stale responses, empty results and the native form fallback.
4. Add aggregate reporting with retention and explicit opt-in, a headless query and a command for regression checks. Support an optional offline similarity feed with no customer traffic to third parties.
5. Check on a local Magento installation with real indexed products. Run focused tests, dependency compilation, endpoint and storefront checks, then document verified behavior, boundaries and installation. Review the distributable archive.

## Release criteria

Search must remain usable with enhancements off. Promotions cannot bypass catalog filters. A broken or unavailable suggestion service must not prevent normal form submission. No customer identifiers may enter reports. The package must contain English product materials and a reproducible installation and verification guide.

## Release 1.2.0

Add opt-in cloud catalog publication and store-scoped phrase caching with local fallback. Support multiple providers, automatic draft preparation from an approved list, public feeds, grouped conditions and a multilingual dictionary. Rebuild both test store aliases, check live traffic during the switch and record repeatable latency and correctness measurements. Validate the CMS and headless workflows and consent controls.

## Release 1.1.0

The search index now includes variation codes, extra identifiers, category terms and language analysis. Merchandising supports option-based signals, vocabulary review and local similarity training. Shoppers can narrow results, browse brands and switch between additional content sources. Optional integrations use unrestricted articles and approved FAQ pages. Account history is separate from aggregate reports.

See the [verification record](Verification.md) for the runtime checks, test catalog, deployment limitations and repeatable commands.

## Store acceptance and subsequent work

1. Rebuild the product index after checking disk headroom, cluster health and alias permissions. Verify each store's key product codes, group prices and catalog access.
2. Benchmark search latency, throughput and peak indexing storage on a representative staging export. Use an anonymized relevance set for the most common searches and the costliest missed terms.
3. Choose native or optional language analyzers using a reviewed catalog vocabulary. Test character mapping, stop words, multiword synonyms and real multilingual names.
4. Review store-specific content eligibility, brand data, headers, keyboard operation and mobile browsers. Confirm retention and shopper consent with the merchant before turning on history or reports.
5. Validate provider billing, access to the chosen models, data eligibility and approved import formats before activating store-specific integrations.
