# Catalog dictionary

Use the store view's **Product Dictionary** to recognize names that the configured search analyzer may split differently across scripts. Enter one term or alias group per line, then run a full catalog search reindex for the change to take effect.

```text
green tea => 緑茶 | 녹차 | 綠茶 | 绿茶
electric kettle => 電気ケトル | 전기 주전자
電気ポット
```

The left side of an alias group is the shared term. Add up to eight equivalent spellings after `=>`, separated by `|`. A line with one term recognizes that term as a unit. Matching is case-insensitive. Chinese, Japanese, and Korean terms can occur inside names without spaces. Terms ending in other scripts use word boundaries, so `tea` does not match inside `teapot`.

For example, the name `有機緑茶セット` can match `green tea`. A shopper who enters `green tea ceramic` also needs an ordinary search match for `ceramic`. Products still need to satisfy the store's native catalog filters. Quoted and phrase-mode queries use the configured analyzer and ordinary phrase matching.

The field accepts up to 128 lines and 16 KB. Each term or alias can contain up to 64 characters and must contain a letter. Use letters and numbers with optional internal spaces, apostrophes, or hyphens. When a later line repeats a phrase from an earlier group, the earlier group takes precedence. The dictionary supplements normal name matching and can be left blank.
