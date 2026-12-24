# Recent search activity in Search Insights

Recent search activity is an optional report for measuring daily search sessions and interactions from browsers that consent to analytics. Session measurement is off by default. Existing phrase and product analytics remain governed by their own settings.

## Enable collection for a store view

1. Enable Search Studio and Search Analytics for the store view.
2. Configure the merchant's first-party consent manager to set the cookie `kk_search_analytics=1` after the shopper grants analytics consent. Configure the cookie path and domain so the browser sends it with searches for that store view. Clear the cookie when consent is withdrawn.
3. Enable session measurement for the same store view. For example, use the following commands for a store view with the code `default`.

```bash
bin/magento config:set --scope=stores --scope-code=default kramkit_search/analytics/enabled 1
bin/magento config:set --scope=stores --scope-code=default kramkit_search/analytics/sessions 1
```

Search Studio reads the consent cookie from the request and relies on the consent manager to keep its value current. Set `kramkit_search/analytics/sessions` to `0` to stop session collection. Previously collected counters expire according to the existing analytics retention setting. Keep Magento cron running for scheduled cleanup.

## Interpret the report

Open Search Insights and choose a store view and date range. **Recent search activity** shows the last seven UTC days within the selected range that have consented activity. It reports distinct sessions, search interactions, and interactions that returned zero results. Autocomplete requests and submitted searches contribute to the interaction totals. A browser counts once per store view per UTC day while it uses the same Magento form-key cookie. Changing or clearing that cookie can start another counted session. The **All stores** view sums each store view's daily count.

Session rows use a keyed pseudonym derived from the existing Magento cookie, store view ID, and UTC date. The pseudonym changes across store views and days. Each row stores the date, store view ID, pseudonym, and two counters. Raw cookies, IP addresses, customer IDs, phrases, and event timestamps are excluded from session rows. Search Insights presents daily totals and offers no session-level history. The existing phrase report continues to provide query-level aggregates.
