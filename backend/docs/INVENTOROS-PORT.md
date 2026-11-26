# Inventoros Symfony API port

Sales orders and fulfillments now use normalized relational storage and a non-posting order-entry workflow. See [Sales order storage and warehouse inventory](SALES-ORDER-STORAGE.md) for the current schema, statuses, five warehouse quantity buckets, migration and API. The earlier shipment/allocation description below documents the legacy behavior retained for migration compatibility.

Source: https://github.com/Inventoros/Inventoros at commit
`acd8b1fc51f3c92de73e048836fc571a0d5691be`. This is a Symfony/Doctrine
reimplementation of the scoped REST workflows. Upstream attribution and the
AGPL-3.0-only license are retained in `upstream/`; the existing Composer license
does not relicense upstream-derived work.

## Setup

Run `composer install` in `backend/`. Configure `DATABASE_URL` for MySQL/MariaDB.
Review `php bin/console doctrine:migrations:migrate --dry-run`, then apply migrations
through Doctrine. Additive inventory migrations create/extend `inv_*` tables;
they preserve Accounting and BrickLink tables. The extension migrations backfill
new JSON fields for existing inventory records. Down migrations discard the data
owned by the removed tables/columns. Historical migrations have unrelated schema
assumptions, so review the complete pending plan before migrating an existing database.

Set secrets in `.env.local` or the deployment environment:

- `INVENTORY_API_TOKEN`: a long random shared bearer token. Missing, invalid, or
  unconfigured tokens return 401. Send `Authorization: Bearer <token>` over HTTPS.
- `INVENTORY_MAIL_FROM`: sender address for invoices and purchase-order documents.
- `MAILER_DSN`: production email transport. The committed default is `null://null`.
- `MESSENGER_TRANSPORT_DSN`: the existing Doctrine queue, with its table provided
  by the existing application migration. Run `php bin/console messenger:consume async`
  to deliver queued mail; failed delivery uses the existing failure transport.

The stateless shared identity has full inventory access. Approval states enforce
workflow order, but do not provide separation between individual approvers.
Per-user permissions and organization tenancy require a different identity model.
Do not embed the shared token in a public frontend.

## API conventions

All paths start with `/api/v1`. JSON bodies are direct objects. Records are wrapped
in `data`; lists include `meta.current_page`, `meta.per_page`, and `meta.total`.
Pagination uses `page` and `per_page` (1–100). Money uses decimal strings, exact
decimal arithmetic, four-decimal storage and calculations, and two-decimal display. Rounding uses half up.
Unsupported document, action, receipt, and line fields return 422.

All lists support `date_from`/`date_to` (inclusive creation dates), `sort_by`
(`id`, `created_at`, plus `name` for named masters and `sku` for products),
and `sort_dir` (`asc`/`desc`). Search matches product name/SKU/description/barcode,
contact name/email/code, location name/code, category/warehouse name, or document
number. `is_active` filters products, customers, and suppliers.
Document lists accept `status`, `customer_id`, and `supplier_id`. Product lists
accept `category_id`, `low_stock`, `location_id`, and `warehouse_id`. Variant lists
accept `parent_id`. Location lists accept `warehouse_id`. Stock lists accept
`product_id` and `location_id` (physical product IDs).

## Implemented resources

| Resource | Operations and behavior |
| --- | --- |
| `products` | CRUD, SKU/barcode uniqueness, prices/costs, minimum stock, category, unit, metadata, activation |
| `categories` | CRUD with parent categories and cycle prevention |
| `warehouses` | Name-only CRUD; existing address/contact data retained privately |
| `locations` | CRUD with warehouse, parent location, aisle/shelf/bin metadata and cycle prevention |
| `customers` | CRUD, unique optional code, full billing/shipping address fields, company/contact, credit limit, payment terms, currency, metadata |
| `suppliers` | CRUD, unique optional code, full address/contact fields, website, rating, payment terms, currency, metadata |
| `orders` | CRUD with atomic open-order line edits, customer snapshots/metadata, taxes, shipping, line/order discounts, payment/refund and shipment history |
| `purchase-orders` | Required vendor-scoped Vendor #, CRUD, safe open-PO edits, stable line IDs, receipt history, supplier SKU, partial receipts, close/reopen |
| `stock-transfers` | CRUD for drafts, source reservations, shipping metadata, in-transit stock, completion/cancellation |
| `stock-adjustments` | Create signed adjustments (`manual`, `count`, `damage`, `return`); read manual adjustment history |
| `stock-audits` | Create count snapshots, complete reconciliation, cancel |
| `order-returns` | Create return requests, approve, receive, cancel |
| `stock-movements`, `stock-balances` | Read-only stock ledgers and balances |

Unused masters can be deleted; references and stock history protect records from
deletion. Deactivate masters with `is_active` when history exists. Each product has its own SKU, stock and purchasing settings. Product variations are no longer supported.

## Workflows

Actions use `POST /{resource}/{id}/{action}`:

- Orders: `process`, `ship`, `deliver`, `cancel`, `revert-shipment`, `pay`, `refund`,
  `return`, `submit`, `approve`, `reject`. Creation allocates/deducts stock;
  cancellation restores it once. Open-order line edits restore the old allocation
  and apply the new one atomically. Any shipped units prevent cancellation.
  `ship` accepts optional `items: [{id, quantity}]`; omitting items ships
  all remaining units. Partial shipment keeps the order processing. Shipment
  metadata includes `tracking_number`, `carrier`, and `shipping_method`.
  Reversion resets shipment quantities for a fully shipped order without returns;
  it does not restock goods. Refunds and physical returns are separate actions.
- Purchase orders: `send`, `receive`, `cancel`, `submit`, `approve`, `reject`.
  `send` queues the supplier PDF and marks the draft sent in one transaction;
  invalid recipients or enqueue failures leave it draft. Receipts support partial
  deliveries and reject duplicate lines/over-receipt. Cancelling a partial purchase
  order closes the outstanding quantity and preserves received stock/history.
- Transfers: `prepare`, `ship`, `complete`, `cancel`, `submit`, `approve`, `reject`.
  Preparation reserves units against other
  sales/transfers. Shipping removes source stock and releases the reservation.
  Completion adds destination stock. Shipping can prepare a draft automatically;
  completing a draft/prepared transfer performs both movements atomically.
  Cancellation is allowed before shipping and releases reservations.
- Counts: `complete`, `cancel`. Counts reconcile whole-product quantities. An intervening movement
  invalidates the snapshot and requires a replacement count.
- Return requests: `approve`, `receive`, `cancel`. Request creation checks shipped
  quantities and outstanding requests. Approval does not change stock; receipt
  returns units to the selected location. A received request cannot be received again.

Set `approval_required: true` on an order, purchase order, or transfer to start with
pending approval; alternatively use `submit`. Approval is required before issuing
or shipping. Rejection of an order cancels/restocks its allocation. Material edits
invalidate approval. Rejection accepts optional `reason`.

`stock-balances` returns `quantity`, `reserved_quantity`, and `available_quantity`.
Stock, trace balances, document transitions, payments, and ledger entries commit
atomically. Product locks serialize stock writers, locking reads avoid stale
repeatable-read snapshots, and outer inventory transactions retry database
deadlocks/lock timeouts up to three attempts. In-transit stock is unavailable in
both bins. Direct ledger edits/deletes are prohibited.

## Examples

Create a location with `{"name":"Shelf A","code":"A"}`, then a product with
`{"name":"Brick","sku":"BRICK-1","price":"1.25","cost":"0.50"}`. Use returned IDs:

```json
POST /api/v1/stock-adjustments
{"product_id":1,"location_id":1,"quantity":10,"reason":"Opening balance"}
```

```json
POST /api/v1/orders
{"customer_name":"Buyer","location_id":1,"discount_type":"percent","discount_value":"10.00","items":[{"product_id":1,"quantity":3,"unit_price":"1.25","tax":"0.25"}]}
```

Purchase-order receipt item IDs are returned in `items[].id`:

```json
POST /api/v1/purchase-orders/1/receive
{"items":[{"id":1,"quantity_to_receive":2,"receiving_location_id":1}]}
```

Payments/refunds accept positive `amount`, optional unique `reference`, `method`,
and `notes`. Refunds cannot exceed net payments. Order responses include
`amount_paid`, `balance_due`, and `payment_status`.

```json
POST /api/v1/orders/1/pay
{"amount":"4.00","reference":"PAY-001","method":"bank_transfer"}
```

Direct returns use `items: [{id, quantity, receiving_location_id}]`
on `POST /orders/{id}/return`. A return request uses the same line fields:

```json
POST /api/v1/order-returns
{"order_id":1,"reason":"Wrong item","items":[{"id":1,"quantity":1,"receiving_location_id":1}]}
```

A stock count uses `POST /stock-audits` with `location_id`, optional `notes`, and
`items: [{product_id, quantity}]`. Quantities are absolute physical counts, including zero.

## Historical stock tracking

Current inventory operations use product quantities by location. Batch identifiers, stock serials, and batch expiry are retired from transaction inputs. Existing records retain their historical identifiers and any existing reserved or damaged stock holds. Carrier tracking numbers are handled separately in shipment records.

## Additional endpoints

- `GET /barcode-lookup/{barcode}` finds an active product.
- `GET /customers/{id}/orders` lists customer order history.
- `GET /suppliers/{id}/price-history` paginates purchase-order cost history,
  including received quantities, supplier SKU, currency, and status.
- `POST /products/import` accepts `{"rows":[...product objects...]}`. Upserts by
  SKU; 1–500 rows commit atomically. Variants cannot be overwritten as products.
- `POST /products/import-csv` accepts multipart field `file`, up to 5 MB/500 rows.
  The header uses product field names; booleans and integer fields are converted.
- `GET /products/export` streams product CSV with spreadsheet-formula protection.
- `GET /products/{id}/attachments`, multipart `POST` with `file`, and
  `GET`/`DELETE /products/{id}/attachments/{attachmentId}` manage images/documents.
  JPEG, PNG, WebP and PDF are accepted, up to 5 MB each/20 attachments per product.
  Files are stored transactionally in the database and require API authentication.
- `GET /orders/{id}/invoice` and `GET /purchase-orders/{id}/document` download PDFs.
- `POST /orders/{id}/email-invoice` and `POST /purchase-orders/{id}/email` queue PDFs.
  Email actions and purchase-order `send` accept optional `to`, `cc` (up to ten
  addresses), and `message`. Defaults use the contact email on file.

## Compatibility boundaries

The requested domain workflows run in Symfony; this is not an endpoint-for-endpoint
Laravel replacement. Document lines retain local IDs in JSON with physical product IDs, and several master attributes
remain in `details`. API clients should use the contract above. Approvals are
explicit per-document flags under the agreed shared-token access model.

Separate upstream systems remain outside this scoped backend port: carrier label
purchasing/tracking webhooks, payment gateways, customer portals, organization/user
administration, GraphQL, manufacturing/kits/work orders, and reports. Manual shipment
tracking, payment/refund recording, returns, PDF generation and queued email are
implemented. No live external messages are sent by the tests. Accounting item linking and migration of an existing Inventoros database remain
separate integration tasks. The Nuxt frontend is implemented in `frontend/`.

## Verification

Run `php bin/phpunit` from `backend/`. Functional HTTP tests create the inventory
schema in isolated in-memory SQLite, use bearer authentication and in-memory mail
queues, and exercise positive workflows and atomic failure paths.

The inventory migrations were additionally applied to an isolated MariaDB 13
instance, rolled back, and reapplied over legacy records. Doctrine schema comparison
reported no outstanding differences, and legacy records survived the upgrade.
A concurrent-write check let exactly one writer allocate the final unit; the other
received insufficient stock, leaving a zero balance.

Repeat that check against a dedicated, migrated test database with:

```sh
INVENTORY_MYSQL_TEST_URL='mysql://user:password@localhost/inventory_port?serverVersion=13.0.2-MariaDB' php tests/Inventory/check-concurrency.php
```

Symfony appends `_test` to this URL's database name. The check requires that suffix,
creates uniquely named fixtures, and must not target an application database.

## Dashboard

`GET /api/v1/dashboard` is authenticated and returns a single `data` snapshot with
`generatedAt` (UTC), `currency`, `stats`, `recentProducts`, `lowStockProducts`,
`reorderSuggestions`, `recentOrders`, `recentPurchaseOrders`, `stockByCategory`,
`topProducts`, `stockMovements`, and `recentActivity`. The response is not cached.
It uses grouped balance/movement queries and streams document rows; it does not
load full entity graphs or issue a query for every displayed product.

Set optional `INVENTORY_CURRENCY` to an uppercase three-letter currency in `.env.local`;
it defaults to USD. Product price/cost values are in that base currency. Order money
is aggregated separately by each document's currency, with base-currency headlines
and a `stats.byCurrency` breakdown. Currencies are never converted or added together.

Inventory value uses active product stock at selling prices. Product counts include
inactive products; replenishment considers each active product independently. Revenue
covers non-cancelled orders dated in the current UTC calendar
month. Receivables include all live orders, subtract net recorded payments/refunds,
and clamp each order at zero so overpayments do not offset other unpaid balances.
Dead stock is active positive product stock at least 90 days old with no outbound
movement in the last 90 days, valued at cost. The stock movement series includes
all movement types, separates inbound/outbound units, and zero-fills seven UTC days.

Reorder suggestions now use explicit supplier catalogs and projected stock, including
open purchase quantities and transfer reservations. See the replenishment contract
below. Recent activity comes from the immutable stock ledger rather than inventing
user activity records. User-role/plugin/scheduler dashboards remain outside the
shared-token inventory workspace. Widget display choices are per browser.

### Dashboard catalog memory

The dashboard processes products and stock positions in keyset batches of 500 and
keeps only five rows per product widget while accumulating full-catalog counts and
exact decimal totals. Balance, supplier and outbound-movement queries are scoped
to the current batch. It no longer builds multiple copies of the complete catalog
or all replenishment rows. Open PO/transfer positions are accumulated once; document
financial totals are read in batches of 100 with stable date/ID ordering. Selected
replenishment draft creation also calculates suggestions only for selected products.

Regression tests cross catalog/document batch boundaries and verify global rankings,
inactive products, incoming stock, valuation and financial totals. The read-only
`tests/Inventory/check-dashboard-memory.php` integration check uses
`INVENTORY_MYSQL_TEST_URL` for an existing large dedicated test database. For example,
`php -d memory_limit=128M tests/Inventory/check-dashboard-memory.php 200000`
requires at least 200,000 products and checks the authenticated HTTP response,
complete totals, widget limits and peak memory. No schema change is required.

### Dashboard backordered inventory

The Backordered Inventory widget replaces the former Replenishment/low-stock ticket
section. A backorder is any product with `available_quantity < 0`, calculated as
global on-hand stock less prepared-transfer reservations and serial holds, matching
existing availability calculations. It includes inactive products with outstanding
shortfalls. Incoming POs, minimum-stock thresholds and reorder targets do not reduce
the quantity needed; `quantity_needed` is the positive amount needed to reach zero.

`GET /dashboard` includes `backorderedInventory` with the first 20 items and metadata
`total`, `current_page`, `per_page`, and `total_quantity_needed`. It reuses the same
500-product batch pass as other widgets. `GET /dashboard/backorders` supports validated
`page` and `per_page` (1–100) and keeps only the requested page in memory. Rows are
ordered by product ID and contain ID, SKU, name, available quantity and quantity needed.

`GET /dashboard/backorders/export` streams **all** backordered items as
`backordered-inventory.csv`, with SKU, Name, Available quantity and Quantity needed
columns. User-controlled labels are escaped against spreadsheet formulas; numeric
negative quantities remain numeric. Both endpoints retain shared-token authentication
and no-store cache headers. CSV generation and pagination retain batch-based reads.
No schema migration is required.

## Supplier catalogs and replenishment

Migration `Version20261118000000` adds `inv_product_supplier` and `inv_reorder_batch`.
Its up migration preserves existing records; its down migration removes catalog and
idempotency history, but does not delete the purchase orders generated from it.
The migration has been applied to the configured local database and the isolated
MariaDB verification database.

Catalog endpoints operate on product IDs:

- `GET/POST /products/{id}/suppliers`
- `PATCH/DELETE /products/{id}/suppliers/{linkId}`
- `GET /suppliers/{id}/products`

Writable fields are `supplier_id` (create only), `supplier_sku`, `cost_price` (decimal
string), `currency`, `minimum_order_quantity` (1–1,000,000,000), `lead_time_days`
(0–3650), and `is_primary`. The first link is primary unless explicitly disabled;
selecting another primary clears the old flag under a product-row lock. A product
and supplier pair must be unique. Removing a primary link does not silently choose
another supplier. Inactive suppliers may remain in the catalog but cannot be used
by automated replenishment. Catalog cost/currency changes never rewrite historical
purchase lines or the product's base-currency cost.

Products accept optional `reorder_point`, `max_stock` and
`reorder_quantity`. A missing reorder point falls back to minimum stock. A missing
target falls back to the reorder point; target must not be lower than the point.
A zero/missing fixed quantity uses the shortfall. Each product uses its own stock,
thresholds and supplier catalog.

`GET /replenishment` returns paginated suggestions with `stock`, `reserved_quantity`,
`available_quantity`, `on_order_quantity`, `projected_quantity`, thresholds, supplier
terms, `suggested_quantity`, `can_create_draft`, `blocked_reason`, and `fingerprint`.
It accepts `page`, `per_page`, `search` (name/SKU/supplier), `eligible`, and `supplier_id`.
Projected stock is available stock plus unreceived quantities on draft, sent and
partial purchase orders. Prepared transfer reservations reduce availability. Cancelled
and fully received purchase quantities do not count as incoming. Incoming quantities
covering the target suppress redundant reorders. Supplier minimum quantities are
honored. Supplier choice is explicit, not inferred from purchase history.

`POST /replenishment/drafts` accepts:

```json
{"request_id":"3bef5059-a1b0-4a7e-91dc-49d1d3e4fabc","product_ids":[1,2],"expected":{"1":"review-fingerprint","2":"review-fingerprint"}}
```

Replace the example fingerprint strings with the fingerprints returned by GET.
Select 1–100 distinct physical product IDs. `expected` is optional for direct API
clients; the frontend always supplies one current fingerprint for every selected row.
Changed prices, suppliers or suggested quantities reject the reviewed request with
409. Drafts are created atomically, grouped by supplier and currency. The server
recomputes suggestions under locking reads; blocked or no-longer-needed selections
abort the whole batch. Draft creation changes no stock and sends no email.

A repeated request ID and identical selection/review returns the original creation
result, even when current suggestions changed. Reusing it for different input returns
409. The original response snapshot is retained; follow its purchase-order links to
see current document status. Database deadlocks/timeouts retry at most three times.
Batch creation locks the catalog in a stable order; it favors correctness over parallel
batch throughput. Concurrent same-ID and different-ID requests were checked against
MariaDB and produced one purchase order per replenishment need.

Repeat the opt-in check against a dedicated migrated test database with:

```sh
INVENTORY_MYSQL_TEST_URL='mysql://user:password@localhost/inventory_port?serverVersion=13.0.2-MariaDB' php tests/Inventory/check-reorder-concurrency.php
```

Symfony appends `_test`. This test creates uniquely named fixtures and must never
point at an application database.

## Product operations, warehouses, counts and fulfillment

The continuation adds these authenticated APIs and matching Nuxt controls:

- `POST /products/{id}/duplicate` accepts a new `sku` and optional `name`. Copies
  product details/prices, but starts with zero stock and independent
  barcode, supplier links and attachments.
- `POST /products/bulk/{price|category|delete|export}` accepts 1–500 unique root
  product `ids`. Category requires `category_id`; price requires `type`
  (`fixed` or `percentage`) and a signed decimal-string `value`. Changes are atomic,
  use exact decimal rounding, clamp prices at zero, and retain existing deletion
  guards. Export downloads only selected products and neutralizes CSV formulas.
- `GET`/`PUT /products/{id}/warehouse-levels` shows on-hand/reserved/available stock
  and accepts `levels` entries with `warehouse_id`, nullable `min_stock`, `max_stock`,
  `reorder_point`, and `reorder_quantity`. Blank fields inherit global defaults;
  an entirely blank entry removes that warehouse override. Capacity warnings do
  not reject receiving. These thresholds are inventory settings, not automated
  warehouse-specific purchasing policies.
- `POST /warehouses/{id}/set-default` selects one workspace default. The Nuxt
  warehouse selector remembers the browser's selection; inventory,
  locations, stock balances, movements and trace lists use it. Product stock in a
  warehouse view is scoped to that warehouse, and its low-stock filter uses local
  thresholds and available quantities. Dashboard and financial lists stay global.
- `POST /stock-audits/{id}/items/{lineId}/count` records `quantity`, optional
  `notes`, retaining the original stock snapshot. `GET .../counts`
  returns revision history; `POST .../review` reviews the current revision. A new
  count invalidates its review. Counts entered through this workflow require all
  lines reviewed before completion. Existing snapshot/concurrent-stock guards
  still apply. Legacy drafts without count revisions retain their old behavior.
- `GET /shipments` searches/paginates manual and partial order shipments.
  `PATCH /orders/{id}/shipments/{index}` edits carrier/tracking only. Indexes are
  one-based within their order. Create shipments through the existing order `ship`
  action. `GET /orders/{id}/pick-list` prints outstanding quantities; `GET
  /orders/{id}/shipments/{index}/packing-slip` prints just that shipment's resolved
  quantities and serials, without any prices. Carrier integrations remain separate.
- `GET`/`POST /products/{id}/serials` lists/registers serials for products; `PATCH /products/{id}/serials/{serialNumber}` updates notes and stocked
  availability (`available|reserved|damaged`). Optional `location_id` on registration
  receives exactly one unit through the stock ledger; omission registers identity
  only (`registered`). `GET .../{serialNumber}/history` returns stock movements.
  Sales, returns and transfers synchronize `sold`, `available`, `in_transit` and
  `unavailable`; direct edits cannot free a sold unit or override a transfer hold.
  Reserved/damaged units remain on hand but cannot be issued, and reduce available
  stock and replenishment projections. Existing serial traces are listed without
  requiring a destructive backfill. Serial identity remains product-scoped, matching
  this port's existing trace model.

Existing cycle-count drafts can still be completed through stock counts, with their
original review requirements. Historical schedule data remains in its original table.

## Background product imports with Messenger

Inventoros's queued product-import job is adapted to a dedicated Symfony Messenger
`inventory_imports` transport. `POST /api/v1/product-imports` accepts multipart `file`
(UTF-8 CSV, up to 100 MiB and 250,000 product rows), stores it privately and returns
HTTP **202**, a UUID job and a `Location` status URL. The web process does not parse
or import the catalog. Nuxt's API proxy streams the upload body to Symfony.

`GET /product-imports` lists jobs (20 per page), `GET /product-imports/{uuid}` returns
status, committed row count and byte progress. `POST .../{uuid}/cancel` cancels after
any current batch; `POST .../{uuid}/resume` resumes failed/cancelled jobs from their
checkpoint. `GET .../{uuid}/errors` downloads the first failing row/message as CSV.
All routes use the existing shared-token security; no source-file download is exposed.

Headers include `sku` (required), `name` (required for new products), `description`,
`price`, `cost`, `barcode`, `min_stock`, `is_active`, `category_id`, `unit`, `tracking`,
`reorder_point`, `reorder_quantity`, and `max_stock`. SKUs upsert products, including former variants. Counts represent processed CSV rows, including updates, rather
than newly created or distinct products. Stock is not imported through these fields.

Each message carries only the job UUID and expected byte checkpoint. It reads at
most 500 product rows, uses existing product validation and decimal rules, and commits
products, checkpoint and continuation message in the **same Doctrine transaction**.
The identity map is cleared after every message. Duplicate delivery of an old
checkpoint is a no-op. Multiple workers lock the job row before processing.

A bad row rolls back its whole batch and marks the job failed with a record number
(header is row 1; multiline CSV fields belong to one logical record). Earlier batches
remain committed. Correct the external conflict before resuming; upload a corrected
CSV when the source itself needs changes. There is no file-wide atomic rollback.
Transient infrastructure failures retry three times (30s, 120s, then 300s); exhausted
messages go to the existing `failed` transport and the job shows a safe failure
message. Detailed exceptions stay in worker logs. Resume from the UI is sufficient;
if an operator also retries a failed Messenger message, the checkpoint guard still
prevents duplicate processing.

Run the worker as a separate process from the backend directory:

```sh
bin/inventory-worker --env=prod
# Equivalent:
php bin/console messenger:consume inventory_imports --env=prod \
  --time-limit=3600 --memory-limit=256M --keepalive=30
```

The wrapper also works locally without `--env=prod`. A Supervisor example is in
`deploy/supervisor/inventory-worker.conf`; adjust its paths and account. Supervisor
restarts workers after the time/memory limit. Use `messenger:stop-workers` for graceful
deploy restarts. An interrupted unacknowledged message becomes eligible for redelivery
after the transport's 3600-second timeout; graceful restarts finish the current batch.
The existing `async` transport still handles mail and notification jobs and may run
in its own worker. Install no permanent host service implicitly.

Run the application's migrations before accepting uploads: the pre-existing
`messenger_messages` table is required (`auto_setup=0` avoids DDL inside a transaction).
`Version20261118020000` adds only `inv_product_import`; rollback drops job/checkpoint
metadata, so drain or cancel imports and retain needed reports before rolling it back.
Migration up/down/up and schema comparison were checked on isolated MariaDB.

`INVENTORY_IMPORT_DIRECTORY` defaults to `%kernel.project_dir%/var/inventory-imports`.
The web and worker must share that persistent directory and database, with a common
service account able to read its private files (directory 0700, files 0600). Do not
place uploads under `public/`, or use ephemeral unshared container storage.
`public/.user.ini` sets PHP uploads to 100M and POST size to 105M for PHP-FPM setups;
ensure the web server/reverse proxy permits the corresponding body size, and apply
these values in php.ini when the PHP runtime does not read `.user.ini`.

Terminal job files/reports are retained until pruning. Schedule daily, for example:

```sh
php bin/console inventory:imports:prune --days=7 --env=prod
```

Queued/running/retrying jobs are never pruned. There is no always-running worker or
pruning daemon installed by this code change; deployment should manage both.

`tests/Inventory/check-large-import.php 100000` is an opt-in integration check using
`INVENTORY_MYSQL_TEST_URL` against a dedicated migrated database ending in `_test`.
It generates a CSV, proves enqueueing imports zero products, runs a separate real
Doctrine Messenger consumer under a 256M memory limit, checks all products and tests
redelivery. It leaves uniquely prefixed product fixtures in that dedicated test DB.
Functional tests also cover bad-batch rollback, duplicate delivery, cancellation,
resume, malformed headers and visible failure states.

## Name-only vendor workflow

Purchasing step 1 adds `/api/v1/vendors` as the name-only public representation of
existing supplier records. GET lists/searches vendor names with pagination; GET
`/{id}` returns one vendor. POST accepts only `{"name":"Vendor name"}` and returns
201; PATCH/PUT `/{id}` accept the same contract. Names are trimmed, nonblank and at
most 255 characters. Responses expose only `id` and `name`. DELETE uses existing
supplier relationship/history guards. Existing IDs remain `supplier_id` on POs and
catalog links; the existing `/suppliers` API and stored legacy contact/default fields
remain compatible. Name-only edits never erase legacy data. No schema migration is
required, and no new vendor contact/currency/default fields are introduced.

Nuxt purchasing uses a searchable Vendor combobox with inline name-only creation.
The creation drawer is outside the PO form, so saving a vendor cannot submit the
unfinished PO. Creation selects the vendor and retains PO items/notes. Arbitrary
unselected text cannot be saved as a vendor ID. Standalone vendor creation/editing
also has only the name field. Existing PO status/approval/receiving behavior is
unchanged in this step. New name-only vendors have no stored email recipient;
provide `to` when emailing a PO, using the existing document-email action.

## Purchase-order receipt lifecycle (step 2)

This supersedes earlier PO status descriptions. New POs immediately have
`pending_receipt`; receipts derive `partially_received` or `received`. Receiving no
longer requires sending/emailing first. Sending records `last_sent_at` and queues
email without changing receipt status. PO approval gates were subsequently removed in step 3.

`POST /purchase-orders/{id}/close` closes the whole PO, or accepts `items: [{id: ...}]`
to close selected lines, plus optional `reason`. Closed lines retain ordered and
received quantities but cannot be received or counted as incoming stock. When all
remaining lines are closed the PO becomes `closed`. Closing a fully received PO
also makes it closed. `POST .../reopen` clears line closure flags and derives the
status from received quantities. Neither action changes stock. Lifecycle events
are retained in `details.lifecycle_history`. Receipts and lifecycle actions use
existing document/product row locks and transactional stock validation.

Pending-receipt, partially received and received POs support safe editing as described below. Replenishment creates saved
pending-receipt POs. Its existing `/replenishment/drafts` route/request IDs remain
compatible, including normalized statuses in older replay snapshots. Dashboard
open-PO counts and incoming-stock calculations use only the two receivable states;
closed lines are excluded from incoming quantities.

`Version20261118030000` updates legacy draft/sent/partial/received records using
actual received quantities and maps cancelled POs to closed. It preserves items,
receipts and the original status in metadata. Down maps current statuses back to
the old vocabulary; it does not reverse receipts or stock movements. No schema
changes are involved. Functional migration tests verify all five legacy statuses
and preservation of received quantities without stock changes.

## Purchase-order steps 3–4: approvals and transaction layout

POs no longer accept `approval_required` on creation or support submit/approve/reject
workflow actions. Legacy PO approval flags are ignored for receipt, editing and email,
and omitted from PO API representations. Their stored history is preserved. Order,
transfer, return and stock-count approval/review behavior is unchanged.

POs accept optional `payment_terms` and default `location_id` in addition to their
existing header fields. Receiving-location references are validated and seed the
receipt dialog; individual receipts can still choose another bin. PO item views add
`sku`, `name`, `description` and exact-decimal `line_amount` for the product. These are display fields, not writable line attributes.

`POST /api/v1/purchase-orders/preview` accepts `items`, `tax` and `shipping`, validates
using the existing PO line/money rules, and returns exact-decimal document totals and
`line_amounts`. It creates no document or stock movement. The editor debounces preview
requests and ignores outdated responses. Document-email actions now record PO email
history and `last_sent_at` within the queue/database transaction; emailing does not
change receipt status. No schema migration is required for these changes.


### Purchase-order safe editing (step 5)

`GET /purchase-orders/{id}` returns an `edit_token`. Every PATCH must include that
current token; missing/stale tokens return 409 without changing the document. The
check occurs under the same database row lock used by receipts and close/reopen,
so an edit cannot overwrite a receipt or another saved edit. Clients should retain
unsaved input and reload/review the latest PO before retrying.

Send existing line `id` values on edits. Omitted unreceived/open lines are removed;
new lines omit `id` and receive monotonically increasing IDs. IDs are never
renumbered or reused. Received/closed lines cannot be removed; their identity,
tracking and non-rate pricing adjustments cannot change. Received line rates remain editable, and quantities can change only to
an integer at least as large as the received quantity. Closed lines stay immutable.
Vendor, currency, tax and shipping are locked after any receipt. Dates, payment
terms and memo remain editable. Fully received POs can be edited; explicitly closed
POs require reopening. Status and totals are recalculated; editing creates no stock
movement and preserves receipt history. New receipt history includes currency,
product identity and unit cost at receipt time. Existing history is retained.
No schema migration is required for this step.


## Product variation removal

The catalog is flat. `/variants` and `/products/{id}/variants` are removed (404).
Product `options`, `attributes`, and `parent_id`, plus transaction-line and adjustment
`product_variant_id` inputs, are rejected. Every item uses a single `product_id`.
Existing former variants remain available through `/products/{id}` with their original
IDs, SKUs, barcodes, supplier catalogs, serials, balances and movements. Inventory,
warehouse totals, exports, dashboard counts and replenishment operate independently
per product; parent stock no longer includes child stock.

Migration `Version20261118195439` copies inherited tracking/category settings to former
variants, archives their former relationship/attributes under `_legacy_variation`,
and clears their parent association. That archive and retired option fields are hidden
from API views. The legacy nullable database column is retained for compatibility;
no application input creates a product hierarchy. Historical documents are kept intact
in storage and resolved to their physical product ID in API views and operational
workflows, including partially received PO editing. The migration changes no stock
movements or document history. Rollback is intentionally blocked because subsequent
independent product transactions make restoring the hierarchy ambiguous.


## Purchase-order item lookup

`GET /api/v1/purchase-orders/items` is an authenticated, read-only, paginated lookup.
It accepts `search` (max 255), optional `supplier_id` and three-letter `currency`,
`page` and `per_page` (1–100, default 20). Search matches SKU, name and the selected
vendor's catalog SKU case-insensitively; vendor-SKU matches never leak across other
vendor catalogs. Percent/underscore search characters are literal. Active products
remain selectable without a supplier link. Responses include `id`, `sku`, `name`,
`supplier_sku`, `is_active`, `default_rate`, and `rate_source` (`vendor` or `item`).
Vendor cost defaults apply only when catalog currency matches the requested PO
currency; otherwise product cost is returned without currency conversion. Omitted
currency uses the application's configured inventory currency.

An optional comma-separated `ids` resolves up to 500 selected products in one request,
including inactive items already on historical POs. This supports vendor/currency
changes without fetching each item individually. Query validation returns 422;
unknown suppliers return 404. The lookup creates no records or stock movements and
responses are not cached. No database migration is required.


## Paste validation for purchase-order lines

`POST /api/v1/purchase-orders/items/validate` validates pasted rows without a row-count limit, without
creating or updating any products, purchase orders, stock or history. The payload
contains optional `supplier_id`/`currency` and a `rows` list of text fields `item`,
`quantity`, `rate`, plus optional `product_id` for an explicitly selected match.
Identifiers match active product SKU or the selected vendor's SKU exactly,
case-insensitively. Other vendors' SKUs and fuzzy/name matches are excluded.

The response contains `data` in original row order and an overall `valid` flag.
Each row has `valid`, the matched item or null, normalized `quantity` and `rate`,
and field-specific `errors`. Unknown and ambiguous identifiers require correction;
explicit selections are accepted only when the active product actually matches
that identifier. Quantities must be positive whole numbers up to 1000000000;
rates accept up to 10 decimal places and round half up to four decimal places. Pasted rates
are authoritative and are not replaced by vendor defaults. Repeated identifiers
remain separate rows. Matching is batched, with bounded memory for shared vendor
SKUs. Existing authentication and payload validation apply; no migration is needed.


## Warehouse simplification and purchase-order vendor references

Warehouse forms and API writes now accept name (plus optional opaque metadata)
without address, city/state/ZIP/country, phone, email or notes. Those legacy JSON
fields remain stored, are omitted from API responses, and cannot be edited through
the warehouse API. Warehouse default selection, locations and stock remain supported.
No warehouse schema migration or data deletion is needed.

New purchase orders require `vendor_number`, a free-text reference up to 255 characters,
distinct from the system-generated `number`. Outer whitespace is trimmed; case is
preserved for display and ignored for uniqueness. Leading zeroes remain significant.
A reference may be used by different vendors but cannot be reused for the same vendor,
including closed POs. Creating a duplicate or editing a PO/vendor into a collision
returns 409 with a Vendor # error. Empty/missing references on creation return 422.
PATCH retains an existing reference if omitted; clearing it is rejected. Existing
receipt and optimistic-edit protections still apply. PO views, lists/search and PDFs
include Vendor #. The internal uniqueness key is never exposed in API responses.

`Version20261119045903` adds nullable reference/key columns to the shared document table
and a unique index on supplier plus normalized reference key. Existing POs are
backfilled from their current number (or an archived vendor reference). It changes
no stock or receipt history. Migration rollback archives the reference in JSON before
dropping the columns, and reapplication restores it. Application checks run under a
vendor row lock; the database index also prevents concurrent duplicate submissions.

Replenishment creation requires `vendor_numbers` keyed by `supplier_id:currency`,
for example `{"4:USD":"501"}`. Each selected supplier/currency group must have a
reference; multiple POs for the same vendor need different references. References
participate in idempotency hashing, so changing them while reusing a new request ID's
saved payload conflicts. Legacy idempotency replays remain readable. Review forms
collect the references before creating any POs.


## Independent purchase-order item receipts

Each posting creates an independent `inv_item_receipt` linked to its purchase order;
one PO can have many receipts. Receipt lines remain JSON snapshots, consistent with
other inventory documents, and contain stable PO line IDs, quantities, item/location
labels, original ordered/previously received quantities, unit cost, tracking, and
stock movement IDs. New stock movements reference the receipt through a foreign key.
Receipts, movements and PO counters/status commit in one transaction under the PO
row lock. Received quantities are cumulative and can exceed ordered quantities.

- `GET /api/v1/purchase-orders/{id}/receipt-draft` returns only unclosed, outstanding
  lines, prefilled to the remaining quantity, inherited PO warehouse, tracking mode,
  and a current optimistic `edit_token`. No stock is posted by opening a draft.
- `POST /api/v1/purchase-orders/{id}/item-receipts` requires `request_id` (UUID),
  `edit_token`, and positive `items` containing `id` and `quantity_to_receive`. The warehouse is inherited from the PO. Optional receipt date, reference, notes and line-level
  batch/serial/expiry fields are supported. Zero quantities are omitted by the UI.
- A quantity above the remaining amount requires explicit `confirm_over_receipt: true`.
  The confirmation and excess quantities are recorded. Closed lines stay protected.
- Repeating an identical request UUID returns the original receipt without posting
  stock again, even after the PO completes. Reusing it with different data or sending
  an outdated token conflicts (409). Invalid/unconfirmed quantities return 422.
- `GET /api/v1/item-receipts`, `GET /api/v1/item-receipts/{id}`, and
  `GET /api/v1/purchase-orders/{id}/item-receipts` provide receipt history and current edit tokens.
  Lists support search, pagination and optional `purchase_order_id` filtering.
- Legacy `POST /purchase-orders/{id}/receive` remains compatible, returning the PO
  while creating the same independent receipt. Request UUID/token are optional for
  legacy clients; the new UI always supplies both. PO JSON receipt history remains
  a compatibility mirror, not the primary receipt store.

Migration `Version20261119052116` creates the receipt table, adds the movement link,
and backfills each legacy JSON receipt without reposting stock or changing PO data.
Legacy labels are inferred from current product/location data; unknown historical
costs remain null and inferred records are identified in the API/UI. Old movement
links remain null rather than being guessed. Rollback refuses to remove a table
containing audit records; preserve receipts before removing support.

Checks: functional API tests cover partial/final receipts, multiple records, draft
filtering, posting rollback, explicit locations, stale edits, over-receipt confirmation,
receipt corrections and retries. Optional MariaDB checks are
`tests/Inventory/check-item-receipt-migration.php before|after` and
`tests/Inventory/check-item-receipt-concurrency.php`, using `INVENTORY_MYSQL_TEST_URL`
for a dedicated database (Symfony appends `_test`). Never run them on live data.


### Warehouse receiving

PO create/PATCH accepts `warehouse_id`; PO views return effective `warehouse_id` and
`warehouse`, including a legacy fallback through the former PO receiving location.
The frontend requires a warehouse; old API/replenishment drafts may omit it, but
new item-receipt posting and receipt drafts require one before receiving. A warehouse
referenced by a PO cannot be deleted. Warehouses remain name-only in user forms.

`PurchaseOrderWarehouse` resolves one managed receiving location for each warehouse,
creating it transactionally on the first successful receipt. A pessimistic warehouse
row lock prevents two POs from creating competing receiving locations. Stock remains
in the established location-based ledger and is included in warehouse stock queries.
The managed location ID is stored in the warehouse's existing details JSON; PO
warehouse IDs and immutable receipt warehouse snapshots use document/receipt JSON.
No additional schema migration is needed.

Receipt line requests omit locations. Server-selected destinations cannot be overridden
on warehouse POs, including through the legacy receive endpoint. Historic receipts
are not moved or rewritten. Changing a PO warehouse affects subsequent receipts;
already posted receipts retain the warehouse name/ID captured when posted. Legacy
location-based API receiving remains compatible for POs without an associated warehouse.
Tracking controls are absent from the new receipt UI; existing PO line batch/expiry
and unused serials are inherited automatically when available. Existing ledger
validation for tracked products remains enforced; missing trace data is never fabricated.


## Inventory stock sorting

`GET /products?sort_by=stock&sort_dir=asc|desc` orders by the same summed on-hand
quantity displayed in the inventory list. The aggregate includes all locations,
or only the selected `warehouse_id` when scoped. Products with no balances sort
as zero, and negative quantities sort numerically. The database orders before
pagination, with product ID as a stable tie breaker. Existing search/date/category/
visibility/low-stock filters remain in effect. No schema migration is needed.


## Universal monetary precision

All monetary writes use `DecimalAmount`: decimal strings accept up to 10 fractional
and 10 integer digits, including leading-decimal values such as `.07`. Values round
half up to four decimal places before storage and calculation; unnecessary trailing
zeroes are removed down to a minimum of two. Overflow after rounding is rejected.
Negative adjustments are supported only where the operation already permits them.
Quantities remain integers.

This applies to product prices/costs, supplier costs, PO/sales rates, taxes, shipping,
discounts, payments/refunds, credit limits, bulk price changes, and both synchronous
and Messenger CSV imports. Document totals, valuation, forecasts and receipt snapshots
retain four-decimal precision. Shared frontend controls and PDFs show two decimal
places. Display formatting never replaces a stored amount; untouched edits preserve
all four digits. API responses and data exports retain the underlying precision.
Existing string/JSON storage supports this policy without a schema migration or
rewriting historical transactions.

Checks cover half-up boundaries, tiny values, overflow, 11-digit rejection, vendor
lookup/pasted validation, PO preview/save/received-line edits, sales discounts, payments,
imports and browser edits that display two decimals while preserving four internally.


## Purchase orders without a line limit

PO creation, previews, updates, pasted-item validation and item receipts no longer
impose the 500-line limit. They still require a nonempty list with valid item data.
The shared payload DTO delegates count checks to resource services, so other document
types retain their existing limits. Stock quantity bounds and all transactional,
optimistic-lock, receipt idempotency and received-line protections remain unchanged.

Product hydration and exact pasted SKU/vendor-SKU matching use internal batches.
Exact-match counting stays correct when an item's product SKU and vendor SKU fall
in different batches. The selected-ID lookup endpoint retains its per-request batch
size; the frontend issues multiple requests for larger orders. Receipt line IDs use
an indexed lookup, and closing multiple lines uses a membership map instead of
repeated scans. Order size is not limited by these implementation batch sizes.

Tests cover a PO with 1,002 lines through preview/create/edit/receipt/closure and
retry, a 601-item distinct paste including cross-batch ambiguity, large parser/appends,
and browser paste/add/edit/receive with 502 lines. No schema migration is required.


## Item receipt corrections

`PATCH /api/v1/item-receipts/{id}` accepts `edit_token`, UUID `request_id`,
`items: [{id, quantity_to_receive}]`, and `confirm_over_receipt`. Only existing
receipt rows may be supplied; omitted or zero-quantity rows are removed. An empty
list voids the receipt while retaining its record and correction history. Products,
warehouse, original location, tracking identity and historical unit costs stay fixed.
Receipts cannot be deleted through the API. Additional items use a new PO receipt.

Corrections post delta movements (`receipt_adjustment`) linked to the receipt,
adjust cumulative PO received quantities, and recalculate PO status in one transaction.
Reducing receipts reopens affected lines, including closed remainders. Other receipts
and unrelated closed lines remain intact. Over-receipts require explicit confirmation.
Reductions cannot reverse stock already consumed, reserved or moved away from the
original location. Batch and serial identity are preserved; serialized corrections
require available original serials or unused serials already supplied by the PO.

The PO row lock serializes receipt corrections, new receipts and PO edits. Stale
receipt/PO tokens return 409. Replaying the same correction UUID and quantities
returns the current record without posting duplicate movements; reusing the UUID
with different quantities returns 409. Revision, before/after snapshots and movement
IDs are retained in receipt JSON history. No schema migration is needed.

Received PO lines permit quantity and rate edits only. The item cannot change or
be removed, and ordered quantity must cover all received units, including confirmed
over-receipts. Prior receipt costs stay unchanged; future receipts use the new rate.

This follows the separate, editable item receipt workflow described by
[NetSuite item receipts](https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_N2411320.html).
Optional MariaDB concurrency verification:
`tests/Inventory/check-item-receipt-edit-concurrency.php`, using the dedicated test
DB configured through `INVENTORY_MYSQL_TEST_URL`.


## Normalized purchasing schema (2026.1 record model)

Purchase-order headers and lines, receipt lines and correction revisions now use
relational storage. Existing API IDs and field names remain compatible through a
Doctrine storage adapter. Incoming-stock/dashboard queries use typed PO data;
original JSON remains an archive. See [storage and deployment notes](PURCHASE-ORDER-STORAGE.md)
and the [updated schema plan](PURCHASE-ORDER-SCHEMA-PLAN.md).
