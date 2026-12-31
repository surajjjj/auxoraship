# Auxoraship

Shipping platform for Indian sellers: many stores, many couriers, one panel. Many companies can use one server, and no company can see another one.

| Folder | What is in it |
|---|---|
| `backend/` | Laravel API, queue workers, connectors for stores and couriers |
| `web/` | Next.js panel, also for phones |
| `deploy/` | Docker setup for a server, backup and restore |
| `docs/` | Guides, API description, code examples |
| `tools/` | Demo data, speed test, API contract test |

**Start here**

- Put it on a server: [docs/deploy.md](docs/deploy.md)
- Work on the code: [docs/develop.md](docs/develop.md)
- Use the panel (Hindi): [docs/panel-guide-hi.md](docs/panel-guide-hi.md)
- Use the API and webhooks: [docs/api.md](docs/api.md), [docs/openapi.yaml](docs/openapi.yaml)
- Connect stores and couriers, or write a new connector: [docs/connectors.md](docs/connectors.md)
- Watch, back up, change keys: [docs/operate.md](docs/operate.md)

**Rules the code keeps**

- A shipment is "booked" only when the courier sent an AWB. The database refuses anything else.
- When a courier gives no clear answer, the shipment waits for a check. It is never booked twice by itself.
- Ledger, tracking and audit rows cannot be changed or deleted. A mistake gets a second entry.
- What a courier does not offer is shown as not available.
- Shipments of the test courier carry a TEST mark and stay out of money and statistics.

**Not there yet**

- No real store, courier or message account has been used. Everything is tested with answers in the shape of the official documents.
- DTDC, XpressBees, Blue Dart and India Post directly: they need documents that only customers get. DTDC, XpressBees and Blue Dart can be used through Shipway or Shiprocket.
- Meesho: no public API; its order file can be imported.
- Several boxes in one international shipment, and returns from other countries.
