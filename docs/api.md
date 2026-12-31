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
