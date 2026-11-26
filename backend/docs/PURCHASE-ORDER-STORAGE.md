# Normalized purchase order storage

Implemented from the [2026.1 schema plan](PURCHASE-ORDER-SCHEMA-PLAN.md).
The frontend/API field names, document IDs, receipt IDs and PO-local line keys
remain compatible. Purchasing is normalized without changing sales orders,
transfers, counts or master-record scope.

## Storage and ownership

- `inv_document` retains common identity, number, kind, lifecycle status and creation
  time. Its original PO `items`/`details` JSON is retained as a migration archive.
  New POs leave those archive columns empty. They are not the PO source of truth.
- `inv_purchase_order` is a one-to-one extension keyed by the existing document ID.
  Vendor/reference, warehouse, dates, denomination, terms, memo, totals, next line
  key, modification time and optimistic version have typed columns.
- `inv_purchase_order_line` holds stable line keys, separate display positions,
  restricted product FKs, quantities, rate, calculated amount, closure and removed
  state, and vendor SKU/SKU/name snapshots. Catalog renames do not rewrite PO labels;
  selecting another item on an unreceived line updates its snapshots.
- `inv_item_receipt` now references the typed PO extension, retaining its original
  ID/number and creation retry fields. Warehouse, currency, posted/voided status,
  version, modification time and the storage migration marker have columns.
- `inv_item_receipt_line` has its own receipt-local key and a FK to the original PO
  line. The API's existing receipt items[].id still means the PO-local line key.
  A removed row stays at zero quantity with removed_at, preserving stock/audit links.
- `inv_item_receipt_revision` retains correction UUID/hash and before/after history.
  `inv_purchase_order_event` stores lifecycle, email, creation and quantity/rate
  history, including direct receipt FKs and receipt creation events.
- `inv_movement.item_receipt_line_id` identifies the row affected by new postings
  and corrections. Historical links are enriched only from explicit snapshot IDs.
  Unknown legacy links are not guessed, and existing movement quantities never change.

Money inputs/rates use DECIMAL(14,4), computed amounts/totals DECIMAL(38,4).
The public API still accepts up to ten decimal places, rounds HALF_UP to four and
returns decimal strings; the frontend continues showing two decimal places.
Integer quantities and unlimited PO line count are unchanged.

MariaDB constraints enforce vendor-reference uniqueness, stable row keys,
nonnegative values, restricted deletion and matching PO ownership of receipt rows.
Movement receipt/line pairs have an ownership FK. There is intentionally no
received <= ordered check: confirmed over-receipts remain supported.

## Compatibility adapter and queries

`App\Doctrine\PurchaseOrderStorage` uses Doctrine postLoad/preFlush listeners to
hydrate and persist the existing in-memory Document/ItemReceipt working views.
It does not post inventory. Mapped legacy JSON is private; ordinary non-PO documents
continue persisting their existing JSON. PO and receipt working arrays read/write
the normalized entities. The adapter clears its caches on Doctrine clear so
long-running workers do not retain processed document graphs.

The old parent vendor/reference columns remain synchronized compatibility
projections. Vendor uniqueness, purchasing filters and supplier-price history use
the typed extension. The PO JSON receipt list returned by the API is reconstructed
from receipt rows, not maintained as a second database receipt store.

Incoming stock aggregates open relational PO lines. Dashboard PO totals come from
the header and its query does not fetch/decode archived PO JSON. Other document
financial calculations retain their existing decimal calculator.

PO versions advance on writes, including receipt changes. Receipt edit tokens also
include PO state. Existing locking, deadlock retry and UUID protections remain in
place; stale writes return 409. Posted receipt costs/locations stay fixed during
PO quantity/rate edits, and corrections still respect consumed/reserved stock.

Compatibility decision: warehouse/currency columns remain nullable for legacy API
clients and reorder-generated drafts, not just old migrated records. The existing
manual PO form requires a warehouse and receipt creation enforces it. This preserves
current draft/API behavior rather than inventing a warehouse/currency or introducing
a breaking create-API change as part of the storage migration.

## Deployment and inspection

The rollout consists of two additive MariaDB migrations:

1. `Version20261120053935`: create normalized storage, inspect/backfill original
   records, reconcile received quantities, and apply ownership/value constraints.
2. `Version20261120055832`: add direct receipt links to PO audit events and backfill
   receipt creation history.

Pause purchasing/receipt writers and retain a database backup for deployment.
Use the normal production environment and disable debug SQL profiling for large
backfills. Before migrating, run:

```bash
php bin/console inventory:purchase-orders:backfill --no-debug
php bin/console doctrine:migrations:migrate --no-interaction --no-debug
php bin/console inventory:purchase-orders:backfill --no-debug
```

The inspection command is read-only by default. Its `purchase_orders` value counts
legacy orders still requiring normalization; zero after migration is expected.
`issues` reports legacy-data problems and `normalized_issues` reports received-count
or ownership inconsistencies. Nonempty issue lists return a failing exit code.
Migration preflight blocks inconsistent legacy data before its schema expansion.

The backfill is keyset-paginated with per-PO transactions. If an interrupted
migration leaves the expanded schema, use `inventory:purchase-orders:backfill --apply`
with writers still paused, then finish the migrations. Completed orders/receipts
are skipped. Per-PO rollback prevents half-converted data. A single old JSON order
still needs memory proportional to its own blob; run unusually large legacy
orders in an appropriately sized migration worker.

Original JSON, original UUID/hash values, receipt costs (including unknown null
costs), line keys, dates and audit payloads are preserved. No balance, trace quantity
or stock movement quantity is changed by migration. Do not run migrations:diff
blindly against this repository's unrelated historical schemas: purchasing migrations
were reviewed to exclude unrelated schema changes.

Both down migrations intentionally refuse to discard purchasing/audit data.
Rollback after new writes requires exporting a verified reverse projection before
restoring the old application; an old backup alone would lose later transactions.
Legacy archive removal is deferred until after the retention/verification period.

## Verification

Functional tests cover relational persistence, stale legacy JSON, stable read tokens,
movement-line links, receipt removal/voiding, historical costs/catalog labels,
quantity/rate edits and unposted PO deletion. Existing inventory API tests also run
against the new mappings.

Opt-in isolated MariaDB checks require INVENTORY_MYSQL_TEST_URL and reject databases
whose effective name does not end in _test:

- `tests/Inventory/check-purchase-order-schema-migration.php before|after`: start on
  Version20261119052116, run before, migrate both new versions, then run after.
  Verifies stock/archive digests, partial/over/voided receipts, duplicate products
  on distinct lines, unknown costs, resumability, editing and SQL constraints.
- Existing PO/receipt/correction/reorder concurrency checks assert normalized counters.
- `tests/Inventory/check-dashboard-memory.php` verifies bounded dashboard memory with
  a large product catalog.

The local rollout converted 58 POs, 1,743 PO lines and 1,742 receipt lines. Restricted
purchasing/stock backup: `var/backups/purchasing-schema-20261120.jsonl.gz`. The stock
and legacy transaction digest remained unchanged; reconciliation found no issues.
