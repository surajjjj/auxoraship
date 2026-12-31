# Stores and couriers

## What works today

| Connector | State | What you need |
|---|---|---|
| Shopify | built from the official document | app from the Shopify Dev Dashboard, installed on your store |
| WooCommerce | built from the official document | REST API key with Read/Write |
| Delhivery | built from the official document | API token and the pickup name from Delhivery |
| Shadowfax | built from the official document | API token |
| Amazon Shipping | built from the official document | SP-API app and refresh token |
| Ekart | written, but switched off | official document from Ekart; then compare and set `EKART_ENABLED=true` |
| DTDC, XpressBees | not built | official API document; they give it only to customers |
| Own website (Laravel and others) | works | our API, or the integration builder |
| Test courier | works | nothing; books only TEST numbers |

"Built" means that the code follows the document and passes tests with recorded answers. **No real account has been used yet.** The first test with your key can show small differences. In the panel, "What it can do" lists each function with its source.

## First real courier account

1. Integrations, Add new, Connect. The login is tested at once, without a booking.
2. Set up the webhook as shown in the connection. Without it, tracking is asked every few minutes.
3. Warehouse, Register with a courier. If the courier knows the place already, write its name exactly.
4. Compare couriers: check the price of one parcel against the courier's own panel. A courier without a price API needs your contract as a rate card.
5. Book one real parcel, print the label, scan it with a phone, then cancel it. Check in the courier's panel that both arrived.

## Integration builder

For any store or courier with a JSON API. You describe the calls; nothing you write runs as code.

- `operations`: each step has `method`, `path`, `query`, `body`, `success`, `response`, `list`, `status_map`. `{{to.postal_code}}` is replaced by the value; `{{cod_minor|rupees}}` changes it first.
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
