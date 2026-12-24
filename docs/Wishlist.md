# Wishlist selection in autocomplete

Enable the Search Studio wishlist action for the store view. To offer a choice of lists, also enable multiple wishlist selection in Search Studio and enable multiple wish lists in the native Adobe Commerce wishlist settings for the same store. Signed-in shoppers with at least two lists can choose where to save a product. For other shoppers, the wishlist action uses Magento's normal default-list and sign-in behavior. [Adobe Commerce wishlist configuration](https://experienceleague.adobe.com/en/docs/commerce-admin/config/customers/wishlist)

The storefront reads choices from the current store's `kksearch/wishlist/lists` route. Send a same-origin POST with the Magento form key and the `X-Requested-With: XMLHttpRequest` header. The private response contains a `lists` array with numeric `id` and text `name` fields for the signed-in customer. An empty array indicates the frontend should use the default flow. Render list names as text.

Submit the chosen list using Magento's `wishlist/index/add` POST. Keep the existing product ID, form key, and return URL parameters. Include the selected ID as the `wishlist_id` form field. Omit that field for the default flow. Magento handles list ownership, product validation, and the wishlist update.

Verify the feature on an Adobe Commerce storefront with a customer who has at least two named wishlists. Add a product to the second list from the popup and confirm it appears there in the shopper's account. Then test a shopper with one list and a signed-out shopper to confirm the normal native flows remain available.
