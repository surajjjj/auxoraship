# API and webhooks

Address: `https://your-domain/v1`. All calls and fields: [openapi.yaml](openapi.yaml). Examples: [examples/](examples).

## Key

Panel, Settings, API keys. Send it as `Authorization: Bearer ax_…`. A **test** key (`ax_test_…`) reaches only orders and shipments made with test keys and only the test courier. Give each key only the permissions it needs.

## Rules

- **Every POST needs `Idempotency-Key`**, a new value for each action. If a call times out, send it again with the same value: you get the first answer, and nothing happens twice.
- Money is in paise: ₹499.50 is `49950`. Weight in grams, size in millimetres, time in UTC (`2027-01-02T10:00:00Z`).
- Lists: `limit`, `cursor`, `sort`. Go on with `page.next_cursor` while `page.has_more` is true.
- Errors have `code`, `detail`, `errors[].field` and `request_id`. Decide by `code`, show `detail`.
- `429` means wait `Retry-After` seconds.

## Ship an order

1. `POST /orders` with the address and items. For more than one source, add `sales_channel_id`; the panel shows the sources under Integrations, Order sources.
2. `GET /warehouses` once, to know the ID of your warehouse.
3. `POST /rates/compare` gives a price for each courier and `suggestion`.
4. `POST /shipments` with `order_id`, `warehouse_id`, `packages` and `rate_quote_id`. The answer is `202`: the courier is being asked.
5. Wait for the webhook `shipment.booked`, or read `GET /shipments/{id}` until `status` is no longer `booking`.
   - `booked`: `awb_numbers` is filled.
   - `booking_failed`: `booking_error` says why.
   - `booking_unknown`: the courier gave no clear answer. **Do not book again.** Auxoraship checks it.
6. `POST /labels` gives a PDF for up to 500 shipments.

## Parcels to other countries

Use the two-letter country in `shipping_address.country`, such as `US`. Payment must be `prepaid`. Each product needs `hsn_code`, `origin_country` and `customs_description`, and the company needs its IEC under Settings, Company. If something is missing, `POST /shipments` answers `409` with the code `customs_incomplete` and says what. The customs papers are in `GET /shipments/{id}/documents` with the type `customs`.

## Business buyers

Send `buyer_gstin` with the order. The invoice then shows it. If an e-invoice service is connected, the invoice also gets its IRN and QR code.

## Your app for other companies (OAuth 2)

For software that other companies on this server connect to. For your own company a key is enough.

1. Settings, Connected apps, New app for others. Keep the client secret; it is shown once.
2. Send the user to `https://your-domain/oauth/authorize` with `response_type=code`, `client_id`, `redirect_uri`, `scope` (separated by spaces), `state`, `code_challenge` and `code_challenge_method=S256`.
3. The user sees what the app asks for and allows it. Your address gets `code` and `state`. The code lives for 5 minutes and works once.
4. `POST https://your-domain/oauth/token` as a form with `grant_type=authorization_code`, `code`, `redirect_uri` and `code_verifier`, and the client ID and secret as Basic login.
5. Use `access_token` like a key. It lives for one hour. Renew it with `grant_type=refresh_token`. **Each refresh token works once; save the new one every time.**
6. `POST /oauth/revoke` with `token` ends the access. The company can also end it under Connected apps.

## Webhooks

Panel, Webhooks, New webhook. Each message is a POST:

```json
{"id": "…", "type": "tracking.delivered", "version": 1, "occurred_at": "2027-01-02T10:00:00Z", "tenant_id": "…", "aggregate": {"type": "shipments", "id": "…"}, "sequence": 7, "data": {}}
```

- Check the signature before you use it. It follows [Standard Webhooks](https://www.standardwebhooks.com): `webhook-signature` has `v1,` and base64 of HMAC-SHA256 over `id.timestamp.body`, with the base64 part of your `whsec_…` as the key. Refuse a timestamp older than 5 minutes.
- Answer 2xx within 10 seconds and do the work later. Otherwise the message comes again, with longer and longer pauses.
- The same message can come twice, and messages can come in the wrong order. Remember `id`, and compare `sequence` for one shipment.

## Test

With a test key, book with the test courier. In the panel, the shipment has "Test scan" to send any status through your webhooks.
