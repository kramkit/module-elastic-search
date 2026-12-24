# Headless search element

The optional `search-element.js` defines `<kramkit-search>` when explicitly loaded. It is not loaded automatically on Magento pages. Serve the file from your storefront and load it with a script tag. The storefront must expose the Magento GraphQL endpoint through the same origin. Configure a reverse proxy if Magento is hosted elsewhere.

```html
<script src="/assets/search-element.js" defer></script>
<kramkit-search graphql-url="/graphql" search-url="/search" store="default"
    text-placeholder="Search products" text-submit="Search"
    text-loading="Searching…" text-empty="No suggestions."
    text-error="Suggestions are unavailable."></kramkit-search>
```

The `store` attribute sends Magento's `Store` header. Omit it for the default store. `delay` sets debounce time in milliseconds, bounded to 100–2000 (default 300). The form submits `q` to `search-url` even when JavaScript requests fail. Configure that URL to a search results page in your storefront. All supplied URLs, result links and images must be same-origin HTTP(S). Redirects from GraphQL are rejected. Text attributes provide localized interface strings. Catalog data follows the selected store view. The component uses a shadow root and built-in responsive styling. Arrow keys move between suggestions and Escape closes the panel while keeping the entered phrase. Links and the form also work with normal keyboard navigation.

The component groups products, categories, pages and suggestions, deduplicates links and displays attributed ratings. Override headings via `text-products`, `text-categories`, `text-pages` and `text-suggestions`.

Run the dependency-free registration and URL safety test with `node --test Test/Frontend/element.test.cjs`. Verify the component against your own synthetic catalog and storefront routing before deployment.
