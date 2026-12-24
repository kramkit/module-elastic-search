# Product conditions for ranking rules

In Search Studio, choose **Boost a category or option** or **Bury a category or option**. Enter a product condition in **Action value**. Use **Compare rankings** with a storefront query and store view to review the resulting ranking before saving.

| Action value | Products whose score changes |
| --- | --- |
| `category_ids=12,23` | Belong to category 12 or 23 |
| `color=4` | Have the indexed color option with ID 4 |
| `AND(category_ids=12; color=4)` | Belong to category 12 and have color option 4 |
| `OR(category_ids=12; category_ids=23)` | Belong to either category |
| `AND(category_ids=12; NOT(color=4))` | Belong to category 12 and do not have color option 4, including products without a color value |
| `AND(OR(category_ids=12; category_ids=23); kk_search_sales>=10)` | Belong to either category and have at least 10 units in the indexed sales signal |
| `kk_search_created>=20260101` | Have a product creation date from January 1, 2026 onward |

Use the actual category IDs and product attribute codes and IDs from the catalog. For product attributes, enable search or filtering so the field is available in the active search index. Reindex after changing how an attribute is indexed. The editor can insert examples into the selected text or at the cursor. The same expressions work in the CSV `value` column. Quote CSV values containing commas.

Separate conditions in a group with semicolons. `AND` and `OR` require at least two conditions. `NOT` takes one condition or group. Whitespace between tokens and lowercase group names are allowed. A list of IDs separated by commas matches any listed value.

The comparison operators `<`, `<=`, `>` and `>=` accept one integer. Use them with `kk_search_sales` (indexed units ordered over the latest 30 days for the store view) and `kk_search_created` (a calendar date in `YYYYMMDD` format). To set both bounds, put two comparisons in an `AND` group.

Enable bestseller weighting or the KramKit sort options and reindex before using sales thresholds. When both settings are off, the indexed sales count is zero.

An expression allows up to 2,048 characters, four levels of groups, 24 combined conditions and groups, and 40 integer values in one list. Up to 24 rules with valid product conditions can affect a query. Product conditions adjust relevance scores within the eligible search results. The storefront's explicit sorting and Magento catalog restrictions still apply.
