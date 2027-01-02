# Changelog

## 1.2.1-rc.2

The vector import command reads a bounded local file and rejects oversized input before loading the index.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 1.2.1-rc.1 · 2026-12-26

- Avoid a PHP 8.5 deprecation when Magento renders a standalone template block without a layout name. Search autocomplete continues to configure recognized header blocks.
- Added a regression test for the unnamed template path. Use this release candidate to verify the active storefront theme and checkout on staging.

## 1.2.0

- Added optional OpenAI and Gemini integrations for product and query embeddings, cold and cached matching, daily input quotas, transport backoff and manual or scheduled synonym drafts.
- Added store-scoped JSON and CSV feeds for approved links and attributed review summaries, with an optional hourly inbox import.
- Added a product dictionary, nested ranking conditions, daily consented session counts, independent CMS widgets, a headless search component and a multiple wishlist selector for compatible stores.
- Added a read-only index health command and a loopback performance harness. Avoided invalid GraphQL placeholder paths for products without images.
- Upgrade the database, rebuild generated code, refresh storefront and admin assets, then reindex catalog search for the new dictionary field. All outbound AI requests and new schedules are opt-in.

## 1.1.0

- Indexed child product codes, public identifier attributes, selected category names and normalized text. Added selectable language analysis and a numeric tie-breaker for Elasticsearch 8.
- Added per-field matching choices, reciprocal synonym groups, case preferences, character mappings and category or attribute-option boosts and demotions.
- Added in-result refinement, native sort controls, short routes, missing-page recovery, single-result navigation and CMS content for empty results.
- Added a searchable brand directory with store-specific logos and product cards, cross-store discovery and additional public content sections. Optional integrations search published KramKit Blog articles and KramKit SEO Suite page FAQs.
- Added layout and width choices, first-click product shelves, wishlist support, consent-based device history and a separate customer history table for expiring product references.
- Added request limits, approved popularity lists, period comparisons, offline spelling proposals and the local catalog context model.
- Extended GraphQL sections and expanded the runtime checks for both search engines and both storefront themes.

## 1.0.0

- Added text ranking with field weights, SKU normalization, spelling tolerance, word policies, budget phrases and optional business signals.
- Added a catalog attribute picker for editing weights and matching modes alongside custom index fields.
- Added store-scoped, scheduled rules, draft ranking comparisons, filtered exports and reviewed CSV imports.
- Added keyboard-accessible instant search, store content matches and zero-result alternatives for Luma and Hyvä headers.
- Added aggregate opt-in reporting, one-use click tokens, daily retention and daily CSV export.
- Added a GraphQL query, an offline similarity feed and command-line relevance checks.
