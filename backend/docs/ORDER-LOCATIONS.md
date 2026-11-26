# Order locations

A Location groups an inventory balance and is the selection for sales orders, purchase orders, and stock operations. Sales order availability is recalculated for that location on every location or item change. Fulfillments and item receipts inherit the location through the order.

## API compatibility

- Browser location management lives at `/locations`. The authenticated proxy uses `/api/v1/stock-locations` for Location CRUD.
- Create new sales orders at `POST /api/v1/location-orders` and purchase orders at `POST /api/v1/location-purchase-orders`. Both require `stock_location_id`. Existing integration endpoints and historical references retain their original IDs and payload meanings.
- `GET /api/v1/orders/items` takes `stock_location_id` to return location-scoped inventory quantities. Legacy unassigned orders remain readable.
- Order and stock services resolve the internal posting record from the selected Location. Historical stock movements, serial and batch records, fulfillment lines, and item receipt lines retain their references.

## Deployment and existing data

Apply pending Doctrine migrations before deploying. The location API requires `Version20261126044113`. The migration preserves historical assignments and introduces no destructive DDL.

Migration `Version20261126053605` removes the unused legacy `bin` and `bin_inventory` tables. It aborts if either has rows. Its rollback recreates the empty tables. The inventory ledger still uses `inv_location` posting-record references for stock balances, movements, and transaction history.

A Location with live balances across multiple legacy posting records requires an audited consolidation before location-only posting. Availability queries can already read their aggregate. The order path stops with an explicit conflict so it cannot record stock at the wrong posting record. Reconcile reservations, tracked stock, and any open work before consolidating. The local development data has already been reallocated from New to New Stock, including its open orders and draft count.

## User accounts

Browser users sign in with their email and password. Stock operations that record
the Symfony user identifier use the signed-in user's email for new activity.
Existing integration requests continue to use the `inventory-api` identity.
See [account setup](ACCOUNTS.md).
