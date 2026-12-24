# Search feed integrations

Import merchant-approved content links and product review summaries from a local UTF-8 JSON or CSV export. Use a separate export for each store view so that text, destinations, and ratings match that storefront.

## Import and enable

Run Magento CLI as the Magento filesystem owner. Ensure storefront PHP can read the owner's private files in Magento's `var` directory. For deployments with multiple storefront nodes, use a shared private `var/kramkit_search_feeds` directory or import the same validated file on each node.

```bash
bin/magento kramkit:search:import default /path/to/search-feed.json
bin/magento kramkit:search:import default /path/to/search-feed.json --apply
```

The first command validates the file and reports row counts. Use the actual store view code or its ID in place of `default`. The second command validates the file again and atomically replaces that store view's entire snapshot. Any invalid row prevents the replacement. Run the command with `--apply` on each refresh so changes and deletions take effect.

Enable content and review imports independently at the target store view using the Search Studio settings or these Magento CLI commands.

```bash
bin/magento config:set --scope=stores --scope-code=default kramkit_search/content/feed 1
bin/magento config:set --scope=stores --scope-code=default kramkit_search/autocomplete/feed_reviews 1
```

To remove all imported data for a store view, apply a JSON file containing `{"links":[],"reviews":[]}`. To remove one group only, apply a replacement file containing the full group you want to keep. Set the corresponding configuration value to `0` to suspend a source temporarily.

## Schedule imports

Scheduled imports are disabled by default. Choose one format for the store view and keep Magento cron running. These commands enable JSON imports for the `default` store view.

```bash
bin/magento store:list
bin/magento config:set --scope=stores --scope-code=default kramkit_search/content/feed_schedule json
```

Use the numeric store ID from `store:list` in the inbox filename. For store ID `2`, deliver a JSON export to `var/kramkit_search_inbox/store-2.json`. To schedule CSV instead, use the configuration value `csv` and deliver `store-2.csv`. The two independent display settings above still control whether storefront search uses the imported links and ratings.

Create the inbox as a private directory owned by the Magento filesystem user. Keep access limited to the Magento cron user and the trusted process that prepares approved exports. Write each complete export to a staging file in the same directory and then rename it over the configured filename. Use a regular directory and file. Symbolic links are rejected.

Cron processes active, Search Studio-enabled store views with a scheduled format. It uses the same validation as the manual import, retains the previous snapshot for a missing or invalid source, and preserves the approved inbox file for the next run. An unchanged snapshot keeps its existing file. Disable scheduling before a manual replacement if you want to prevent cron from importing the previous inbox file again.

## JSON example

```json
{
  "links": [
    {
      "type": "blog",
      "name": "Choosing a trail backpack",
      "path": "guides/trail-backpacks",
      "keywords": "hiking daypack",
      "description": "A guide to fit and capacity."
    }
  ],
  "reviews": [
    {
      "sku": "PACK-001",
      "rating": 84,
      "attribution": "Example Reviews"
    }
  ]
}
```

## CSV example

```csv
type,name,path,keywords,description,sku,rating,attribution
blog,Choosing a trail backpack,guides/trail-backpacks,hiking daypack,A guide to fit and capacity.,,,
review,,,,,PACK-001,84,Example Reviews
```

Include the header row. Use a comma as the delimiter. Quote fields containing a comma, a line break, or a double quote. Use two double quotes to escape a double quote inside a quoted field. Leave fields for the other record type empty.

## Field and size limits

- Each file supports up to 1 MiB, 500 links, and 5,000 review summaries.
- Links require `type`, `name`, and `path`. Use `blog`, `faq`, `landing`, `locations`, or `brands` as the type. Supply a public content path relative to the selected store view, such as `guides/trail-backpacks`. Query strings, fragments, encoded paths, and absolute URLs are rejected. Confirm that destinations and all supplied text are safe for every shopper in that store. The importer validates their format locally and relies on the merchant's approval of the destination.
- Link names support up to 128 characters. Optional `keywords` and `description` support up to 255 and 200 characters. Search matches query words against all three fields. Use each path once per link type.
- Reviews require the exact Magento `sku` of up to 64 characters and an integer `rating` from 0 to 100. A score of 84 corresponds to 4.2 out of 5. Optional `attribution` supports up to 128 characters. Use one review summary per SKU and publish only aggregate scores you have permission to display. Ratings enrich products after Magento determines their search eligibility.
