# Stores and couriers

## What works today

**Couriers in India**

| Connector | State | What you need |
|---|---|---|
| Delhivery | built | API token and the pickup name from Delhivery |
| Shadowfax | built, one box for each shipment | API token |
| Amazon Shipping | built; Amazon books [one box at a time](https://developer-docs.shipping.amazon.com/apis/docs/frequently-asked-questions) and documents no pickup from a buyer | SP-API app and refresh token |
| Ekart | built, one box for each shipment | client ID, API user and password from Ekart Elite |
| DTDC, XpressBees | waiting | their API document, which only customers get. |
| Blue Dart | waiting | the public document lacks the answers, the login and COD. |
| India Post | waiting | a contract, a registered IP address and the current document from the post office |
| Ecom Express | not needed | belongs to Delhivery since 2025 |
| Test courier | works | nothing; books only TEST numbers |

**Couriers to other countries**

| Connector | What you need | Limits |
|---|---|---|
| FedEx | API key, secret, account number | one box for each shipment |
| DHL Express | MyDHL API key and secret, account number | one box; no cancellation by API |
| Aramex | user, password, account number, PIN, entity | one box; prices from your rate card (zone INT); no cancellation by API; only clear tracking updates change the status |

**Stores**

| Connector | What you need |
|---|---|
| Shopify | app from the Shopify Dev Dashboard, installed on your store |
| WooCommerce | REST API key with Read/Write |
| Magento | integration access token with Sales |
| BigCommerce | store-level API account with Orders: modify |
| PrestaShop | webservice key, version 8 or 9 |
| OpenCart | version 4.1 or later and our extension from `/downloads/auxoraship.ocmod.zip`; tried on a real OpenCart 4.1.0.4 |
| Wix | API key with Manage Orders, and the site ID |
| Amazon marketplace | SP-API app authorised for the seller account; only orders you ship yourself |
| Flipkart | self-access application; only Self Ship |
| Meesho | no public API. Import the order file |
| Own website | our API, or the integration builder |

**Services**

| Connector | What it does | What you need |
|---|---|---|
| MSG91 | SMS to buyers | sender ID and texts approved under DLT |
| WhatsApp Cloud API | WhatsApp to buyers | number, permanent token, texts approved by Meta |
| ClearTax | e-invoice number (IRN) and QR code | API address and token from ClearTax |
| SFTP folder | reads order, product and stock files every 5 minutes | server, user, key or password |

"Built" means that the code follows the official document and passes tests with recorded answers. **No real account has been used yet.** The first test with your key can show small differences. In the panel, "What it can do" lists each function with its source.

## One click or one key

| How | Which | What Auxoraship needs first |
|---|---|---|
| One click, ready | WooCommerce | a public https address |
| One click, after our app is registered | Shopify, Amazon marketplace, Amazon Shipping, Flipkart, Wix, BigCommerce | one app at each provider, entered once under Platform, One-click setup |
| Key pasted once, checked at once | Delhivery, Shadowfax, Ekart, FedEx, DHL, Aramex, Magento, PrestaShop, OpenCart, MSG91, WhatsApp, ClearTax, SFTP, email | nothing |
| Not possible yet | DTDC, XpressBees, Blue Dart, India Post, Meesho | see the table above |

The code is in `OneClick.php` (the sign-in) and `PlatformApps.php` (our apps, encrypted). Rules it keeps:

- An attempt belongs to one person in one company, works once and ends after 15 minutes.
- Answers of Shopify and Wix must carry a right signature. BigCommerce sends no attempt number, so its answer only counts for a person who started one.
- A connection is active only after a real test call. The same store connected again renews the login and makes no second account.
- Shopify and Flipkart replace the refresh token each time. A lock makes sure that only one process renews it.
- WhatsApp has a sign-in of its own (Embedded Signup), but only for companies that Meta approved as tech provider. It is not built.
- The sign-in addresses come from the official documents. No real app was used yet, so try each one once with your own store.

## First real courier account

1. Settings, API and connections, Connect. The login is tested at once, without a booking.
2. Set up the webhook as shown in the connection. Without it, tracking is asked every few minutes.
3. Warehouse, Register with a courier. If the courier knows the place already, write its name exactly.
4. Compare couriers: check the price of one parcel against the courier's own panel. A courier without a price API needs your contract as a rate card.
5. Book one real parcel, print the label, scan it with a phone, then cancel it. Check in the courier's panel that both arrived.

## Integration builder

For any store or courier with a JSON API. You describe the calls; nothing you write runs as code.

- `operations`: each step has `method`, `path`, `query`, `body`, `success`, `response`, `list`, `status_map`. `{{to.postal_code}}` is replaced by the value; `{{cod_minor|rupees}}` changes it first.
- **GraphQL:** give the step `graphql` (the query text) and `variables` (filled like a body) in place of `method` and `body`: `{"path": "/graphql", "graphql": "mutation Book($pin: String!) { book(pin: $pin) { awb } }", "variables": {"pin": "{{to.postal_code}}"}, "response": {"awb": "data.book.awb"}}`. Any `errors` in the answer means the call failed. When a booking answers with both `data` and `errors`, the shipment waits for a person to check it.
- Courier steps: `check rates book book_return label cancel track ndr_…`. Store steps: `check orders order fulfil`.
- `mapping` says where each order field is: `"total_minor": {"path": "total", "transform": ["minor"]}`.
- `book` must name where the AWB is. Without an AWB in the answer the booking has failed.
- "Try" runs a sample answer through your description. Nothing is sent.

Our statuses: `info pickup_scheduled picked_up in_transit out_for_delivery ndr delivered rto_initiated rto_in_transit rto_delivered lost damaged cancelled`.

## Write a connector in PHP

1. Extend `CourierAdapter` or `ChannelAdapter` in `app/Modules/Connectors/Couriers` or `Channels`. `Delhivery.php` is a good example. Methods you leave out answer "not available".
2. Send every call through `$this->http`. It hides secrets, keeps the proof and limits the speed.
3. Return `Result::ok`, `Result::refused` (the courier said no) or `Result::unknown` (time-out, 5xx, unreadable answer). **`unknown` after a booking call is important: it stops a second booking.**
4. Add the class to `Registry`, and its functions with their source to `Catalogue`. The database refuses "supported" without a source address.
5. Write a test like `tests/Feature/DelhiveryTest.php` with recorded answers.
6. Run `php artisan auxoraship:setup`.

## A shop of your own that ships its orders itself

A shop can offer its orders in our own field names from one small file. Auxoraship reads it every 5 minutes; the shop is never called during a checkout.

- `GET <file>?since=<time>&page=<n>` with the header `X-Api-Key` answers `{"orders": [...]}` with the fields of `POST /v1/orders`, and `?what=products` answers `{"products": [{"sku", "name", "weight_g"}]}`.
- While the shop ships an order itself it sends `store_shipment` (`state`, `by`, `courier`, `awb`, `url`, `note`). The order then shows with its status, and no courier can be booked for it here. When it sends `null`, the order becomes a normal one. The shop must stop its own courier for that order first.
- Assigning a courier here can take an order over. Auxoraship then asks `POST <file>?what=take` with `{"id"}`. The shop answers `{"taken": true}` only when the order has not gone to its own courier and never will; anything else, also no answer, means that nothing is booked. Later `?what=courier` brings `{"id", "awb", "courier", "url"}` and is answered with `{"saved": true}`. The shop is only asked when a live courier account is connected here.
- `tools/own-store/skyeat-auxoraship.php` does this for the Skyeat store. Before it hands anything over, `ship_order` in the store's `app/shop.php` must leave marked orders alone: add `|| $o['ship_status'] === 'Auxoraship'` to its first check. Until then the file refuses. While the store sends every new order to Shipway by itself, most orders are gone within minutes, so switch that off when a direct courier is ready. The store's own status (shipped, delivered) is not changed from here.
- Run the connect command again to change the key or after an update of these steps.
- Connect: `echo "$KEY" | docker compose --env-file .env --env-file .env.db run --rm -T migrate php artisan auxoraship:own-store "Company" "Shop name" https://shop.example/file.php --since=2026-12-01`
