# Cloud AI for Search Studio

Cloud AI is off by default. Local search, imported similarity feeds and local training work without an external account. Review catalog permissions, provider terms, fees and data processing before enabling this feature. Use one test store with public product text first.

## Set up one store

1. Open **Stores → Configuration → Catalog → KramKit Search Studio → Cloud AI** at the store view scope. Choose OpenAI or Google Gemini and configure the corresponding API key. The admin field uses Magento encrypted storage. The server environment variables `OPENAI_API_KEY` and `GEMINI_API_KEY` are fallbacks. Supply them only to processes that need to contact the provider. Keep secrets out of command arguments, release files and frontend configuration.
2. Select a daily input limit. One product, query or synonym request counts as one input. Each product in a batch counts separately. Failed provider attempts count too. The default is 1,000 per store view per UTC day. Zero blocks new calls. Configure billing limits with the provider separately because token prices vary. Search Studio keeps daily totals for approximately 31 days.
3. Review the dry run below. It reads product names and optionally short descriptions from the selected store view. Product status, search visibility and store assignment determine inclusion. Do not enable catalog publication for names or descriptions that a provider must not receive. This selection runs without a shopper's customer group. Keep restricted catalogs off unless their text is approved for the selected provider.
4. Enable Cloud AI at that scope and use `--apply` only after approving the count and cost. Publishing uses up to 32 texts per request. A changed product uses a new vector. Unchanged vectors are reused. The optional daily refresh runs through Magento cron at 02:17. The native full-text reindex never waits for a provider.
5. Warm representative public phrases. Choose **Cached phrases only**, enable **Blend Cloud Matches into Results**, then verify a typical query, an invalid query, a category filter and a price constraint. Keep Magento cron running for scheduled work.

```sh
php bin/magento kramkit:search:cloud default
php bin/magento kramkit:search:cloud default --apply
php bin/magento kramkit:search:cloud default --warm="hiking bag,light jacket" --apply
php bin/magento kramkit:search:check "hiking bag" --store=default --min=1
```

Use the store view code or ID in place of `default`. Run any cloud command without `--apply` to preview the operation without provider calls. The estimate counts eligible inputs rather than tokens. Existing use on the same UTC day reduces the remaining allowance. Review the usage meter in **Marketing → SEO & Search → KramKit Search Studio → Cloud AI**.

## Control what leaves the store

| Mode | On a missing query vector |
| --- | --- |
| Cached phrases only | Continue with local search. Only explicit warming sends a phrase. |
| Generate for approved phrases | Send the normalized search text only if it matches the store's comma-separated list. |
| Generate for eligible live searches | Send eligible effective search text, potentially including text entered while typing. Review your consent and privacy requirements before use. |

A live request may originate from a storefront, GraphQL, another configured store view or an administrative test. The eligibility filter rejects obvious email addresses, long numeric identifiers, URLs and unsupported punctuation. It cannot recognize all personal data. Use cached mode when shopper input must remain local. Opting out of aggregate analytics and disabling live AI are separate controls.

Query vectors use a keyed digest of the phrase, store and embedding model. The default cache lifetime is seven days. Candidate lists also include the publication generation, threshold and candidate limit in their cache keys. Cached results can still be used after switching from live to cached mode. To remove cached query vectors and shortlists for every store, use `php bin/magento kramkit:search:cloud default --clear-cache --apply`. Normal cache eviction can require warming again.

## Make a synonym draft

In Search Studio, users with both management and settings permissions can inspect the selected models, product vector counts, input limits and pending terms. Choose a store and a public catalog phrase, confirm transfer and select **Create synonym draft**. Open the saved rule, check each suggestion against the store language, compare the proposed ranking and enable only the rules that improve results. **Cache phrase for search** uses a published catalog and leaves the rule list unchanged.

```sh
php bin/magento kramkit:search:cloud default --synonyms="daypack,rain shell"
php bin/magento kramkit:search:cloud default --synonyms="daypack,rain shell" --apply
```

The CLI accepts up to 20 synonym terms or 100 phrases to warm per invocation. Automatic drafts are optional and run daily at 03:41. The queue considers the first 500 entries in **Approved Phrases**, checks minimum and maximum lengths and skips existing source phrases. **Require Zero Results** restricts the queue to approved terms with submitted searches and only misses during the last 30 UTC days. It requires enabled aggregate analytics. Only the approved spelling goes to the provider. Each run processes at most ten phrases per store. The queue pauses on provider errors and remembers empty suggestions for up to seven days. No generated draft is activated automatically.

## Model lifecycle and recovery

OpenAI uses `text-embedding-3-small` or `text-embedding-3-large`. Gemini uses `gemini-embedding-2`. Both produce normalized 256-dimensional vectors. The configurable synonym defaults are `gpt-5.4-mini` and `gemini-3.6-flash`. Check availability and structured JSON support in the provider account. A provider or embedding model change requires a new publication and phrase warming. A synonym model change leaves catalog vectors intact.

Search Studio keeps up to 25,000 visible products per store in `var/kramkit_search_cloud/store-ID.jsonl`. Protect this directory from web access. Share it privately across application nodes with matching file permissions and a filesystem supporting atomic rename. Publication writes a complete replacement before switching readers. Use `--rebuild` to estimate regeneration after corruption and `--rebuild --apply` to replace every vector. The operation can incur the full cost again.

A cold shortlist scans the store snapshot locally and applies cosine similarity. Adjust **Minimum Cosine Similarity**, **Maximum AI Candidates** and the general similarity weight against named evaluation queries. Imported, local and cloud candidates share a maximum of 32. Normal catalog visibility, pricing filters and exclusions still apply. The configured timeout bounds the provider request, while local scoring adds processing time. Provider transport or validation failure pauses new calls for one minute per store and provider. Ordinary lexical matches stay available.

For rollback, disable Cloud AI at every relevant scope, stop scheduled generation, clear cached queries and revoke unneeded keys. If retention requires deleting the product snapshot, remove only that store's file after confirming all publishers are idle. Disabled draft rules remain available for manual review.
